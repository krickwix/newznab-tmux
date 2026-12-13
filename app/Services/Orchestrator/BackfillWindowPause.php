<?php

declare(strict_types=1);

namespace App\Services\Orchestrator;

use App\Models\Settings;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether an open backfill window actually pauses forward fetch this cycle.
 *
 * The clock only opens the window. The pause itself costs the paused groups
 * (boneless is the main release source) their forward ingest, so it is worth
 * paying only when backfill can actually be admitted:
 *
 * - a backfill permit is active (granted, not yet completed or failed) on a
 *   group outside the window; a finished permit waiting for its delayed
 *   yield attribution does not count, or
 * - the policy would admit backfill for the window candidate (the selector's
 *   pick outside the window groups) once the terms the pause relieves are
 *   lifted: backlog headroom and high pressure. Every other gate (eligible
 *   supply, qualified supply, locks, database, current groups) still applies.
 *
 * On 2026-12-13 02:00-06:00 neither held all night (pending attribution of a
 * finished hdtv.x264 permit, then backfill_no_eligible_supply) and boneless
 * lost 4 h of ingest for nothing.
 *
 * The orchestrator decides once per cycle and publishes the result as the
 * setting orchestrator_bf_win_until (an expiry timestamp; 0 = no pause). The
 * name must fit settings.name, a varchar(25) primary key: the earlier
 * orchestrator_bf_window_pause_until (34) was truncated on insert, so every
 * publish hit a duplicate key and the binaries lane never saw the pause.
 * The binaries lane pauses only while that expiry is in the future.
 * A missing or expired signal (orchestrator down, failed cycles) means NO
 * pause: forward fetch is the lane's normal job and losing it is the costly
 * failure, while a missed backfill window only delays old content.
 *
 * Once on, the pause is held for min_pause_seconds unless backfill stays
 * inadmissible for release_empty_cycles consecutive cycles, so a gate that blinks
 * does not flap the forward fetch on and off.
 *
 * require_target = false is the rollback: the clock alone pauses, as before.
 */
final class BackfillWindowPause
{
    public const string SETTING = 'orchestrator_bf_win_until';

    private const string STATE_KEY = 'nntmux:orchestrator:backfill-window-pause';

    public function __construct(
        private readonly ?bool $requireTarget = null,
        private readonly ?int $minPauseSeconds = null,
        private readonly ?int $releaseEmptyCycles = null,
        private readonly ?int $signalTtlSeconds = null,
    ) {}

    public function requiresTarget(): bool
    {
        return $this->requireTarget ?? (bool) config('nntmux.orchestrator.backfill_window.require_target', true);
    }

    /**
     * @param  array{active?: bool, since?: int, empty_streak?: int, updated_at?: int}|null  $previous
     * @return array{open: bool, active: bool, reason: string, since: int, empty_streak: int, permit_active: bool, admissible: bool, updated_at: int}
     */
    public function decide(bool $open, bool $permitActive, bool $admissible, ?array $previous, int $now): array
    {
        $decision = [
            'open' => $open,
            'active' => false,
            'reason' => 'window_closed',
            'since' => 0,
            'empty_streak' => 0,
            'permit_active' => $permitActive,
            'admissible' => $admissible,
            'updated_at' => $now,
        ];
        if (! $open) {
            return $decision;
        }
        // A state the orchestrator has not refreshed within the signal TTL is
        // from an earlier run (or an earlier window): start over.
        $previousFresh = is_array($previous)
            && $now - (int) ($previous['updated_at'] ?? 0) <= $this->signalTtl();
        $wasActive = $previousFresh && (bool) ($previous['active'] ?? false);
        $since = $wasActive ? (int) ($previous['since'] ?? $now) : $now;

        if (! $this->requiresTarget()) {
            return [...$decision, 'active' => true, 'reason' => 'clock_only', 'since' => $since];
        }
        if ($permitActive || $admissible) {
            return [
                ...$decision,
                'active' => true,
                'reason' => $permitActive ? 'backfill_permit_active' : 'backfill_admissible',
                'since' => $since,
            ];
        }
        if (! $wasActive) {
            return [...$decision, 'reason' => 'backfill_not_admissible'];
        }
        $streak = (int) ($previous['empty_streak'] ?? 0) + 1;
        if ($now - $since < $this->minPause() && $streak < $this->releaseCycles()) {
            return [...$decision, 'active' => true, 'reason' => 'hold_min_pause', 'since' => $since, 'empty_streak' => $streak];
        }

        return [...$decision, 'reason' => 'backfill_not_admissible_released', 'empty_streak' => $streak];
    }

    /** @return array<string, mixed>|null */
    public function previous(): ?array
    {
        try {
            $value = Cache::store($this->stateStore())->get(self::STATE_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * Persist the cycle's decision and publish the binaries lane's signal.
     *
     * @param  array<string, mixed>  $decision
     */
    public function publish(array $decision, int $now): void
    {
        Cache::store($this->stateStore())->forever(self::STATE_KEY, $decision);
        $until = (bool) ($decision['active'] ?? false) ? $now + $this->signalTtl() : 0;
        Settings::query()->updateOrCreate(['name' => self::SETTING], ['value' => (string) $until]);
    }

    /**
     * Binaries lane side: is forward fetch of the window's groups paused now?
     * Only asked while the clock window is open.
     */
    public function forwardFetchPaused(int $now): bool
    {
        if (! $this->requiresTarget()) {
            return true;
        }
        try {
            $until = (int) Settings::settingValue(self::SETTING);
        } catch (Throwable) {
            return false;
        }

        // An expiry further ahead than one TTL plus a cycle is not one the
        // orchestrator wrote this run; do not trust it.
        return $until > $now && $until <= $now + 2 * $this->signalTtl();
    }

    private function minPause(): int
    {
        return max(0, $this->minPauseSeconds ?? (int) config('nntmux.orchestrator.backfill_window.min_pause_seconds', 600));
    }

    private function releaseCycles(): int
    {
        return max(1, $this->releaseEmptyCycles ?? (int) config('nntmux.orchestrator.backfill_window.release_empty_cycles', 5));
    }

    private function signalTtl(): int
    {
        return max(30, $this->signalTtlSeconds ?? (int) config('nntmux.orchestrator.backfill_window.signal_ttl_seconds', 180));
    }

    private function stateStore(): string
    {
        return (string) config('nntmux.orchestrator.state_store', 'redis');
    }
}
