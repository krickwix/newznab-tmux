<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Longer-lived memo for exporter gauges that move slowly but cost a lot.
 *
 * The rendered body is only reused for metrics_render_cache_seconds (60 s), so
 * anything computed inside build() runs about once a minute. Most of that is
 * cheap, but the two srrdb counters were measured at 1.4 s (COUNT(*) over
 * 7.5M predb_crcs rows) and 1.0 s (the predb anti-join) per render, which made
 * predb_crcs_predb_id_index the most-read index in the schema (40.7G reads in
 * 3.6 days). Those numbers only change when an srrdb import runs, so they get
 * their own window here, independent of the render cache.
 *
 * Fails open like MetricsRenderCache: caching off, nothing stored, a malformed
 * entry or an unreachable store all mean "compute it now". A compute that
 * raises is not cached and the exception reaches render()'s try/catch as
 * before.
 */
class SlowGaugeCache
{
    private const string PREFIX = 'nntmux:metrics:slow-gauge:';

    /**
     * @param  callable(): array<string, int>  $compute
     * @return array<string, int>
     */
    public function remember(string $key, callable $compute): array
    {
        $ttl = $this->ttl();

        if ($ttl <= 0) {
            return $compute();
        }

        $store = $this->store();

        try {
            $entry = $store?->get(self::PREFIX.$key);
        } catch (Throwable $e) {
            $this->logFailure('read', $e);
            $entry = null;
        }

        if (is_array($entry) && $entry !== [] && $this->isIntMap($entry)) {
            /** @var array<string, int> $entry */
            return $entry;
        }

        $values = $compute();

        try {
            $store?->put(self::PREFIX.$key, $values, $ttl);
        } catch (Throwable $e) {
            $this->logFailure('write', $e);
        }

        return $values;
    }

    public function ttl(): int
    {
        return max(0, (int) config('nntmux.metrics_slow_gauge_cache_seconds', 900));
    }

    /**
     * @param  array<mixed>  $entry
     */
    private function isIntMap(array $entry): bool
    {
        foreach ($entry as $name => $value) {
            if (! is_string($name) || ! is_int($value)) {
                return false;
            }
        }

        return true;
    }

    private function store(): ?Repository
    {
        try {
            return Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
        } catch (Throwable $e) {
            $this->logFailure('resolve', $e);

            return null;
        }
    }

    private function logFailure(string $stage, Throwable $e): void
    {
        if (config('app.debug') === true) {
            Log::debug('Metrics slow gauge cache '.$stage.' failed: '.$e->getMessage());
        }
    }
}
