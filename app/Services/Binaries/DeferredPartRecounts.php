<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Binaries whose post-commit part recount was skipped because another
 * transaction held the row (SKIP LOCKED), waiting for a later retry.
 *
 * Two layers: a process-local map, always available, and a shared Redis
 * sorted set (member = binaries id, score = first time deferred) so that a
 * deferral outlives the process that made it: any binaries or backfill
 * worker retries it on its next recount. Redis is best effort. Any error
 * disables it for REDIS_BACKOFF_SECONDS and the local map carries on, so a
 * Redis outage never fails header ingest.
 */
final class DeferredPartRecounts
{
    public const REDIS_KEY = 'nntmux:binaries:recount-deferred';

    private const REDIS_BACKOFF_SECONDS = 60;

    /** GC for a key nobody drains any more (ingest stopped for good). */
    private const REDIS_KEY_TTL_SECONDS = 7 * 86_400;

    /** @var array<int, int> binaries id => first deferred unix time, per process */
    private static array $local = [];

    private static int $redisDownUntil = 0;

    private readonly Closure $connection;

    private readonly Closure $clock;

    /**
     * @param  (Closure(): object)|null  $connection  returns a Redis connection; tests inject a fake
     * @param  (Closure(): int)|null  $clock
     */
    public function __construct(?Closure $connection = null, ?Closure $clock = null)
    {
        $this->connection = $connection ?? static fn (): object => Redis::connection();
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @param  list<int>  $ids */
    public function defer(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $now = ($this->clock)();
        $members = [];
        foreach ($ids as $id) {
            self::$local[$id] ??= $now;
            $members[(string) $id] = self::$local[$id];
        }

        $this->redis(function (object $redis) use ($members): void {
            // NX: keep the first deferral time if another worker already queued it.
            $redis->zadd(self::REDIS_KEY, 'NX', $members);
            $redis->expire(self::REDIS_KEY, self::REDIS_KEY_TTL_SECONDS);
        }, null);
    }

    /**
     * Oldest deferred ids, local first, then the shared set.
     *
     * @return list<int>
     */
    public function retryCandidates(int $limit): array
    {
        return $this->oldest(PHP_INT_MAX, $limit);
    }

    /**
     * Ids deferred at least $maxAgeSeconds ago.
     *
     * @return list<int>
     */
    public function overdue(int $maxAgeSeconds, int $limit): array
    {
        return $this->oldest(($this->clock)() - $maxAgeSeconds, $limit);
    }

    /** @param  list<int>  $ids */
    public function resolve(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        foreach ($ids as $id) {
            unset(self::$local[$id]);
        }

        $this->redis(static function (object $redis) use ($ids): void {
            $redis->zrem(self::REDIS_KEY, ...array_map('strval', $ids));
        }, null);
    }

    public function localCount(): int
    {
        return \count(self::$local);
    }

    /** Tests only. */
    public static function resetProcessState(): void
    {
        self::$local = [];
        self::$redisDownUntil = 0;
    }

    /** @return list<int> */
    private function oldest(int $maxScore, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $local = array_filter(self::$local, static fn (int $since): bool => $since <= $maxScore);
        asort($local, SORT_NUMERIC);
        $ids = array_slice(array_keys($local), 0, $limit);

        $remaining = $limit - \count($ids);
        if ($remaining > 0) {
            /** @var array<int|string, mixed> $shared */
            $shared = $this->redis(
                static fn (object $redis): mixed => $redis->zrangebyscore(
                    self::REDIS_KEY,
                    '-inf',
                    $maxScore === PHP_INT_MAX ? '+inf' : (string) $maxScore,
                    ['limit' => [0, $limit]],
                ),
                [],
            );
            foreach (\is_array($shared) ? $shared : [] as $member) {
                $id = (int) $member;
                if ($id > 0 && ! isset($local[$id])) {
                    $ids[] = $id;
                    if (--$remaining === 0) {
                        break;
                    }
                }
            }
        }

        return $ids;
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
            Log::warning('Deferred binary recount: Redis unavailable, using the process-local queue', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'backoff_seconds' => self::REDIS_BACKOFF_SECONDS,
            ]);

            return $fallback;
        }
    }
}
