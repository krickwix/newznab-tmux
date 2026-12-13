<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinaryHandler;
use App\Services\Binaries\DeferredPartRecounts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * The post-commit part recount must never wait on a row lock: rows another
 * transaction holds are skipped (SKIP LOCKED) and deferred, retried
 * wait-free by later calls, and only force-updated (short lock wait
 * timeout) once deferred longer than ingest_recount_defer_max_seconds.
 */
class BinaryHandlerPartCountSyncTest extends TestCase
{
    private int $now = 1_000_000;

    /** @var array<string, array<int, int>> parts counts per binary: id => [parts, bytes] */
    private array $parts = [];

    /** @var array<int, array{0:int,1:int,2?:int}> binaries counters id => [currentparts, partsize, totalparts (default 250)] */
    private array $binaries = [];

    /** @var array<int, true> rows a concurrent transaction holds */
    private array $held = [];

    /** @var list<array{0:string,1:array<int,mixed>}> */
    private array $writes = [];

    private bool $forceTimesOut = false;

    private object $redis;

    protected function setUp(): void
    {
        parent::setUp();
        DeferredPartRecounts::resetProcessState();
        config()->set('nntmux.ingest_recount_defer_max_seconds', 300);
        config()->set('nntmux.ingest_recount_batch_size', 200);
        $this->redis = new class
        {
            /** @var array<string, int> */
            public array $set = [];

            public function zadd(string $key, string $nx, array $members): int
            {
                foreach ($members as $member => $score) {
                    $this->set[(string) $member] ??= $score;
                }

                return 1;
            }

            public function expire(string $key, int $ttl): bool
            {
                return true;
            }

            public function zrangebyscore(string $key, string $min, string $max, array $options): array
            {
                $set = $this->set;
                asort($set);

                return array_slice(array_keys(array_filter(
                    $set,
                    static fn (int $s): bool => $max === '+inf' || $s <= (int) $max,
                )), 0, $options['limit'][1]);
            }

            public function zrem(string $key, string ...$members): int
            {
                foreach ($members as $member) {
                    unset($this->set[$member]);
                }

                return 1;
            }
        };
    }

    protected function tearDown(): void
    {
        DeferredPartRecounts::resetProcessState();
        parent::tearDown();
    }

    public function test_contended_rows_are_deferred_not_updated_with_a_blocking_statement(): void
    {
        $this->parts = [5 => [2, 20], 8 => [4, 40], 12 => [6, 60]];
        $this->binaries = [5 => [0, 0], 8 => [0, 0], 12 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();

        self::assertTrue($this->handlerTouching([12, 5, 8])->syncPartCounts());

        self::assertCount(1, $this->writes, 'one wait-free batch update, no single-row fallback');
        self::assertStringStartsWith('UPDATE binaries b INNER JOIN (', $this->writes[0][0]);
        self::assertSame([5, 2, 20, 12, 6, 60], $this->writes[0][1]);
        self::assertSame(['8' => $this->now], $this->redis->set);
        self::assertSame(1, $this->queue()->localCount());
    }

    public function test_a_later_call_retries_the_deferred_id_and_clears_it(): void
    {
        $this->parts = [8 => [4, 40], 9 => [1, 10]];
        $this->binaries = [8 => [0, 0], 9 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();
        $this->handlerTouching([8])->syncPartCounts();

        $this->held = [];
        $this->now += 5;
        $this->writes = [];
        self::assertTrue($this->handlerTouching([9])->syncPartCounts());

        self::assertSame([8, 4, 40, 9, 1, 10], $this->writes[0][1]);
        self::assertSame([], $this->redis->set);
        self::assertSame(0, $this->queue()->localCount());
    }

    public function test_a_retry_already_counted_by_the_holder_takes_no_lock(): void
    {
        $this->parts = [8 => [4, 40]];
        $this->binaries = [8 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();
        $this->handlerTouching([8])->syncPartCounts();

        // The holding chunk committed and recounted the binary itself.
        $this->held = [];
        $this->binaries[8] = [4, 40];
        $this->writes = [];
        DB::shouldReceive('beginTransaction')->never();
        self::assertTrue($this->handlerTouching([])->syncPartCounts());

        self::assertSame([], $this->writes);
        self::assertSame([], $this->redis->set);
    }

    public function test_ids_deferred_by_another_worker_are_picked_up_from_redis(): void
    {
        $this->redis->set = ['8' => $this->now - 10];
        $this->parts = [8 => [4, 40]];
        $this->binaries = [8 => [1, 10]];
        $this->fakeMariaDb();

        self::assertTrue($this->handlerTouching([])->syncPartCounts());

        self::assertSame([8, 4, 40], $this->writes[0][1]);
        self::assertSame([], $this->redis->set);
    }

    public function test_an_overdue_id_gets_one_blocking_update_under_a_short_lock_timeout(): void
    {
        $this->parts = [8 => [4, 40]];
        $this->binaries = [8 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();
        $this->handlerTouching([8])->syncPartCounts();

        $this->now += 301;
        $this->writes = [];
        self::assertTrue($this->handlerTouching([])->syncPartCounts());

        self::assertSame([
            ['SET SESSION innodb_lock_wait_timeout = 3', []],
            ['UPDATE binaries SET currentparts = GREATEST(currentparts, ?), partsize = GREATEST(partsize, ?) WHERE id = ?', [4, 40, 8]],
            ['SET SESSION innodb_lock_wait_timeout = 50', []],
        ], $this->writes);
        self::assertSame([], $this->redis->set);
        self::assertSame(0, $this->queue()->localCount());
    }

    public function test_a_forced_update_that_times_out_stays_deferred_and_restores_the_timeout(): void
    {
        $this->parts = [8 => [4, 40]];
        $this->binaries = [8 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();
        $this->handlerTouching([8])->syncPartCounts();

        $this->now += 301;
        $this->writes = [];
        $this->forceTimesOut = true;
        self::assertTrue($this->handlerTouching([])->syncPartCounts());

        self::assertSame('SET SESSION innodb_lock_wait_timeout = 50', end($this->writes)[0]);
        self::assertArrayHasKey('8', $this->redis->set);
        self::assertSame(1, $this->queue()->localCount());
    }

    public function test_redis_unavailable_falls_back_to_the_process_local_queue(): void
    {
        $this->parts = [8 => [4, 40]];
        $this->binaries = [8 => [0, 0]];
        $this->held = [8 => true];
        $this->fakeMariaDb();
        $down = new DeferredPartRecounts(static fn (): object => throw new RuntimeException('Connection refused'), fn (): int => $this->now);

        $handler = new BinaryHandler($down);
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, [8 => true]);
        self::assertTrue($handler->syncPartCounts());
        self::assertSame(1, $down->localCount());

        $this->held = [];
        $this->writes = [];
        self::assertTrue((new BinaryHandler($down))->syncPartCounts());
        self::assertSame([8, 4, 40], $this->writes[0][1]);
        self::assertSame(0, $down->localCount());
    }

    public function test_sqlite_path_is_unchanged_and_never_touches_the_queue(): void
    {
        DB::shouldReceive('getDriverName')->andReturn('sqlite');
        DB::shouldReceive('select')
            ->once()
            ->with(\Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM binaries')), [3])
            ->andReturn([(object) ['id' => 3, 'currentparts' => 0, 'partsize' => 0, 'totalparts' => 1]]);
        DB::shouldReceive('select')
            ->once()
            ->with(\Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM parts')), [3])
            ->andReturn([(object) ['binaries_id' => 3, 'parts' => 1, 'bytes' => 9]]);
        DB::shouldReceive('statement')
            ->once()
            ->with('UPDATE binaries SET currentparts = MAX(currentparts, ?), partsize = MAX(partsize, ?) WHERE id = ?', [1, 9, 3])
            ->andReturnTrue();
        $untouchable = new DeferredPartRecounts(static fn (): object => throw new RuntimeException('must not be called'));
        $handler = new BinaryHandler($untouchable);
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, [3 => true]);

        self::assertTrue($handler->syncPartCounts());
        self::assertSame(0, $untouchable->localCount());
    }

    /** @param  list<int>  $ids */
    private function handlerTouching(array $ids): BinaryHandler
    {
        $handler = new BinaryHandler($this->queue());
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, array_fill_keys($ids, true));

        return $handler;
    }

    private function queue(): DeferredPartRecounts
    {
        return new DeferredPartRecounts(fn (): object => $this->redis, fn (): int => $this->now);
    }

    /** A MariaDB stand-in that answers the recount's queries from $parts / $binaries / $held. */
    private function fakeMariaDb(): void
    {
        DB::shouldReceive('getDriverName')->andReturn('mariadb');
        DB::shouldReceive('transactionLevel')->andReturn(0);
        DB::shouldReceive('beginTransaction')->byDefault();
        DB::shouldReceive('commit')->byDefault();
        DB::shouldReceive('selectOne')->andReturn((object) ['t' => 50]);
        DB::shouldReceive('select')->andReturnUsing(function (string $sql, array $ids): array {
            if (str_contains($sql, 'FROM parts')) {
                return array_values(array_map(
                    fn (int $id): object => (object) ['binaries_id' => $id, 'parts' => $this->parts[$id][0], 'bytes' => $this->parts[$id][1]],
                    array_values(array_filter($ids, fn (int $id): bool => isset($this->parts[$id]))),
                ));
            }
            if (str_contains($sql, 'SKIP LOCKED')) {
                return array_map(
                    static fn (int $id): object => (object) ['id' => $id],
                    array_values(array_filter($ids, fn (int $id): bool => ! isset($this->held[$id]))),
                );
            }

            return array_map(
                fn (int $id): object => (object) ['id' => $id, 'currentparts' => $this->binaries[$id][0], 'partsize' => $this->binaries[$id][1], 'totalparts' => $this->binaries[$id][2] ?? 250],
                array_values(array_filter($ids, fn (int $id): bool => isset($this->binaries[$id]))),
            );
        });
        $record = function (string $sql, array $bindings = []): bool {
            $this->writes[] = [$sql, $bindings];

            return true;
        };
        DB::shouldReceive('statement')->andReturnUsing($record);
        DB::shouldReceive('update')->andReturnUsing(function (string $sql, array $bindings) use ($record): int {
            if ($this->forceTimesOut) {
                throw new QueryException('mariadb', $sql, $bindings, new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
            }
            $record($sql, $bindings);

            return 1;
        });
    }
}
