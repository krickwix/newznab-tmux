<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinaryHandler;
use App\Services\Binaries\DeferredPartRecounts;
use App\Services\Binaries\IncrementalPartRecounts;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * NNTMUX_RECOUNT_INCREMENTAL: large binaries get the batch's inserted-row
 * count added instead of a COUNT(*) over all their parts, capped one below
 * the completion bar, with an exact count on the cap, after the TTL, and
 * whenever the inserted count is unknown. The fake below keeps the binaries
 * counters and the parts per binary, and applies the recount's writes, so
 * the tests assert on resulting counters, not only on SQL.
 */
class BinaryHandlerIncrementalRecountTest extends TestCase
{
    private int $now = 2_000_000;

    /** @var array<int, array{0:int,1:int,2:int}> id => [currentparts, partsize, totalparts] */
    private array $binaries = [];

    /** @var array<int, array{0:int,1:int}> id => [parts rows, bytes] */
    private array $parts = [];

    /** @var array<int, true> */
    private array $held = [];

    /** @var list<list<int>> ids of every COUNT over parts */
    private array $partCounts = [];

    /** @var list<string> */
    private array $writes = [];

    private object $redis;

    private bool $redisDown = false;

    private mixed $completion = 94;

    protected function setUp(): void
    {
        parent::setUp();
        DeferredPartRecounts::resetProcessState();
        IncrementalPartRecounts::resetProcessState();
        config()->set('nntmux.ingest_recount_incremental', true);
        config()->set('nntmux.ingest_recount_incremental_min_parts', 1000);
        config()->set('nntmux.ingest_recount_incremental_exact_seconds', 300);
        config()->set('nntmux.ingest_recount_batch_size', 200);
        config()->set('nntmux.ingest_recount_defer_max_seconds', 300);
        $test = $this;
        $this->redis = new class($test)
        {
            /** @var array<string, int> key => expires at */
            public array $keys = [];

            /** @var array<string, int> deferred set */
            public array $set = [];

            public function __construct(private readonly BinaryHandlerIncrementalRecountTest $test) {}

            public function mget(array $keys): array
            {
                return array_map(fn (string $k): ?string => ($this->keys[$k] ?? 0) > $this->test->now() ? '1' : null, $keys);
            }

            public function setex(string $key, int $ttl, string $value): bool
            {
                $this->keys[$key] = $this->test->now() + $ttl;

                return true;
            }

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

                return array_slice(array_keys(array_filter($set, static fn (int $s): bool => $max === '+inf' || $s <= (int) $max)), 0, $options['limit'][1]);
            }

            public function zrem(string $key, string ...$members): int
            {
                foreach ($members as $member) {
                    unset($this->set[$member]);
                }

                return 1;
            }
        };
        $this->fakeMariaDb();
    }

    protected function tearDown(): void
    {
        DeferredPartRecounts::resetProcessState();
        IncrementalPartRecounts::resetProcessState();
        parent::tearDown();
    }

    public function now(): int
    {
        return $this->now;
    }

    public function test_env_off_counts_every_binary_exactly_as_before(): void
    {
        config()->set('nntmux.ingest_recount_incremental', false);
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5010, 50_100]];

        $this->sync([7], [7 => [10, 100]]);

        self::assertSame([[7]], $this->partCounts);
        self::assertSame(['greatest'], $this->writes);
        self::assertSame([5010, 50_100, 20_000], $this->binaries[7]);
        self::assertSame([], $this->redis->keys, 'no exact-time bookkeeping when off');
        self::assertSame([], IncrementalPartRecounts::counters());
    }

    public function test_below_the_cap_the_inserted_count_is_added_without_counting_parts(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->sync([7], [7 => [0, 0]]); // first sight: no exact time yet
        self::assertSame(['exact_ttl' => 1], IncrementalPartRecounts::counters());

        $this->partCounts = [];
        $this->writes = [];
        $this->insertParts(7, 25, 250);
        $this->sync([7], [7 => [25, 250]]);

        self::assertSame([], $this->partCounts, 'no COUNT over parts');
        self::assertSame(['add'], $this->writes);
        self::assertSame([5025, 50_250, 20_000], $this->binaries[7]);
        self::assertSame(1, IncrementalPartRecounts::counters()['incremental']);
    }

    public function test_reaching_the_cap_takes_the_exact_count(): void
    {
        // completion 94 % of 2000: bar 1880, cap 1879.
        $this->binaries = [7 => [1870, 18_700, 2000]];
        $this->parts = [7 => [1870, 18_700]];
        $this->markFresh(7);

        $this->insertParts(7, 9, 90);
        $this->sync([7], [7 => [9, 90]]);
        self::assertSame(1879, $this->binaries[7][0], 'exactly at the cap is still incremental');
        self::assertSame([], $this->partCounts);

        $this->insertParts(7, 1, 10);
        $this->sync([7], [7 => [1, 10]]);
        self::assertSame([[7]], $this->partCounts);
        self::assertSame([1880, 18_800, 2000], $this->binaries[7]);
        self::assertSame(1, IncrementalPartRecounts::counters()['exact_cap']);
    }

    public function test_an_exact_count_runs_once_the_last_one_is_older_than_the_ttl(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->markFresh(7);

        $this->now += 299;
        $this->insertParts(7, 3, 30);
        $this->sync([7], [7 => [3, 30]]);
        self::assertSame([], $this->partCounts);

        $this->now += 2;
        $this->insertParts(7, 3, 30);
        $this->sync([7], [7 => [3, 30]]);
        self::assertSame([[7]], $this->partCounts);
        self::assertSame(5006, $this->binaries[7][0]);
        self::assertSame(1, IncrementalPartRecounts::counters()['exact_ttl']);

        // ... and that exact count starts a new TTL window.
        $this->partCounts = [];
        $this->insertParts(7, 1, 10);
        $this->sync([7], [7 => [1, 10]]);
        self::assertSame([], $this->partCounts);
        self::assertSame(5007, $this->binaries[7][0]);
    }

    public function test_an_unknown_inserted_count_takes_the_exact_count(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000], 9 => [3000, 30_000, 9000]];
        $this->parts = [7 => [5000, 50_000], 9 => [3000, 30_000]];
        $this->markFresh(7, 9);

        // 9 shared a statement where INSERT IGNORE dropped rows: no tally.
        $this->insertParts(7, 2, 20);
        $this->insertParts(9, 4, 40);
        $this->sync([7, 9], [7 => [2, 20]]);

        self::assertSame([[9]], $this->partCounts);
        self::assertSame(5002, $this->binaries[7][0]);
        self::assertSame(3004, $this->binaries[9][0]);
        self::assertSame(['incremental' => 1, 'exact_unknown' => 1], IncrementalPartRecounts::counters());
    }

    public function test_duplicates_counted_by_an_exact_count_and_an_increment_are_removed_by_the_next_exact_count(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->markFresh(7);

        // Chunk A commits 10 parts; before A's own recount, another worker's
        // exact count (TTL) sees them; then A adds its 10: over-count by 10.
        $this->insertParts(7, 10, 100);
        $this->now += 301;
        $this->sync([7], []);
        self::assertSame(5010, $this->binaries[7][0]);
        $this->sync([7], [7 => [10, 100]]);
        self::assertSame(5020, $this->binaries[7][0], 'the race over-counts');

        // The next exact count SETs the real count back (not GREATEST).
        $this->now += 301;
        $this->sync([7], []);
        self::assertSame([5010, 50_100, 20_000], $this->binaries[7]);
    }

    public function test_a_held_large_binary_is_deferred_and_counted_exactly_on_retry(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->markFresh(7);
        $this->held = [7 => true];

        $this->insertParts(7, 5, 50);
        $this->sync([7], [7 => [5, 50]]);
        self::assertSame(5000, $this->binaries[7][0]);
        self::assertArrayHasKey('7', $this->redis->set);

        $this->held = [];
        $this->sync([], []);
        self::assertSame([[7]], $this->partCounts);
        self::assertSame(5005, $this->binaries[7][0]);
        self::assertSame([], $this->redis->set);
        self::assertSame(1, IncrementalPartRecounts::counters()['exact_retry']);
    }

    public function test_redis_down_counts_large_binaries_exactly(): void
    {
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->markFresh(7);
        $this->redisDown = true;

        $this->insertParts(7, 5, 50);
        $this->sync([7], [7 => [5, 50]]);

        self::assertSame([[7]], $this->partCounts);
        self::assertSame(5005, $this->binaries[7][0]);
    }

    public function test_small_binaries_stay_on_the_exact_path(): void
    {
        $this->binaries = [3 => [999, 9990, 2000]];
        $this->parts = [3 => [1004, 10_040]];

        $this->sync([3], [3 => [5, 50]]);

        self::assertSame([[3]], $this->partCounts);
        self::assertSame(['greatest'], $this->writes);
        self::assertSame(1004, $this->binaries[3][0]);
        self::assertSame([], IncrementalPartRecounts::counters());
    }

    public function test_overflowed_binaries_are_still_dropped_before_any_count(): void
    {
        // 4 x 250 parts and >= 1000: the #123 guard drops it at the counter read.
        $this->binaries = [7 => [1000, 10_000, 250]];
        $this->parts = [7 => [1001, 10_010]];
        $this->markFresh(7);

        $handler = $this->sync([7], [7 => [1, 10]]);

        self::assertSame([], $this->partCounts);
        self::assertSame([], $this->writes);
        self::assertSame(1, $handler->recountOverflowSkips());
    }

    public function test_an_increment_never_crosses_the_overflow_limit(): void
    {
        // Already past totalparts (300/250, not overflowed): cap 234 < 300, so
        // every batch is counted exactly and the guard sees the real count.
        config()->set('nntmux.ingest_recount_incremental_min_parts', 100);
        $this->binaries = [7 => [300, 3000, 250]];
        $this->parts = [7 => [300, 3000]];
        $this->markFresh(7);

        $this->insertParts(7, 700, 7000);
        $this->sync([7], [7 => [700, 7000]]);

        self::assertSame([[7]], $this->partCounts);
        self::assertSame(1000, $this->binaries[7][0]);
        self::assertTrue(BinaryHandler::isOverflowed($this->binaries[7][0], 250));
        self::assertSame(1, IncrementalPartRecounts::counters()['exact_cap']);
    }

    public function test_unknown_completion_setting_never_increments(): void
    {
        $this->completion = null;
        $this->binaries = [7 => [5000, 50_000, 20_000]];
        $this->parts = [7 => [5000, 50_000]];
        $this->markFresh(7);

        $this->insertParts(7, 1, 10);
        $this->sync([7], [7 => [1, 10]]);

        self::assertSame([[7]], $this->partCounts);
        self::assertSame(['exact_cap' => 1], IncrementalPartRecounts::counters());
    }

    /**
     * Readiness never early: many batches with random sizes, duplicate
     * statements (unknown tallies), TTL expiries and the commit/recount race.
     * After every recount, currentparts >= bar implies parts >= bar, and the
     * counter never falls below the parts of chunks whose recount is done.
     */
    public function test_readiness_never_fires_before_the_parts_exist(): void
    {
        mt_srand(10);
        $total = 4000;
        $bar = (int) ceil($total * 94 / 100);
        $this->binaries = [7 => [1000, 10_000, $total]];
        $this->parts = [7 => [1000, 10_000]];
        $racedFirst = false;

        for ($i = 0; $i < 600 && $this->parts[7][0] < $total; $i++) {
            $this->now += mt_rand(0, 40);
            $n = min(mt_rand(0, 12), $total - $this->parts[7][0]);
            $this->insertParts(7, $n, $n * 10);
            $tally = mt_rand(0, 9) === 0 ? [] : [7 => [$n, $n * 10]];

            if (mt_rand(0, 6) === 0) {
                // Another worker's recount (exact or deferred retry) lands
                // between this chunk's commit and its own recount.
                $this->now += 301;
                $this->sync([7], []);
                $racedFirst = true;
            }
            $this->sync([7], $tally);

            [$current] = $this->binaries[7];
            if ($current >= $bar) {
                self::assertGreaterThanOrEqual($bar, $this->parts[7][0], "batch {$i}: counter {$current} at the bar before the parts");
            }
            self::assertGreaterThanOrEqual($this->parts[7][0], $current, "batch {$i}: under-count");
            self::assertLessThanOrEqual(max($bar - 1, $this->parts[7][0]), $current, "batch {$i}: over-count past the cap");
        }

        self::assertTrue($racedFirst);
        self::assertSame($total, $this->parts[7][0]);
        self::assertSame($total, $this->binaries[7][0], 'the last batch lands the exact count');
        self::assertGreaterThan(0, IncrementalPartRecounts::counters()['incremental']);
    }

    /** @param  array<int, array{0:int,1:int}>  $tally */
    private function sync(array $touched, array $tally): BinaryHandler
    {
        $handler = new BinaryHandler(
            new DeferredPartRecounts(fn (): object => $this->redis, fn (): int => $this->now),
            new IncrementalPartRecounts(
                fn (): object => $this->redisDown ? throw new RuntimeException('Connection refused') : $this->redis,
                fn (): int => $this->now,
                fn (): mixed => $this->completion,
            ),
        );
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, array_fill_keys($touched, true));
        $handler->noteInsertedParts($tally);
        self::assertTrue($handler->syncPartCounts());

        return $handler;
    }

    private function insertParts(int $id, int $parts, int $bytes): void
    {
        $this->parts[$id][0] += $parts;
        $this->parts[$id][1] += $bytes;
    }

    private function markFresh(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->redis->keys[IncrementalPartRecounts::REDIS_KEY_PREFIX.$id] = $this->now + 300;
        }
    }

    private function fakeMariaDb(): void
    {
        DB::shouldReceive('getDriverName')->andReturn('mariadb');
        DB::shouldReceive('transactionLevel')->andReturn(0);
        DB::shouldReceive('beginTransaction')->byDefault();
        DB::shouldReceive('commit')->byDefault();
        DB::shouldReceive('rollBack')->byDefault();
        DB::shouldReceive('selectOne')->andReturn((object) ['t' => 50]);
        DB::shouldReceive('select')->andReturnUsing(function (string $sql, array $ids): array {
            if (str_contains($sql, 'FROM parts')) {
                $this->partCounts[] = $ids;

                return array_values(array_map(
                    fn (int $id): object => (object) ['binaries_id' => $id, 'parts' => $this->parts[$id][0], 'bytes' => $this->parts[$id][1]],
                    array_values(array_filter($ids, fn (int $id): bool => ($this->parts[$id][0] ?? 0) > 0)),
                ));
            }
            $rows = array_values(array_filter($ids, fn (int $id): bool => isset($this->binaries[$id])
                && (! str_contains($sql, 'SKIP LOCKED') || ! isset($this->held[$id]))));

            return array_map(fn (int $id): object => (object) [
                'id' => $id,
                'currentparts' => $this->binaries[$id][0],
                'partsize' => $this->binaries[$id][1],
                'totalparts' => $this->binaries[$id][2],
            ], $rows);
        });
        DB::shouldReceive('statement')->andReturnUsing(function (string $sql, array $bindings = []): bool {
            if (! str_starts_with($sql, 'UPDATE binaries b INNER JOIN (')) {
                return true;
            }
            $mode = match (true) {
                str_contains($sql, 'GREATEST') => 'greatest',
                str_contains($sql, 'b.currentparts + u.parts') => 'add',
                str_contains($sql, 'b.currentparts = u.parts') => 'set',
            };
            $this->writes[] = $mode;
            foreach (array_chunk($bindings, 3) as [$id, $parts, $bytes]) {
                [$current, $size] = $this->binaries[$id];
                $this->binaries[$id][0] = match ($mode) {
                    'greatest' => max($current, $parts),
                    'add' => $current + $parts,
                    'set' => $parts,
                };
                $this->binaries[$id][1] = match ($mode) {
                    'greatest' => max($size, $bytes),
                    'add' => $size + $bytes,
                    'set' => $bytes,
                };
            }

            return true;
        });
    }
}
