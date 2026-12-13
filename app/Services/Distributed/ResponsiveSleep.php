<?php

declare(strict_types=1);

namespace App\Services\Distributed;

use Closure;
use Throwable;

/**
 * Sleep between worker passes in slices, waking early once the orchestrator
 * publishes a shorter timer for the lane.
 *
 * A lane plans its sleep from the timer it read before the pass. When that
 * read lands in a one-generation fail-safe or pressure spike (binaries 300 s
 * or 160 s, nzb-backlog and releases 180 s), the lane used to hold the long
 * value even though the orchestrator was back to a 10-30 s cadence within
 * one ~20 s cycle. Each slice re-reads the lane's timer and the lease; the
 * sleep then ends once the time already slept reaches the newly published
 * timer.
 *
 * Safety:
 *  - the sleep is only ever shortened, never lengthened;
 *  - it never ends before the newly published (lane-clamped) timer;
 *  - a stale, expired or non-active lease never shortens it, so fail-safe
 *    timers hold whenever the controller is not demonstrably alive;
 *  - a failed read keeps the sleep already chosen.
 */
final class ResponsiveSleep
{
    /** Lane => orchestrator timer setting that governs its sleep. */
    public const array LANE_TIMERS = [
        'releases' => 'orchestrator_rel_timer',
        'binaries' => 'orchestrator_bins_timer',
        'nzb-backlog' => 'orchestrator_nzb_timer',
        'backfill' => 'orchestrator_back_timer',
    ];

    /** @var Closure(int): void */
    private Closure $pause;

    /** @param  (Closure(int): void)|null  $pause */
    public function __construct(?Closure $pause = null)
    {
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public static function enabledFor(string $job): bool
    {
        if (! array_key_exists($job, self::LANE_TIMERS)) {
            return false;
        }

        $disabled = config('nntmux.distributed_responsive_sleep_disabled_lanes', []);

        return ! (is_array($disabled) && in_array($job, $disabled, true));
    }

    public static function sliceSeconds(): int
    {
        return max(1, min(60, (int) config('nntmux.distributed_control_sleep_slice_seconds', 5)));
    }

    /**
     * Lane-specific settings to read alongside mode, lease and exit.
     *
     * @return list<string>
     */
    public static function controlKeys(string $job): array
    {
        $keys = [self::LANE_TIMERS[$job]];
        if ($job === 'releases') {
            $keys[] = 'releases_run';
        }

        return $keys;
    }

    /**
     * The sleep target after a control read. 0 means "wake now".
     *
     * @param  array{fresh?: bool, settings?: array<string, mixed>}  $controls
     */
    public static function target(string $job, int $current, array $controls): int
    {
        if (($controls['fresh'] ?? false) !== true || ! array_key_exists($job, self::LANE_TIMERS)) {
            return $current;
        }

        $settings = $controls['settings'] ?? [];
        $freshActiveLease = (string) ($settings['orchestrator_mode'] ?? '') === 'active'
            && (int) ($settings['orchestrator_lease_until'] ?? 0) >= time();
        if (! $freshActiveLease) {
            return $current;
        }

        if ((int) ($settings['exit'] ?? 0) === 1) {
            return 0;
        }
        if ($job === 'releases' && (int) ($settings['releases_run'] ?? 1) === 0) {
            return 0;
        }

        $raw = $settings[self::LANE_TIMERS[$job]] ?? null;
        if (! is_numeric($raw)) {
            return $current;
        }

        // Clamp exactly as DistributedJobCatalog does when it plans the next
        // pass, so a wake never undercuts the cadence the plan would choose.
        $timer = $job === 'nzb-backlog'
            ? max(20, min(180, (int) $raw))
            : max(1, (int) $raw);

        return min($current, $timer);
    }

    /**
     * Sleep up to $seconds, re-reading controls after each slice.
     *
     * @param  Closure(list<string>): array{fresh: bool, settings: array<string, mixed>}  $readControls
     * @param  (Closure(int, int): void)|null  $onShortened  called with (old target, new target)
     * @return int seconds actually slept
     */
    public function sleep(string $job, int $seconds, Closure $readControls, ?Closure $onShortened = null): int
    {
        $target = max(1, $seconds);
        $slice = self::sliceSeconds();
        $keys = self::controlKeys($job);
        $elapsed = 0;

        while ($elapsed < $target) {
            $step = min($slice, $target - $elapsed);
            ($this->pause)($step);
            $elapsed += $step;

            if ($elapsed >= $target) {
                break;
            }

            try {
                $next = self::target($job, $target, $readControls($keys));
            } catch (Throwable) {
                // Keep the sleep already chosen; the next slice retries.
                continue;
            }

            if ($next < $target && $onShortened !== null) {
                $onShortened($target, $next);
            }
            $target = $next;
        }

        return $elapsed;
    }
}
