<?php

declare(strict_types=1);

namespace App\Services\Orchestrator;

final readonly class PipelineSnapshot
{
    public function __construct(
        public int $partsBacklog,
        public int $binariesBacklog,
        public int $collectionsBacklog,
        public int $releasesBacklog,
        public int $nzbsBacklog,
        public bool $telemetryFresh = true,
        public bool $telemetryComplete = true,
        public bool $telemetryConsistent = true,
        public bool $databaseMemorySafe = true,
        public bool $databaseCpuSafe = true,
        public bool $databaseWaitsSafe = true,
        public bool $storageSafe = true,
        public bool $highPressure = false,
        public bool $lowPressure = false,
        public bool $providerAvailable = true,
        public bool $cursorAvailable = true,
        public bool $currentGroupsAvailable = true,
        public bool $eligibleBackfillSupply = false,
        public bool $backfillPermitCompleted = false,
        public bool $backfillPermitEffective = false,
        public bool $backfillPermitClaimed = true,
        public bool $backfillPermitInputMoved = true,
        public bool $backfillPermitContextProgress = false,
        public string $backfillPermitGroup = '',
        public string $backfillPermitQualityFailure = '',
        public int $databaseDeadlocks = 0,
        public int $databaseCurrentWaits = 0,
        public int $storageAvailableBytes = 0,
        public int $observedAt = 0,
        public int $readyCollections = 0,
        public int $releaseTotal = 0,
        public int $eligibleNzbs = 0,
        public int $oldestBinaryAgeSeconds = 0,
        public int $oldestCollectionAgeSeconds = 0,
        public int $oldestReleaseAgeSeconds = 0,
        public int $oldestNzbAgeSeconds = 0,
        /** @var array<string, float> */
        public array $backlogRatesPerMinute = [],
        /** @var array<string, float> */
        public array $backlogEwmaPerMinute = [],
        public string $backfillGroup = '',
        public int $backfillCursor = 0,
        public float $backfillYieldNzbsPer10k = 0.0,
        public int $backfillYieldAttempts = 0,
        public int $backfillLastCursorDelta = 0,
        public int $backfillLastEffectiveAt = 0,
        public bool $backfillHistoryRecent = false,
        public int $backfillTargetIneffectivePermits = 0,
        public bool $backfillTargetLockRetryDue = false,
        public int $backfillRemainingArticles = 0,
        public int $backfillSafeQuantity = 10000,
        public int $bodyRecoveryQueueBacklog = 0,
        public int $collectionsTotalBacklog = 0,
        // Already subtracted from every collection backlog above; reported, never gated on.
        public int $collectionsInFlight = 0,
        public int $bodyRecoverySourceBacklog = 0,
        public int $oldestBodyRecoverySourceAgeSeconds = 0,
        public int $backfillPermitGeneration = 0,
        public bool $backfillPermitHandoffSafe = false,
        public int $databaseRowLockWaits = 0,
        public int $databaseRowLockDelta = 0,
        public float $databaseRowLockInstantRate = 0.0,
        public int $databaseRowLockWindowStartedAt = 0,
        public int $databaseRowLockWindowStartCount = 0,
        public float $databaseRowLockWindowRate = 0.0,
        public bool $databaseRowLockAdmissionBlocked = false,
        public int $databaseRowLockHardBreachAt = 0,
        public int $databaseCurrentWaitStartedAt = 0,
        public bool $databaseAdmissionSafe = true,
        public ?int $schedulablePartsBacklog = null,
        public ?int $schedulableBinariesBacklog = null,
        public ?int $schedulableCollectionsBacklog = null,
        /** Null when no usable observation window exists: unknown, not zero. */
        public ?float $releaseYieldPerMinute = null,
        public int $releaseCreatedTotal = 0,
        // Whether each safety reading was actually measurable. The *Safe flags
        // above are fail-closed, so false there can mean either a real breach or
        // an unanswered query; these say which. Default true so a snapshot built
        // without them keeps reporting its *Safe values at face value.
        public bool $databaseMemoryKnown = true,
        public bool $databaseCpuKnown = true,
        public bool $storageKnown = true,
        // The operator's pinned mode, observed alongside everything else so the
        // policy stays a pure function of its snapshot and needs no store of
        // its own. Null means "no pin" -- run the adaptive ladder.
        public ?ControlProfile $profileOverride = null,
        // 'held' when the safety signals are a last-known-good sample standing
        // in for a failed fetch; the age is how old that sample is.
        public string $safetySampleSource = 'live',
        public int $safetySampleAgeSeconds = 0,
        // Slow per-cycle EWMA of the same backlog rates, used only to project
        // growth for the adaptive header timer. Empty means "not measured":
        // readers fall back to $backlogEwmaPerMinute.
        /** @var array<string, float> */
        public array $backlogProjectionEwmaPerMinute = [],
        // Consecutive snapshots with a deadlock-delta or burst breach; those
        // triggers publish fail_safe only once this reaches the configured
        // count.
        public int $databaseSoftBreachStreak = 0,
        // Trailing (observed_at, release_created_total) samples the release
        // yield is measured over.
        /** @var list<array{0: int, 1: int}> */
        public array $releaseCreatedSamples = [],
        // Growth every pressure signal projects with (level delta over
        // projection_window_minutes). Empty means "not this mode": readers
        // fall back to the projection EWMA, then the fast one.
        /** @var array<string, float> */
        public array $backlogPressureGrowthPerMinute = [],
        // Trailing (observed_at, levels) samples the growth is measured over.
        /** @var list<array{0: int, 1: array<string, int>}> */
        public array $backlogGrowthSamples = [],
        // Backfill window state for BackfillWindowPause: whether the clock
        // window is open, and the target the selector would pick outside the
        // window groups if headroom were no constraint. Null when the
        // snapshot was not captured by the repository: nothing is decided.
        /** @var array{open: bool, candidate: array<string, mixed>|null}|null */
        public ?array $backfillWindow = null,
        // Cumulative Innodb_row_lock_time (ms) and the wait-time load it
        // gives: seconds spent waiting on row locks per wall-clock second,
        // i.e. the average number of sessions blocked. The fail-safe reads
        // these instead of the wait count when the row-lock signal is 'time'.
        public int $databaseRowLockTimeMs = 0,
        public int $databaseRowLockWindowStartTimeMs = 0,
        public float $databaseRowLockInstantWaitLoad = 0.0,
        public float $databaseRowLockWindowWaitLoad = 0.0,
    ) {}

    public function withPermitOutcome(
        bool $completed,
        bool $effective,
        bool $claimed = true,
        bool $inputMoved = true,
        bool $contextProgress = false,
        string $group = '',
        string $qualityFailure = '',
        int $generation = 0,
    ): self {
        return new self(
            partsBacklog: $this->partsBacklog,
            binariesBacklog: $this->binariesBacklog,
            collectionsBacklog: $this->collectionsBacklog,
            releasesBacklog: $this->releasesBacklog,
            nzbsBacklog: $this->nzbsBacklog,
            telemetryFresh: $this->telemetryFresh,
            telemetryComplete: $this->telemetryComplete,
            telemetryConsistent: $this->telemetryConsistent,
            databaseMemorySafe: $this->databaseMemorySafe,
            databaseCpuSafe: $this->databaseCpuSafe,
            databaseWaitsSafe: $this->databaseWaitsSafe,
            storageSafe: $this->storageSafe,
            highPressure: $this->highPressure,
            lowPressure: $this->lowPressure,
            providerAvailable: $this->providerAvailable,
            cursorAvailable: $this->cursorAvailable,
            currentGroupsAvailable: $this->currentGroupsAvailable,
            eligibleBackfillSupply: $this->eligibleBackfillSupply,
            backfillPermitCompleted: $completed,
            backfillPermitEffective: $effective,
            backfillPermitClaimed: $claimed,
            backfillPermitInputMoved: $inputMoved,
            backfillPermitContextProgress: $contextProgress,
            backfillPermitGroup: $group,
            backfillPermitQualityFailure: $qualityFailure,
            databaseDeadlocks: $this->databaseDeadlocks,
            databaseCurrentWaits: $this->databaseCurrentWaits,
            storageAvailableBytes: $this->storageAvailableBytes,
            observedAt: $this->observedAt,
            readyCollections: $this->readyCollections,
            releaseTotal: $this->releaseTotal,
            eligibleNzbs: $this->eligibleNzbs,
            oldestBinaryAgeSeconds: $this->oldestBinaryAgeSeconds,
            oldestCollectionAgeSeconds: $this->oldestCollectionAgeSeconds,
            oldestReleaseAgeSeconds: $this->oldestReleaseAgeSeconds,
            oldestNzbAgeSeconds: $this->oldestNzbAgeSeconds,
            backlogRatesPerMinute: $this->backlogRatesPerMinute,
            backlogEwmaPerMinute: $this->backlogEwmaPerMinute,
            backfillGroup: $this->backfillGroup,
            backfillCursor: $this->backfillCursor,
            backfillYieldNzbsPer10k: $this->backfillYieldNzbsPer10k,
            backfillYieldAttempts: $this->backfillYieldAttempts,
            backfillLastCursorDelta: $this->backfillLastCursorDelta,
            backfillLastEffectiveAt: $this->backfillLastEffectiveAt,
            backfillHistoryRecent: $this->backfillHistoryRecent,
            backfillTargetIneffectivePermits: $this->backfillTargetIneffectivePermits,
            backfillTargetLockRetryDue: $this->backfillTargetLockRetryDue,
            backfillRemainingArticles: $this->backfillRemainingArticles,
            backfillSafeQuantity: $this->backfillSafeQuantity,
            bodyRecoveryQueueBacklog: $this->bodyRecoveryQueueBacklog,
            collectionsTotalBacklog: $this->collectionsTotalBacklog,
            collectionsInFlight: $this->collectionsInFlight,
            bodyRecoverySourceBacklog: $this->bodyRecoverySourceBacklog,
            oldestBodyRecoverySourceAgeSeconds: $this->oldestBodyRecoverySourceAgeSeconds,
            backfillPermitGeneration: max(0, $generation),
            backfillPermitHandoffSafe: $this->backfillPermitHandoffSafe,
            databaseRowLockWaits: $this->databaseRowLockWaits,
            databaseRowLockDelta: $this->databaseRowLockDelta,
            databaseRowLockInstantRate: $this->databaseRowLockInstantRate,
            databaseRowLockWindowStartedAt: $this->databaseRowLockWindowStartedAt,
            databaseRowLockWindowStartCount: $this->databaseRowLockWindowStartCount,
            databaseRowLockWindowRate: $this->databaseRowLockWindowRate,
            databaseRowLockAdmissionBlocked: $this->databaseRowLockAdmissionBlocked,
            databaseRowLockHardBreachAt: $this->databaseRowLockHardBreachAt,
            databaseCurrentWaitStartedAt: $this->databaseCurrentWaitStartedAt,
            databaseAdmissionSafe: $this->databaseAdmissionSafe,
            schedulablePartsBacklog: $this->schedulablePartsBacklog,
            schedulableBinariesBacklog: $this->schedulableBinariesBacklog,
            schedulableCollectionsBacklog: $this->schedulableCollectionsBacklog,
            releaseYieldPerMinute: $this->releaseYieldPerMinute,
            releaseCreatedTotal: $this->releaseCreatedTotal,
            databaseMemoryKnown: $this->databaseMemoryKnown,
            databaseCpuKnown: $this->databaseCpuKnown,
            storageKnown: $this->storageKnown,
            // Must be carried: this rebuild runs on every permit outcome, so
            // dropping it here would silently un-pin the fleet the moment a
            // backfill permit completed.
            profileOverride: $this->profileOverride,
            safetySampleSource: $this->safetySampleSource,
            safetySampleAgeSeconds: $this->safetySampleAgeSeconds,
            backlogProjectionEwmaPerMinute: $this->backlogProjectionEwmaPerMinute,
            databaseSoftBreachStreak: $this->databaseSoftBreachStreak,
            releaseCreatedSamples: $this->releaseCreatedSamples,
            backlogPressureGrowthPerMinute: $this->backlogPressureGrowthPerMinute,
            backlogGrowthSamples: $this->backlogGrowthSamples,
            backfillWindow: $this->backfillWindow,
            databaseRowLockTimeMs: $this->databaseRowLockTimeMs,
            databaseRowLockWindowStartTimeMs: $this->databaseRowLockWindowStartTimeMs,
            databaseRowLockInstantWaitLoad: $this->databaseRowLockInstantWaitLoad,
            databaseRowLockWindowWaitLoad: $this->databaseRowLockWindowWaitLoad,
        );
    }

    /**
     * This snapshot with the window candidate as the backfill target and the
     * headroom and high-pressure terms lifted, i.e. what pausing the window
     * groups would relieve. Every other gate (database, locks, supply,
     * qualified supply, current groups) stays as observed.
     *
     * @param  array<string, mixed>  $candidate
     */
    public function withWindowCandidate(array $candidate, int $targetIneffectivePermits): self
    {
        return new self(...[
            ...get_object_vars($this),
            'highPressure' => false,
            'providerAvailable' => true,
            'cursorAvailable' => true,
            'eligibleBackfillSupply' => $this->eligibleNzbs === 0,
            'backfillGroup' => (string) ($candidate['name'] ?? ''),
            'backfillCursor' => (int) ($candidate['cursor'] ?? 0),
            'backfillRemainingArticles' => (int) ($candidate['remaining_articles'] ?? 0),
            'backfillSafeQuantity' => (int) ($candidate['safe_quantity'] ?? 0),
            'backfillTargetIneffectivePermits' => $targetIneffectivePermits,
            'backfillTargetLockRetryDue' => (bool) ($candidate['lock_retry_due'] ?? false),
        ]);
    }

    public function telemetryIsValid(): bool
    {
        return $this->telemetryFresh
            && $this->telemetryComplete
            && $this->telemetryConsistent
            && ! $this->hasNegativeBacklog()
            && ! ($this->highPressure && $this->lowPressure);
    }

    public function hardSafetyPassed(): bool
    {
        return $this->databaseMemorySafe
            && $this->databaseCpuSafe
            && $this->databaseWaitsSafe
            && $this->storageSafe;
    }

    public function backfillGatesPassed(): bool
    {
        return $this->databaseAdmissionSafe
            && $this->databaseCurrentWaits === 0
            && $this->providerAvailable
            && $this->cursorAvailable
            && $this->currentGroupsAvailable
            && $this->eligibleBackfillSupply
            && $this->backfillSafeQuantity >= 10_000;
    }

    /**
     * Backfill safety gates for the qualified-supply cold-start probe. This is
     * the same as backfillGatesPassed() EXCEPT it omits currentGroupsAvailable,
     * which is a current-forward freshness signal (are there >10k unfetched NEW
     * server articles). Backfill fetches OLDER missing parts of already-indexed
     * collections, so it must not be blocked by the absence of fresh forward
     * content. All real safety gates (DB admission, provider/cursor, eligible
     * backfill supply, safe quantity) are still enforced.
     */
    public function backfillColdStartGatesPassed(): bool
    {
        return $this->databaseAdmissionSafe
            && $this->databaseCurrentWaits === 0
            && $this->providerAvailable
            && $this->cursorAvailable
            && $this->eligibleBackfillSupply
            && $this->backfillSafeQuantity >= 10_000;
    }

    public function physicalCollectionsBacklog(): int
    {
        return $this->collectionsTotalBacklog > 0
            ? $this->collectionsTotalBacklog
            : $this->collectionsBacklog;
    }

    public function schedulablePartsBacklog(): int
    {
        return $this->schedulablePartsBacklog ?? $this->partsBacklog;
    }

    public function schedulableBinariesBacklog(): int
    {
        return $this->schedulableBinariesBacklog ?? $this->binariesBacklog;
    }

    public function schedulableCollectionsBacklog(): int
    {
        return $this->schedulableCollectionsBacklog ?? $this->collectionsBacklog;
    }

    private function hasNegativeBacklog(): bool
    {
        return $this->partsBacklog < 0
            || $this->binariesBacklog < 0
            || $this->collectionsBacklog < 0
            || $this->collectionsTotalBacklog < 0
            || ($this->schedulablePartsBacklog !== null && $this->schedulablePartsBacklog < 0)
            || ($this->schedulableBinariesBacklog !== null && $this->schedulableBinariesBacklog < 0)
            || ($this->schedulableCollectionsBacklog !== null && $this->schedulableCollectionsBacklog < 0)
            || ($this->releaseYieldPerMinute !== null && $this->releaseYieldPerMinute < 0)
            || $this->bodyRecoverySourceBacklog < 0
            || $this->releasesBacklog < 0
            || $this->nzbsBacklog < 0;
    }
}
