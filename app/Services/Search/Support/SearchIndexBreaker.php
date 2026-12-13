<?php

declare(strict_types=1);

namespace App\Services\Search\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fleet-wide circuit breaker for a search table that is permanently missing.
 *
 * When Manticore answers "table 'x' absent" or "unknown table 'x'", every
 * further write to that table fails the same way until someone recreates it.
 * Retrying (100 ms sleep, a second round trip, then up to three queued
 * ReindexReleaseJobs per release) only burns CPU and floods the log, so the
 * first such error trips this breaker for every pod through the shared cache:
 *
 * - `search:index:breaker:open:{table}` (TTL) - while present, writes skip.
 * - `search:index:breaker:tripped:{table}` (no TTL) - remembers the table is
 *   down after the TTL key expires, so the next writer re-probes it once
 *   (guarded by a probe lock) instead of resuming blind writes.
 *
 * Transient errors (connection refused, timeouts) never trip it: those are
 * exactly what the existing retry path is for.
 *
 * Releases written while the breaker is open are never indexed, so closing
 * it logs, once, that a full repopulate is required.
 */
final class SearchIndexBreaker
{
    public const string REPOPULATE_COMMAND = 'php artisan nntmux:populate --manticore --releases';

    private const string OPEN_PREFIX = 'search:index:breaker:open:';

    private const string TRIPPED_PREFIX = 'search:index:breaker:tripped:';

    private const string PROBE_LOCK_PREFIX = 'search:index:breaker:probe_lock:';

    private const string SKIPPED_PREFIX = 'search:index:breaker:skipped:';

    /**
     * Manticore's wording for a table it does not serve. Deliberately narrow:
     * anything else (timeouts, refused connections, 5xx) is not permanent.
     */
    private const string PERMANENT_PATTERN = "/table\s+'[^']*'\s+absent|unknown\s+(local\s+)?(table|index)|no\s+such\s+(table|index)/i";

    /**
     * A healthy table costs two cache reads per write without this; remember
     * "not tripped" in-process briefly. Another pod's trip is seen within it.
     */
    private const float HEALTHY_MEMO_SECONDS = 5.0;

    /** @var array<string, float> table => microtime when last seen healthy */
    private array $healthySeenAt = [];

    public function __construct(private readonly ?Repository $store = null) {}

    public function enabled(): bool
    {
        return (bool) config('search.breaker.enabled', true);
    }

    public function ttlSeconds(): int
    {
        $ttl = (int) config('search.breaker.ttl_seconds', 300);

        return $ttl > 0 ? $ttl : 300;
    }

    public static function isPermanentSchemaError(Throwable $e): bool
    {
        return preg_match(self::PERMANENT_PATTERN, $e->getMessage()) === 1;
    }

    /**
     * Whether writes to $table should be skipped right now.
     *
     * Once the TTL has lapsed on a tripped table, exactly one caller across the
     * fleet runs $probe (one cheap request); the others keep skipping until it
     * reports. $probe returns true when the table is served again; it may throw.
     *
     * @param  callable(): bool  $probe
     */
    public function shouldSkip(string $table, callable $probe): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $seen = $this->healthySeenAt[$table] ?? null;
        if ($seen !== null && (microtime(true) - $seen) < self::HEALTHY_MEMO_SECONDS) {
            return false;
        }

        try {
            $store = $this->store();
            if ($store->has(self::OPEN_PREFIX.$table)) {
                return true;
            }

            $trippedAt = $store->get(self::TRIPPED_PREFIX.$table);
            if ($trippedAt === null) {
                $this->healthySeenAt[$table] = microtime(true);

                return false;
            }

            if (! $store->add(self::PROBE_LOCK_PREFIX.$table, 1, $this->ttlSeconds())) {
                return true;
            }
        } catch (Throwable) {
            // The breaker is an optimisation; a cache outage must not stop indexing.
            return false;
        }

        $present = false;
        $error = null;
        try {
            $present = $probe();
        } catch (Throwable $e) {
            $error = $e;
        }

        if ($present) {
            $this->close($table, (int) $trippedAt);

            return false;
        }

        // Still absent, or the probe could not tell (Manticore unreachable):
        // stay open for another TTL rather than resume failing writes.
        $this->reopen($table);
        if ($error !== null && ! self::isPermanentSchemaError($error)) {
            Log::info('ManticoreSearch: search index breaker probe inconclusive, staying open', [
                'table' => $table,
                'error' => $error->getMessage(),
            ]);
        }

        return true;
    }

    public function trip(string $table, Throwable $cause): void
    {
        if (! $this->enabled()) {
            return;
        }

        unset($this->healthySeenAt[$table]);

        try {
            $store = $this->store();
            $store->put(self::OPEN_PREFIX.$table, 1, $this->ttlSeconds());
            if ($store->add(self::TRIPPED_PREFIX.$table, time())) {
                Log::error('ManticoreSearch: search table is not served; skipping writes to it', [
                    'table' => $table,
                    'error' => $cause->getMessage(),
                    'reprobe_every_seconds' => $this->ttlSeconds(),
                    'after_recreating_the_table_run' => self::REPOPULATE_COMMAND,
                ]);
            }
        } catch (Throwable) {
            // Best effort: without the cache every write simply fails as before.
        }
    }

    public function recordSkipped(string $table): void
    {
        try {
            $store = $this->store();
            if ($store->increment(self::SKIPPED_PREFIX.$table) === false) {
                $store->forever(self::SKIPPED_PREFIX.$table, 1);
            }
        } catch (Throwable) {
            // Counting only.
        }
    }

    /**
     * @return array{available: bool, tripped: bool, skipped: int}
     */
    public function snapshot(string $table): array
    {
        try {
            $store = $this->store();

            return [
                'available' => true,
                'tripped' => $store->get(self::TRIPPED_PREFIX.$table) !== null,
                'skipped' => (int) $store->get(self::SKIPPED_PREFIX.$table, 0),
            ];
        } catch (Throwable) {
            return ['available' => false, 'tripped' => false, 'skipped' => 0];
        }
    }

    private function reopen(string $table): void
    {
        try {
            $this->store()->put(self::OPEN_PREFIX.$table, 1, $this->ttlSeconds());
        } catch (Throwable) {
            // Best effort.
        }
    }

    private function close(string $table, int $trippedAt): void
    {
        try {
            $store = $this->store();
            $store->forget(self::OPEN_PREFIX.$table);
            $store->forget(self::PROBE_LOCK_PREFIX.$table);
            $store->forget(self::TRIPPED_PREFIX.$table);
        } catch (Throwable) {
            // Best effort.
        }

        Log::warning('ManticoreSearch: search table is served again; writes resumed. Releases written while it was down were NOT indexed: run a full repopulate', [
            'table' => $table,
            'down_since' => $trippedAt > 0 ? date(DATE_ATOM, $trippedAt) : null,
            'run' => self::REPOPULATE_COMMAND,
        ]);
    }

    private function store(): Repository
    {
        return $this->store ?? Cache::store();
    }
}
