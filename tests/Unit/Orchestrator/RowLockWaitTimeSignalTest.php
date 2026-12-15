<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Orchestrator\PipelineSnapshotRepository;
use App\Services\Orchestrator\PrometheusSafetySignalProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The 'time' row-lock signal: the fail-safe reads seconds spent waiting per
 * second (Innodb_row_lock_time) instead of waits per minute.
 */
final class RowLockWaitTimeSignalTest extends TestCase
{
    private PipelineSnapshotRepository $repository;

    private ReflectionMethod $method;

    protected function setUp(): void
    {
        parent::setUp();
        // The production overrides (mediahome distributed-workers.yaml).
        config([
            'nntmux.orchestrator.database_row_lock_window_seconds' => 60,
            'nntmux.orchestrator.database_row_lock_admission_block_rate' => 300.0,
            'nntmux.orchestrator.database_row_lock_admission_reopen_rate' => 200.0,
            'nntmux.orchestrator.database_row_lock_hard_rate' => 400.0,
            'nntmux.orchestrator.database_row_lock_burst_waits' => 1_000,
            'nntmux.orchestrator.database_row_lock_burst_seconds' => 60,
            'nntmux.orchestrator.database_row_lock_instant_hard_rate' => 600.0,
            'nntmux.orchestrator.database_row_lock_hard_cooldown_seconds' => 180,
            'nntmux.orchestrator.database_current_wait_hard_seconds' => 90,
            'nntmux.orchestrator.database_deadlock_hard_count' => 3,
            'nntmux.orchestrator.database_soft_breach_consecutive' => 2,
            'nntmux.orchestrator.database_row_lock_signal' => 'time',
            'nntmux.orchestrator.database_row_lock_time_instant_hard_load' => 1.0,
            'nntmux.orchestrator.database_row_lock_time_window_hard_load' => 0.5,
            'nntmux.orchestrator.database_row_lock_time_burst_seconds' => 30.0,
        ]);
        $this->repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $this->method = new ReflectionMethod($this->repository, 'databaseContentionTelemetry');
    }

    public function test_a_burst_of_short_waits_trips_the_count_signal_but_not_the_time_signal(): void
    {
        // 2026-12-15: ~250 waits in a 20 s snapshot (750/min) at ~10 ms each,
        // i.e. 2.5 s waited: 0.125 s/s.
        $result = $this->invoke(24, 0, 350, 102_500, $this->baseline(), 1_120);
        self::assertTrue($result['database_waits_safe']);
        self::assertSame(0, $result['database_soft_breach_streak']);
        self::assertEqualsWithDelta(750.0, $result['database_row_lock_instant_rate'], 0.001);
        self::assertEqualsWithDelta(0.125, $result['database_row_lock_instant_wait_load'], 0.0001);

        config(['nntmux.orchestrator.database_row_lock_signal' => 'count']);
        self::assertFalse($this->invoke(24, 0, 350, 102_500, $this->baseline(), 1_120)['database_waits_safe']);
    }

    public function test_an_instant_wait_load_at_the_hard_load_is_a_hard_breach(): void
    {
        // 20 s waited in 20 s: one session blocked on average.
        $result = $this->invoke(24, 0, 110, 120_000, $this->baseline(), 1_120);
        self::assertFalse($result['database_waits_safe']);
        self::assertEqualsWithDelta(1.0, $result['database_row_lock_instant_wait_load'], 0.0001);
        self::assertSame(1_120, $result['database_row_lock_hard_breach_at']);

        self::assertTrue($this->invoke(24, 0, 110, 119_000, $this->baseline(), 1_120)['database_waits_safe']);
    }

    public function test_a_complete_window_at_the_hard_load_is_a_hard_breach(): void
    {
        // Window opened at 1_060 with 100_000 ms; at 1_120 it is complete.
        // 30 s waited over 60 s = 0.5 s/s; the last 20 s held 9 s (0.45 s/s),
        // under the instant load.
        $previous = $this->baseline([
            'database_row_lock_window_started_at' => 1_060,
            'database_row_lock_time_ms' => 121_000,
        ]);
        $result = $this->invoke(24, 0, 100, 130_000, $previous, 1_120);
        self::assertFalse($result['database_waits_safe']);
        self::assertEqualsWithDelta(0.5, $result['database_row_lock_window_wait_load'], 0.0001);
        self::assertSame(1_120, $result['database_row_lock_window_started_at']);
        self::assertSame(130_000, $result['database_row_lock_window_start_time_ms'], 'A complete window restarts here.');

        $under = $this->invoke(24, 0, 100, 129_000, $previous, 1_120);
        self::assertTrue($under['database_waits_safe']);
    }

    public function test_an_incomplete_window_carries_its_start_forward(): void
    {
        $previous = $this->baseline([
            'database_row_lock_window_started_at' => 1_080,
            'database_row_lock_time_ms' => 101_000,
        ]);
        $result = $this->invoke(24, 0, 100, 102_000, $previous, 1_120);
        self::assertTrue($result['database_waits_safe']);
        self::assertSame(100_000, $result['database_row_lock_window_start_time_ms']);
        self::assertEqualsWithDelta(0.05, $result['database_row_lock_window_wait_load'], 0.0001);
    }

    public function test_seconds_waited_inside_the_burst_period_are_a_soft_breach(): void
    {
        // 18 s waited in 20 s (0.9 s/s) is under the instant load but sits
        // inside the 30 s burst only when summed over a longer gap: use a
        // 40 s gap, 30 s waited = 0.75 s/s.
        $previous = $this->baseline(['observed_at' => 1_080]);
        $first = $this->invoke(24, 0, 100, 130_000, $previous, 1_120);
        self::assertTrue($first['database_waits_safe'], 'One burst sample does not publish fail_safe.');
        self::assertSame(1, $first['database_soft_breach_streak']);
        self::assertTrue($first['database_row_lock_admission_blocked']);

        $second = $this->invoke(24, 0, 100, 160_000, array_merge($previous, $first, [
            'database_row_lock_time_ms' => 130_000,
            'database_row_lock_waits' => 100,
            'observed_at' => 1_120,
        ]), 1_160);
        self::assertFalse($second['database_waits_safe']);
        self::assertSame(2, $second['database_soft_breach_streak']);
    }

    public function test_no_time_baseline_reads_zero_load_and_starts_the_time_window(): void
    {
        // First snapshot after the upgrade: the stored state has no time.
        $previous = $this->baseline();
        unset($previous['database_row_lock_time_ms'], $previous['database_row_lock_window_start_time_ms']);
        $result = $this->invoke(24, 0, 110, 500_000, $previous, 1_120);
        self::assertTrue($result['database_waits_safe']);
        self::assertSame(0.0, $result['database_row_lock_instant_wait_load']);
        self::assertSame(500_000, $result['database_row_lock_window_start_time_ms']);

        // The counter went backwards (MariaDB restart): no load either.
        $reset = $this->invoke(24, 0, 110, 50, $this->baseline(), 1_120);
        self::assertTrue($reset['database_waits_safe']);
        self::assertSame(0.0, $reset['database_row_lock_instant_wait_load']);
    }

    public function test_the_first_window_after_the_upgrade_does_not_judge_a_partial_time_span(): void
    {
        // The count window started at 1_060 but the time window only has
        // the previous snapshot's total, so its load is not compared.
        $previous = $this->baseline(['database_row_lock_window_started_at' => 1_060]);
        unset($previous['database_row_lock_window_start_time_ms']);
        $result = $this->invoke(24, 0, 100, 119_000, $previous, 1_120);
        self::assertTrue($result['database_waits_safe']);
        self::assertSame(119_000, $result['database_row_lock_window_start_time_ms']);
    }

    public function test_current_waits_deadlocks_and_missing_counters_still_breach_under_the_time_signal(): void
    {
        $wait = $this->invoke(24, 1, 100, 100_000, $this->baseline([
            'database_current_waits' => 1,
            'database_current_wait_started_at' => 1_030,
        ]), 1_120);
        self::assertFalse($wait['database_waits_safe']);

        config(['nntmux.orchestrator.database_soft_breach_consecutive' => 1]);
        self::assertFalse($this->invoke(27, 0, 100, 100_000, $this->baseline(), 1_120)['database_waits_safe']);
        self::assertFalse($this->invoke(24, 0, null, 100_000, $this->baseline(), 1_120)['database_waits_safe']);
    }

    public function test_admission_still_reads_the_wait_count(): void
    {
        // 330 waits/min instantaneously: under every hard trigger in time
        // mode, but above the 300/min admission block rate.
        $result = $this->invoke(24, 0, 210, 100_500, $this->baseline(), 1_120);
        self::assertTrue($result['database_waits_safe']);
        self::assertTrue($result['database_row_lock_admission_blocked']);
    }

    public function test_config_accepts_only_time_or_count(): void
    {
        foreach (['time' => 'time', 'count' => 'count', 'TIME' => 'count', '' => 'count'] as $env => $expected) {
            putenv('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL='.$env);
            $_ENV['NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL'] = $env;
            $_SERVER['NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL'] = $env;
            $config = require base_path('config/nntmux.php');
            self::assertSame($expected, $config['orchestrator']['database_row_lock_signal'], "env '{$env}'");
        }
        putenv('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL');
        unset($_ENV['NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL'], $_SERVER['NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL']);
        $config = require base_path('config/nntmux.php');
        self::assertSame('count', $config['orchestrator']['database_row_lock_signal']);
    }

    /**
     * @param  array<string, int|bool>  $previous
     * @return array<string, int|float|bool>
     */
    private function invoke(?int $deadlocks, ?int $currentWaits, ?int $rowLockWaits, ?int $rowLockTimeMs, array $previous, int $now): array
    {
        return $this->method->invoke($this->repository, $deadlocks, $currentWaits, $rowLockWaits, $previous, $now, $rowLockTimeMs);
    }

    /**
     * A clean schema-v3 state 20 s before 1_120, with a time baseline and an
     * open window that started at 1_100.
     *
     * @param  array<string, int|bool>  $overrides
     * @return array<string, int|bool>
     */
    private function baseline(array $overrides = []): array
    {
        return array_merge([
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_100,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => true,
            'database_row_lock_time_ms' => 100_000,
            'database_row_lock_window_start_time_ms' => 100_000,
            'observed_at' => 1_100,
        ], $overrides);
    }
}
