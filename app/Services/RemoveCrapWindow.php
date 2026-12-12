<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Release-id watermark for the REGEXP-only removecrap types.
 *
 * The removecrap lane runs every type with --time=4 once a minute, so each
 * release is re-evaluated against every blacklist regex ~240 times before it
 * leaves the window. For blacklist/blfiles/codec that was ~160 s/h of MariaDB
 * REGEXP work for zero deletions (audit P3).
 *
 * Incremental mode instead checks only releases newer than the last pass
 * (r.id > watermark) and, every full_sweep_minutes, re-runs the whole --time
 * window widened by the sweep interval. A release whose searchname or
 * release_files change after it was first checked (fixnames, post-processing)
 * is therefore still re-checked by a full sweep before it ages out: a change
 * at age < --time hours is seen by the next sweep at age < --time + interval.
 *
 * State lives in the distributed lock store because every type runs as its
 * own artisan process. Any cache failure falls back to the full window, i.e.
 * the old behaviour.
 */
class RemoveCrapWindow
{
    public const array INCREMENTAL_TYPES = ['blacklist', 'blfiles', 'codec'];

    private const string KEY_PREFIX = 'nntmux:removecrap:window:';

    /**
     * @return array{mode: 'full'|'incremental', after_id: int|null, extra_hours: int, ceiling_id: int, full_at: int}
     */
    public function plan(string $type): array
    {
        $sweepSeconds = $this->sweepMinutes() * 60;
        $now = now()->getTimestamp();
        $ceiling = (int) DB::table('releases')->max('id');

        $full = [
            'mode' => 'full',
            'after_id' => null,
            'extra_hours' => $sweepSeconds > 0 ? (int) ceil($sweepSeconds / 3600) : 0,
            'ceiling_id' => $ceiling,
            'full_at' => $now,
        ];

        if ($sweepSeconds <= 0) {
            return $full;
        }

        $state = $this->read($type);

        if ($state === null
            || $now - $state['full_at'] >= $sweepSeconds
            || $state['full_at'] > $now
            || $state['max_id'] > $ceiling
        ) {
            return $full;
        }

        return [
            'mode' => 'incremental',
            'after_id' => $state['max_id'],
            'extra_hours' => 0,
            'ceiling_id' => $ceiling,
            'full_at' => $state['full_at'],
        ];
    }

    /**
     * Record a completed pass. Only called after the handler finished, so a
     * pass that raised is retried from the old watermark.
     *
     * @param  array{mode: 'full'|'incremental', after_id: int|null, extra_hours: int, ceiling_id: int, full_at: int}  $plan
     */
    public function commit(string $type, array $plan): void
    {
        $sweepSeconds = $this->sweepMinutes() * 60;

        if ($sweepSeconds <= 0) {
            return;
        }

        try {
            $this->store()?->put(self::KEY_PREFIX.$type, [
                'max_id' => $plan['ceiling_id'],
                'full_at' => $plan['full_at'],
            ], max(3600, $sweepSeconds * 2));
        } catch (Throwable $e) {
            $this->logFailure('write', $e);
        }
    }

    public function sweepMinutes(): int
    {
        return max(0, (int) config('nntmux.removecrap_full_sweep_minutes', 60));
    }

    /**
     * @return array{max_id: int, full_at: int}|null
     */
    private function read(string $type): ?array
    {
        try {
            $state = $this->store()?->get(self::KEY_PREFIX.$type);
        } catch (Throwable $e) {
            $this->logFailure('read', $e);

            return null;
        }

        if (! is_array($state)
            || ! isset($state['max_id'], $state['full_at'])
            || ! is_int($state['max_id'])
            || ! is_int($state['full_at'])
        ) {
            return null;
        }

        return ['max_id' => $state['max_id'], 'full_at' => $state['full_at']];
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
        Log::debug('removecrap window '.$stage.' failed: '.$e->getMessage());
    }
}
