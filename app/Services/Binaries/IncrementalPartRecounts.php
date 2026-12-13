<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Models\Settings;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Policy and bookkeeping for the incremental part recount of large binaries
 * (NNTMUX_RECOUNT_INCREMENTAL, default off).
 *
 * The post-commit recount COUNTs every part of every touched binary. A big
 * file still being posted (3k-26k parts) is touched by every batch and so
 * re-counted in full every batch: it10 measured that at 20.6% of MariaDB
 * time. For such a binary (stored currentparts >= min_parts) the batch's own
 * inserted-row count is added to the counter instead, under three limits:
 *  - the result must stay at or below cap(): one under the lowest
 *    completion bar any readiness predicate applies, so an incremented
 *    counter can never make a binary look complete; reaching it takes an
 *    exact count;
 *  - an exact count runs at least every exact_seconds per binary. The time
 *    of the last one lives in Redis, one key per binary with that TTL, so
 *    the key set is bounded by the large binaries touched in one TTL. A
 *    missing key (expired, never set, Redis down) means "count exactly";
 *  - an unknown inserted count (a statement whose INSERT IGNORE dropped
 *    some rows, a deferred retry) always takes the exact count.
 */
final class IncrementalPartRecounts
{
    public const REDIS_KEY_PREFIX = 'nntmux:binaries:recount-exact:';

    private const REDIS_BACKOFF_SECONDS = 60;

    private const COMPLETION_CACHE_SECONDS = 60;

    private const LOG_INTERVAL_SECONDS = 60;

    /** @var array<string, int> process-lifetime recount tallies */
    private static array $counters = [];

    /** @var array<string, int> tallies since the last log line */
    private static array $sinceLog = [];

    private static int $lastLogAt = 0;

    private static int $redisDownUntil = 0;

    private readonly Closure $connection;

    private readonly Closure $clock;

    private readonly Closure $completionPercent;

    private ?int $completion = null;

    private int $completionReadAt = 0;

    /**
     * @param  (Closure(): object)|null  $connection  returns a Redis connection; tests inject a fake
     * @param  (Closure(): int)|null  $clock
     * @param  (Closure(): mixed)|null  $completionPercent  raw `completionpercent` setting
     */
    public function __construct(?Closure $connection = null, ?Closure $clock = null, ?Closure $completionPercent = null)
    {
        $this->connection = $connection ?? static fn (): object => Redis::connection();
        $this->clock = $clock ?? static fn (): int => time();
        $this->completionPercent = $completionPercent ?? static fn (): mixed => Settings::settingValue('completionpercent');
    }

    public function enabled(): bool
    {
        return (bool) config('nntmux.ingest_recount_incremental', false);
    }

    public function minParts(): int
    {
        return max(1, (int) config('nntmux.ingest_recount_incremental_min_parts', 1000));
    }

    public function exactSeconds(): int
    {
        return max(1, (int) config('nntmux.ingest_recount_incremental_exact_seconds', 300));
    }

    /**
     * Highest counter an increment may produce: one below
     * min(totalparts, CEIL(totalparts * completionpercent / 100)), the bars
     * of `currentparts >= totalparts` and `currentparts >= CEIL(totalparts *
     * completion / 100)` (ReleaseProcessingService, NzbBacklogCreationService,
     * PipelineSnapshotRepository). Completion is normalised the way they do
     * (<= 0 means 100). -1 (never increment) when either is unknown.
     */
    public function cap(int $totalParts): int
    {
        $completion = $this->completion();
        if ($totalParts <= 0 || $completion === null) {
            return -1;
        }

        return min($totalParts, (int) ceil($totalParts * $completion / 100)) - 1;
    }

    /**
     * Ids whose last exact count is younger than exactSeconds().
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    public function freshExact(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $values = $this->redis(
            static fn (object $redis): mixed => $redis->mget(array_map(
                static fn (int $id): string => self::REDIS_KEY_PREFIX.$id,
                $ids,
            )),
            [],
        );

        $fresh = [];
        foreach (array_values(\is_array($values) ? $values : []) as $i => $value) {
            if ($value !== null && $value !== false && isset($ids[$i])) {
                $fresh[$ids[$i]] = true;
            }
        }

        return $fresh;
    }

    /** @param  list<int>  $ids  binaries just counted exactly */
    public function markExact(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $ttl = $this->exactSeconds();
        $now = ($this->clock)();
        $this->redis(static function (object $redis) use ($ids, $ttl, $now): void {
            foreach ($ids as $id) {
                $redis->setex(self::REDIS_KEY_PREFIX.$id, $ttl, (string) $now);
            }
        }, null);
    }

    /**
     * Count recount outcomes: `incremental`, or `exact_<reason>` with reason
     * unknown (inserted count not known), retry (deferred id), ttl (no exact
     * count within exact_seconds) or cap (the increment would reach cap()).
     * A summary is logged at most once per LOG_INTERVAL_SECONDS.
     */
    public function record(string $outcome, int $count = 1): void
    {
        if ($count <= 0) {
            return;
        }

        self::$counters[$outcome] = (self::$counters[$outcome] ?? 0) + $count;
        self::$sinceLog[$outcome] = (self::$sinceLog[$outcome] ?? 0) + $count;

        $now = ($this->clock)();
        if (self::$lastLogAt === 0) {
            self::$lastLogAt = $now;
        }
        if ($now - self::$lastLogAt >= self::LOG_INTERVAL_SECONDS) {
            $this->flushLog($now);
        }
    }

    /** @return array<string, int> process-lifetime tallies, see record() */
    public static function counters(): array
    {
        return self::$counters;
    }

    /** Tests only. */
    public static function resetProcessState(): void
    {
        self::$counters = [];
        self::$sinceLog = [];
        self::$lastLogAt = 0;
        self::$redisDownUntil = 0;
    }

    private function flushLog(int $now): void
    {
        $since = self::$sinceLog;
        $exact = 0;
        foreach ($since as $outcome => $count) {
            if (str_starts_with($outcome, 'exact_')) {
                $exact += $count;
            }
        }
        ksort($since);
        Log::info('Binary part-count recounts of large binaries', [
            'incremental' => $since['incremental'] ?? 0,
            'exact' => $exact,
            'by_outcome' => $since,
            'window_seconds' => $now - self::$lastLogAt,
        ]);
        self::$sinceLog = [];
        self::$lastLogAt = $now;
    }

    private function completion(): ?int
    {
        $now = ($this->clock)();
        if ($this->completionReadAt === 0 || $now - $this->completionReadAt >= self::COMPLETION_CACHE_SECONDS) {
            try {
                $raw = ($this->completionPercent)();
                $this->completion = is_numeric($raw)
                    ? ((int) $raw <= 0 ? 100 : min(100, (int) $raw))
                    : null;
            } catch (Throwable) {
                $this->completion = null;
            }
            $this->completionReadAt = $now;
        }

        return $this->completion;
    }

    /**
     * @template T
     *
     * @param  Closure(object): T  $call
     * @param  T  $fallback
     * @return T
     */
    private function redis(Closure $call, mixed $fallback): mixed
    {
        $now = ($this->clock)();
        if ($now < self::$redisDownUntil) {
            return $fallback;
        }

        try {
            return $call(($this->connection)());
        } catch (Throwable $e) {
            self::$redisDownUntil = $now + self::REDIS_BACKOFF_SECONDS;
            Log::warning('Incremental binary recount: Redis unavailable, counting large binaries exactly', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'backoff_seconds' => self::REDIS_BACKOFF_SECONDS,
            ]);

            return $fallback;
        }
    }
}
