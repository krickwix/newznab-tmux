<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Orchestrator\PipelineSnapshotRepository;
use App\Services\Orchestrator\PrometheusSafetySignalProvider;
use App\Services\Orchestrator\SnapshotStatementTimeout;
use App\Services\Orchestrator\WorkerControlPolicy;
use App\Services\Orchestrator\WorkerControlStateStore;
use App\Services\Orchestrator\WorkerOrchestrator;
use App\Services\Orchestrator\WorkerProfileApplier;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * On 2026-11-29 the snapshot pipeline statement ran 3,801 s on live. Nothing
 * threw, so nothing failed closed: the orchestrator sat inside capture()
 * holding the leader lock while its own lease expired, and every lane dropped
 * to its fail-safe timer.
 *
 * WorkerOrchestrator::decide() already catches a capture that *errors* --
 * failClosed() then releasing the lock in its finally. The uncovered case was
 * a statement that neither returns nor fails, so the fix is to make sure it
 * fails.
 */
final class SnapshotStatementTimeoutTest extends TestCase
{
    public function test_the_bound_is_applied_for_the_duration_and_then_restored(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        $statements = [];
        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('scalar')
            ->with('SELECT @@SESSION.max_statement_time')
            ->andReturn(0.0);
        $connection->shouldReceive('statement')->andReturnUsing(
            function (string $sql) use (&$statements): bool {
                $statements[] = $sql;

                return true;
            }
        );

        $result = $this->withTimeout(static fn (): string => 'captured');

        self::assertSame('captured', $result);
        // Set before the work, restored after -- the orchestrator is a
        // long-running process and this connection outlives the cycle.
        self::assertSame([
            'SET SESSION max_statement_time = 20',
            'SET SESSION max_statement_time = 0',
        ], $statements);
    }

    public function test_the_oldest_binary_age_walk_runs_inside_the_statement_bound(): void
    {
        $this->assertPipelineRunsInsideTheBound('walk', 'FORCE INDEX (ix_collection_dateadded)');
    }

    public function test_the_legacy_oldest_binary_age_form_runs_inside_the_statement_bound(): void
    {
        $this->assertPipelineRunsInsideTheBound('legacy', 'MIN(c.dateadded)');
    }

    /**
     * The walk replaced the single-pass MIN on the condition that a bad plan
     * is bounded by max_statement_time rather than holding the lease
     * (2026-11-29). Prove capture() issues the pipeline statement between
     * arming the bound and restoring it.
     */
    private function assertPipelineRunsInsideTheBound(string $mode, string $marker): void
    {
        config([
            'nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20,
            'nntmux.orchestrator.body_recovery_source_groups' => [],
            'nntmux.orchestrator.body_recovery_source_regex_ids' => [],
            'nntmux.orchestrator.oldest_binary_age_mode' => $mode,
        ]);
        $log = [];
        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('scalar')
            ->with('SELECT @@SESSION.max_statement_time')
            ->andReturn(0.0);
        $connection->shouldReceive('statement')->andReturnUsing(
            function (string $sql) use (&$log): bool {
                $log[] = $sql;

                return true;
            }
        );
        DB::shouldReceive('selectOne')->andReturnUsing(
            function (string $sql) use (&$log, $marker): ?object {
                if (str_contains($sql, 'AS oldest_binary_age')) {
                    $log[] = str_contains($sql, $marker) ? 'pipeline' : 'pipeline in the wrong mode';

                    throw new RuntimeException('max_statement_time exceeded');
                }

                return null;
            }
        );
        DB::shouldReceive('select')->andReturn([]);
        DB::shouldReceive('scalar')->andReturn(0);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        $thrown = null;
        try {
            $repository->capture();
        } catch (RuntimeException $e) {
            $thrown = $e->getMessage();
        }

        self::assertSame('max_statement_time exceeded', $thrown);
        self::assertSame([
            'SET SESSION max_statement_time = 20',
            'pipeline',
            'SET SESSION max_statement_time = 0',
        ], $log);
    }

    public function test_the_bound_is_restored_even_when_the_capture_throws(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        $statements = [];
        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('scalar')->andReturn(5.5);
        $connection->shouldReceive('statement')->andReturnUsing(
            function (string $sql) use (&$statements): bool {
                $statements[] = $sql;

                return true;
            }
        );

        try {
            $this->withTimeout(static fn (): string => throw new RuntimeException('max_statement_time exceeded'));
            self::fail('The timeout must propagate so the cycle fails closed.');
        } catch (RuntimeException $e) {
            self::assertSame('max_statement_time exceeded', $e->getMessage());
        }

        // A leaked bound would silently cap every later query on this
        // connection, including ones that legitimately take longer.
        self::assertSame([
            'SET SESSION max_statement_time = 20',
            'SET SESSION max_statement_time = 5.5',
        ], $statements);
    }

    public function test_zero_disables_the_bound_entirely(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 0]);

        DB::shouldReceive('connection')->never();

        self::assertSame('captured', $this->withTimeout(static fn (): string => 'captured'));
    }

    public function test_sqlite_is_left_alone(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('sqlite');
        $connection->shouldReceive('statement')->never();
        $connection->shouldReceive('scalar')->never();

        self::assertSame('captured', $this->withTimeout(static fn (): string => 'captured'));
    }

    public function test_a_connection_without_the_variable_runs_unbounded_rather_than_failing(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        // Real MySQL has max_execution_time, in milliseconds, not
        // max_statement_time. Guessing the flavour would be worse than letting
        // the probe answer: an unbounded capture is the behaviour that existed
        // before this guard, so falling back to it cannot regress anything.
        $connection->shouldReceive('scalar')->andThrow(new RuntimeException('Unknown system variable'));
        $connection->shouldReceive('statement')->never();

        self::assertSame('captured', $this->withTimeout(static fn (): string => 'captured'));
    }

    public function test_a_capture_that_throws_runs_exactly_once(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        DB::shouldReceive('connection')->andReturn($connection = Mockery::mock());
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('scalar')->andReturn(0.0);
        $connection->shouldReceive('statement')->andReturn(true);

        $calls = 0;

        try {
            $this->withTimeout(function () use (&$calls): string {
                $calls++;

                throw new RuntimeException('capture failed');
            });
            self::fail('The capture failure must propagate.');
        } catch (RuntimeException) {
            // Expected.
        }

        // If the capture ran inside the arming try/catch, a failing capture
        // would be caught as a failing probe and then retried unbounded --
        // doubling the work at the worst possible moment.
        self::assertSame(1, $calls);
    }

    public function test_a_failure_while_arming_still_runs_the_capture_once(): void
    {
        config(['nntmux.orchestrator.snapshot_statement_timeout_seconds' => 20]);

        DB::shouldReceive('connection')->andThrow(new RuntimeException('no connection'));

        $calls = 0;
        $result = $this->withTimeout(function () use (&$calls): string {
            $calls++;

            return 'captured';
        });

        // Arming the bound must never break the capture it protects.
        self::assertSame('captured', $result);
        self::assertSame(1, $calls);
    }

    public function test_a_statement_timeout_is_recognised_by_code_not_by_message(): void
    {
        // Message text is locale- and version-dependent; matching on it would
        // silently stop working and send every timeout down the fail-closed
        // path again.
        self::assertTrue(SnapshotStatementTimeout::matches($this->timeoutException()));
        self::assertTrue(SnapshotStatementTimeout::matches(
            new QueryException('mariadb', 'SELECT 1', [], new \PDOException('whatever', 0))
        ) === false, 'A QueryException without the timeout codes is not a timeout.');
        self::assertFalse(SnapshotStatementTimeout::matches(new RuntimeException('max_statement_time exceeded')));
    }

    public function test_one_timeout_skips_the_cycle_without_failing_closed(): void
    {
        config(['nntmux.orchestrator.snapshot_timeout_fail_closed_streak' => 5]);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturn(true);

        $store = Mockery::mock(WorkerControlStateStore::class)->shouldIgnoreMissing();
        $store->shouldReceive('leaderLock')->once()->andReturn($lock);
        $store->shouldReceive('recordSnapshotTimeout')->once()->andReturn(1);
        $store->shouldReceive('clearSnapshotTimeoutStreak')->never();

        $snapshots = Mockery::mock(PipelineSnapshotRepository::class);
        $snapshots->shouldReceive('capture')->once()->andThrow($this->timeoutException());

        $applier = Mockery::mock(WorkerProfileApplier::class);
        // The whole point: a timeout is not evidence the pipeline is broken,
        // and failClosed() would zero the lease and revoke every permit.
        $applier->shouldReceive('failClosed')->never();

        $result = (new WorkerOrchestrator($snapshots, new WorkerControlPolicy, $store, $applier))->runOnce(false);

        self::assertTrue($result['leader']);
        self::assertFalse($result['applied']);
        self::assertSame('snapshot_statement_timeout', $result['reason']);
        self::assertSame(1, $result['consecutive_snapshot_timeouts']);
    }

    public function test_the_streak_limit_escalates_to_the_existing_fail_closed_path(): void
    {
        config(['nntmux.orchestrator.snapshot_timeout_fail_closed_streak' => 5]);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturn(true);

        $store = Mockery::mock(WorkerControlStateStore::class)->shouldIgnoreMissing();
        $store->shouldReceive('leaderLock')->once()->andReturn($lock);
        $store->shouldReceive('recordSnapshotTimeout')->once()->andReturn(5);

        $snapshots = Mockery::mock(PipelineSnapshotRepository::class);
        $snapshots->shouldReceive('capture')->once()->andThrow($this->timeoutException());

        $applier = Mockery::mock(WorkerProfileApplier::class);
        $applier->shouldReceive('failClosed')->once();

        $orchestrator = new WorkerOrchestrator($snapshots, new WorkerControlPolicy, $store, $applier);

        // A persistent timeout still fails closed, at the fifth cycle rather
        // than the first -- about two minutes, well inside the ~600 s lease.
        $this->expectException(QueryException::class);

        $orchestrator->runOnce(false);
    }

    public function test_a_non_timeout_capture_error_still_fails_closed(): void
    {
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturn(true);

        $store = Mockery::mock(WorkerControlStateStore::class)->shouldIgnoreMissing();
        $store->shouldReceive('leaderLock')->once()->andReturn($lock);
        // Not a timeout, so it is not a skipped cycle and the streak is
        // neither recorded nor cleared.
        $store->shouldReceive('recordSnapshotTimeout')->never();
        $store->shouldReceive('clearSnapshotTimeoutStreak')->never();

        $snapshots = Mockery::mock(PipelineSnapshotRepository::class);
        $snapshots->shouldReceive('capture')->once()->andThrow(new RuntimeException('schema is gone'));

        $applier = Mockery::mock(WorkerProfileApplier::class);
        // A capture that errors may be evidence the pipeline is broken, which
        // a timeout is not. This path keeps today's behaviour exactly.
        $applier->shouldReceive('failClosed')->once();

        $orchestrator = new WorkerOrchestrator($snapshots, new WorkerControlPolicy, $store, $applier);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('schema is gone');

        $orchestrator->runOnce(false);
    }

    public function test_the_capture_duration_gauge_round_trips(): void
    {
        config(['nntmux.orchestrator.state_store' => 'array']);
        Cache::store('array')->flush();

        $store = new WorkerControlStateStore;
        $store->recordSnapshotCaptureSeconds(6.5319);

        // Rounded to milliseconds: this feeds a Prometheus gauge, and the
        // point of it is the trend. On 2026-11-29 this statement went from 2 s
        // to 3,801 s with no capture-duration metric to notice it.
        self::assertSame(6.532, $store->snapshotCaptureSeconds());
    }

    public function test_the_gauge_ignores_nonsense_rather_than_publishing_it(): void
    {
        config(['nntmux.orchestrator.state_store' => 'array']);
        Cache::store('array')->flush();

        $store = new WorkerControlStateStore;
        $store->recordSnapshotCaptureSeconds(-1.0);
        $store->recordSnapshotCaptureSeconds(INF);

        self::assertSame(0.0, $store->snapshotCaptureSeconds());
    }

    public function test_the_timeout_streak_counts_up_and_clears(): void
    {
        config(['nntmux.orchestrator.state_store' => 'array']);
        Cache::store('array')->flush();

        $store = new WorkerControlStateStore;

        self::assertSame(0, $store->snapshotTimeoutStreak());
        self::assertSame(1, $store->recordSnapshotTimeout());
        self::assertSame(2, $store->recordSnapshotTimeout());
        self::assertSame(2, $store->snapshotTimeoutStreak());

        // Cleared after any successful capture, so timeouts spread across a
        // day never add up to an escalation.
        $store->clearSnapshotTimeoutStreak();
        self::assertSame(0, $store->snapshotTimeoutStreak());
    }

    public function test_a_timed_out_capture_fails_closed_and_releases_the_leader_lock(): void
    {
        // The whole point of making the statement fail: this path already
        // existed and already did the right thing. What the 3,801 s statement
        // did was never reach it.
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturn(true);

        $store = Mockery::mock(WorkerControlStateStore::class)->shouldIgnoreMissing();
        $store->shouldReceive('leaderLock')->once()->andReturn($lock);

        $snapshots = Mockery::mock(PipelineSnapshotRepository::class);
        $snapshots->shouldReceive('capture')
            ->once()
            ->andThrow(new RuntimeException('Query execution was interrupted (max_statement_time exceeded)'));

        $applier = Mockery::mock(WorkerProfileApplier::class);
        $applier->shouldReceive('failClosed')->once();

        $orchestrator = new WorkerOrchestrator($snapshots, new WorkerControlPolicy, $store, $applier);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('max_statement_time exceeded');

        $orchestrator->runOnce(false);
    }

    private function timeoutException(): QueryException
    {
        $pdo = new \PDOException('Query execution was interrupted (max_statement_time exceeded)');
        $pdo->errorInfo = ['70100', 1969, 'Query execution was interrupted'];

        return new QueryException('mariadb', 'SELECT 1', [], $pdo);
    }

    private function withTimeout(callable $work): mixed
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'withStatementTimeout');

        return $method->invoke($repository, $work);
    }
}
