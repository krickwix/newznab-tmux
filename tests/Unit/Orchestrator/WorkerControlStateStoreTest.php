<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\ControlProfile;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\FailSafeCause;
use App\Services\Orchestrator\PipelineSnapshot;
use App\Services\Orchestrator\WorkerControlStateStore;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class WorkerControlStateStoreTest extends TestCase
{
    public function test_leader_lease_is_bounded_to_two_minutes_minimum(): void
    {
        $key = 'NNTMUX_ORCHESTRATOR_LEADER_LOCK_SECONDS';
        $previous = getenv($key);
        putenv($key.'=30');
        $_ENV[$key] = '30';
        $_SERVER[$key] = '30';

        try {
            $configuration = require base_path('config/nntmux.php');

            self::assertSame(120, $configuration['orchestrator']['leader_lock_seconds']);
        } finally {
            if ($previous === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key.'='.$previous);
                $_ENV[$key] = $previous;
                $_SERVER[$key] = $previous;
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.lock_store' => 'array',
        ]);
        Cache::store('array')->flush();
    }

    public function test_it_round_trips_all_control_state_fields(): void
    {
        $store = new WorkerControlStateStore;
        $state = new ControlState(
            profile: ControlProfile::FailSafe,
            consecutiveHigh: 3,
            consecutiveLow: 5,
            lastTransitionAt: 1_000,
            cooldownUntil: 2_000,
            consecutiveIneffectiveBackfillPermits: 1,
            backfillLocked: true,
            ineffectiveBackfillPermitsByTarget: ['alt.a' => 2, 'alt.b' => 1],
            failSafeCause: FailSafeCause::Telemetry,
            failSafeRecoverySamples: 1,
            failSafeLastObservedAt: 999,
            recoveryDrainSamples: 2,
            recoveryDrainHoldSamples: 1,
            processedBackfillPermitGenerations: [7, 8],
            qualifiedSupplyStarved: true,
            qualifiedSupplyCandidateSince: 700,
            qualifiedSupplyStarvedSince: 800,
            qualifiedSupplyLastObservedAt: 999,
            qualifiedSupplyRecoverySamples: 1,
        );

        $store->storeState($state);

        self::assertEquals($state, $store->loadState());
    }

    public function test_a_legacy_fail_safe_state_without_recovery_metadata_loads_as_unknown(): void
    {
        Cache::store('array')->forever('nntmux:orchestrator:state', [
            'profile' => ControlProfile::FailSafe->value,
            'cooldown_until' => 2_000,
        ]);

        $state = (new WorkerControlStateStore)->loadState();

        self::assertSame(FailSafeCause::Unknown, $state->failSafeCause);
        self::assertSame(0, $state->failSafeRecoverySamples);
        self::assertSame(0, $state->recoveryDrainHoldSamples);
    }

    public function test_it_round_trips_the_snapshot_projection_used_for_delta_calculation(): void
    {
        $store = new WorkerControlStateStore;
        $store->storeSnapshot(new PipelineSnapshot(
            partsBacklog: 11,
            binariesBacklog: 22,
            collectionsBacklog: 33,
            releasesBacklog: 44,
            nzbsBacklog: 55,
            databaseDeadlocks: 6,
            databaseCurrentWaits: 3,
            databaseRowLockWaits: 81,
            databaseRowLockDelta: 2,
            databaseRowLockInstantRate: 8.0,
            databaseRowLockWindowStartedAt: 100,
            databaseRowLockWindowStartCount: 70,
            databaseRowLockWindowRate: 5.5,
            databaseRowLockAdmissionBlocked: true,
            databaseRowLockHardBreachAt: 90,
            databaseCurrentWaitStartedAt: 75,
            databaseAdmissionSafe: false,
            observedAt: 7,
            releaseTotal: 66,
            schedulablePartsBacklog: 8,
            schedulableBinariesBacklog: 9,
            schedulableCollectionsBacklog: 10,
            releaseYieldPerMinute: 1.5,
            releaseCreatedTotal: 67,
            databaseSoftBreachStreak: 1,
            releaseCreatedSamples: [[1, 60], [7, 67]],
            databaseRowLockTimeMs: 90_500,
            databaseRowLockWindowStartTimeMs: 88_000,
            databaseRowLockInstantWaitLoad: 0.125,
            databaseRowLockWindowWaitLoad: 0.04,
        ));

        self::assertSame([
            'schema_version' => 6,
            'binaries_in_flight_excluded' => true,
            'parts' => 8,
            'binaries' => 9,
            'collections' => 10,
            'collections_total' => 33,
            'recovery_sources' => 0,
            'releases' => 44,
            'nzbs' => 55,
            'physical_parts' => 11,
            'physical_binaries' => 22,
            'physical_collections' => 33,
            'release_total' => 66,
            'release_created_total' => 67,
            'release_yield_per_minute' => 1.5,
            'release_created_samples' => [[1, 60], [7, 67]],
            'growth_samples' => [],
            'database_deadlocks' => 6,
            'database_current_waits' => 3,
            'database_row_lock_waits' => 81,
            'database_row_lock_delta' => 2,
            'database_row_lock_instant_rate' => 8.0,
            'database_row_lock_window_started_at' => 100,
            'database_row_lock_window_start_count' => 70,
            'database_row_lock_window_rate' => 5.5,
            'database_row_lock_admission_blocked' => true,
            'database_row_lock_hard_breach_at' => 90,
            'database_current_wait_started_at' => 75,
            'database_admission_safe' => false,
            'database_soft_breach_streak' => 1,
            'database_row_lock_time_ms' => 90_500,
            'database_row_lock_window_start_time_ms' => 88_000,
            'database_row_lock_instant_wait_load' => 0.125,
            'database_row_lock_window_wait_load' => 0.04,
            'observed_at' => 7,
        ], $store->previousSnapshot());
    }

    public function test_it_persists_the_projection_ewma_beside_the_fast_one(): void
    {
        $store = new WorkerControlStateStore;
        $store->storeSnapshot(new PipelineSnapshot(
            partsBacklog: 1,
            binariesBacklog: 2,
            collectionsBacklog: 3,
            releasesBacklog: 4,
            nzbsBacklog: 5,
            backlogEwmaPerMinute: ['binaries' => 300.0],
            backlogProjectionEwmaPerMinute: ['binaries' => 12.5],
        ));

        $previous = $store->previousSnapshot();
        self::assertSame(300.0, $previous['ewma_binaries'] ?? null);
        self::assertSame(12.5, $previous['projection_ewma_binaries'] ?? null);
    }

    public function test_it_round_trips_and_clears_a_backfill_permit_observation(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            partsBacklog: 11,
            binariesBacklog: 22,
            collectionsBacklog: 33,
            releasesBacklog: 44,
            nzbsBacklog: 55,
            readyCollections: 66,
            releaseTotal: 77,
            backfillGroup: 'alt.test',
            backfillCursor: 12345,
        ), generation: 8, now: 9, outcome: [
            'cursor' => 12345,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 66,
            'releases' => 77,
            'release_high_watermark' => 88,
            'group_active' => 0,
            'raw_collections' => 2,
            'raw_binaries' => 23,
            'partial_collections' => 3,
            'complete_binaries' => 24,
        ]);

        self::assertSame([
            'schema_version' => 2,
            'generation' => 8,
            'issued_at' => 9,
            'parts' => 11,
            'binaries' => 22,
            'baseline_backlogs' => ['parts' => 11, 'binaries' => 22, 'collections' => 33],
            'peak_backlogs' => ['parts' => 11, 'binaries' => 22, 'collections' => 33],
            'ready_collections' => 66,
            'release_total' => 77,
            'release_high_watermark' => 88,
            'backfill_group_active' => 0,
            'raw_collections' => 2,
            'raw_binaries' => 23,
            'partial_collections' => 3,
            'complete_binaries' => 24,
            'baseline_deadlocks' => 0,
            'safety_clean' => true,
            'backfill_group' => 'alt.test',
            'backfill_cursor' => 12345,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
            'backfill_quantity' => 10000,
            'backfill_expected_cursor_delta' => 10000,
        ], $store->permitObservation());

        $store->clearPermitObservation();

        self::assertNull($store->permitObservation());
    }

    public function test_context_repeat_marker_round_trips_and_only_the_matching_group_can_clear_it(): void
    {
        config()->set('nntmux.orchestrator.backfill_yield_ttl_seconds', 600);
        $store = new WorkerControlStateStore;

        $store->markBackfillContextRepeat(' alt.test ', 1_000, 42);

        self::assertSame(['group' => 'alt.test', 'marked_at' => 1_000, 'generation' => 42], $store->backfillContextRepeat(1_001));
        self::assertFalse($store->clearBackfillContextRepeat('alt.other'));
        self::assertSame(['group' => 'alt.test', 'marked_at' => 1_000, 'generation' => 42], $store->backfillContextRepeat(1_002));
        self::assertTrue($store->clearBackfillContextRepeat('alt.test'));
        self::assertNull($store->backfillContextRepeat(1_003));
    }

    public function test_context_repeat_marker_expires_at_the_yield_history_ttl(): void
    {
        config()->set('nntmux.orchestrator.backfill_yield_ttl_seconds', 600);
        $store = new WorkerControlStateStore;
        $store->markBackfillContextRepeat('alt.test', 1_000);

        self::assertSame('alt.test', $store->backfillContextRepeat(1_599)['group'] ?? null);
        self::assertNull($store->backfillContextRepeat(1_600));
        self::assertFalse($store->clearBackfillContextRepeat('alt.test'));
    }

    public function test_permit_completion_observation_is_generation_fenced_and_idempotent(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            partsBacklog: 1,
            binariesBacklog: 2,
            collectionsBacklog: 3,
            releasesBacklog: 0,
            nzbsBacklog: 0,
            backfillGroup: 'alt.test',
            backfillCursor: 20_000,
        ), generation: 7, now: 100, outcome: [
            'cursor' => 20_000,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 0,
            'releases' => 0,
            'release_high_watermark' => 10,
        ]);

        self::assertArrayNotHasKey('completed_observed_at', $store->observePermitCompletion(8, 1_000) ?? []);
        self::assertSame(1_000, $store->observePermitCompletion(7, 1_000)['completed_observed_at'] ?? null);
        self::assertSame(1_000, $store->observePermitCompletion(7, 2_000)['completed_observed_at'] ?? null);
    }

    public function test_incomplete_release_cohort_is_consumed_only_by_the_next_same_group_permit(): void
    {
        $store = new WorkerControlStateStore;
        $store->rememberIncompleteReleaseCohort([
            'backfill_group' => 'alt.test',
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ], 103, '2026-01-01 03:04:05', 1_000);

        $store->beginPermitObservation(new PipelineSnapshot(
            1, 2, 3, 4, 5, backfillGroup: 'alt.other', backfillCursor: 10_000,
        ), 8, 1_001, [
            'cursor' => 10_000,
            'cursor_postdate' => '2025-12-31 03:04:05',
            'ready_collections' => 0,
            'releases' => 3,
            'release_high_watermark' => 103,
        ]);

        self::assertArrayNotHasKey('prior_release_cohort', $store->permitObservation() ?? []);

        $store->clearPermitObservation();
        $store->beginPermitObservation(new PipelineSnapshot(
            1, 2, 3, 4, 5, backfillGroup: 'alt.test', backfillCursor: 10_000,
        ), 9, 1_002, [
            'cursor' => 10_000,
            'cursor_postdate' => '2025-12-30 03:04:05',
            'ready_collections' => 0,
            'releases' => 3,
            'release_high_watermark' => 103,
        ]);

        self::assertSame([
            'id_low_exclusive' => 100,
            'id_high_inclusive' => 103,
            'cursor_start_postdate' => '2026-01-02 03:04:05',
            'cursor_end_postdate' => '2026-01-01 03:04:05',
        ], $store->permitObservation()['prior_release_cohort'] ?? null);

        $store->clearPermitObservation();
        $store->beginPermitObservation(new PipelineSnapshot(
            1, 2, 3, 4, 5, backfillGroup: 'alt.test', backfillCursor: 10_000,
        ), 10, 1_003, [
            'cursor' => 10_000,
            'cursor_postdate' => '2025-12-30 03:04:05',
            'ready_collections' => 0,
            'releases' => 3,
            'release_high_watermark' => 103,
        ]);

        self::assertArrayNotHasKey('prior_release_cohort', $store->permitObservation() ?? []);
    }

    public function test_delayed_attribution_is_generation_idempotent_bounded_and_non_destructive(): void
    {
        config()->set('nntmux.orchestrator.backfill_delayed_attribution_seconds', 9_000);
        $store = new WorkerControlStateStore;
        $observation = [
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ];
        $outcome = ['cursor_postdate' => '2026-01-01 03:04:05'];

        self::assertTrue($store->queueBackfillDelayedAttribution($observation, $outcome, 10_000, 1_000));
        self::assertTrue($store->queueBackfillDelayedAttribution($observation, $outcome, 10_000, 2_000));
        self::assertFalse($store->queueBackfillDelayedAttribution(
            [...$observation, 'backfill_cursor_postdate' => '2026-01-03 03:04:05'],
            $outcome,
            10_000,
            2_001,
        ));
        self::assertSame(['alt.test'], $store->pendingBackfillDelayedAttributionGroups());
        self::assertNull($store->matureBackfillDelayedAttribution(9_999));
        self::assertSame([7], array_column($store->immatureBackfillDelayedAttributions(9_999), 'generation'));
        self::assertSame([], $store->immatureBackfillDelayedAttributions(10_000));
        self::assertSame([
            'schema_version' => 1,
            'generation' => 7,
            'group' => 'alt.test',
            'queued_at' => 1_000,
            'settle_after' => 10_000,
            'quality_grace_started_at' => 1_000,
            'release_high_watermark' => 100,
            'cursor_start_postdate' => '2026-01-02 03:04:05',
            'cursor_end_postdate' => '2026-01-01 03:04:05',
            'cursor_delta' => 10_000,
        ], $store->matureBackfillDelayedAttribution(10_000));
        self::assertSame(['alt.test'], $store->pendingBackfillDelayedAttributionGroups());
        $store->markBackfillContextRepeat('alt.test', 9_999);
        self::assertTrue($store->completeBackfillDelayedAttribution(7));
        self::assertNull($store->backfillContextRepeat(10_000));
        self::assertFalse($store->completeBackfillDelayedAttribution(7));
        self::assertSame([], $store->pendingBackfillDelayedAttributionGroups());
    }

    public function test_productive_drain_observation_is_durable_and_resets_for_late_output_or_continuation(): void
    {
        config([
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_context_max_chain_windows' => 3,
        ]);
        $store = new WorkerControlStateStore;
        self::assertTrue($store->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ], ['cursor_postdate' => '2026-01-01 03:04:05'], 10_000, 1_000));

        self::assertSame(2_000, $store->observeBackfillProductiveDrain(7, 1, 1, 2_000));
        self::assertSame(2_000, $store->observeBackfillProductiveDrain(7, 1, 1, 2_010));
        self::assertSame(2_015, $store->observeBackfillProductiveDrain(7, 1, 2, 2_015));
        self::assertSame(2_020, $store->observeBackfillProductiveDrain(7, 2, 2, 2_020));
        self::assertSame(0, $store->observeBackfillProductiveDrain(7, 2, 1, 2_021));

        $store->clearBackfillProductiveDrain(7);
        self::assertSame(2_030, $store->observeBackfillProductiveDrain(7, 2, 2, 2_030));

        $store->markBackfillContextRepeat('alt.test', 2_031, 7);
        self::assertTrue($store->queueBackfillDelayedAttribution([
            'generation' => 8,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-01 03:04:05',
        ], ['cursor_postdate' => '2025-12-31 03:04:05'], 10_000, 3_000, contextContinuation: true));
        self::assertSame(3_001, $store->observeBackfillProductiveDrain(7, 2, 2, 3_001));
    }

    public function test_delayed_attribution_extends_one_marked_context_chain_exactly_once(): void
    {
        config()->set('nntmux.orchestrator.backfill_delayed_attribution_seconds', 9_000);
        $store = new WorkerControlStateStore;
        $first = [
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-03 03:04:05',
        ];
        $second = [
            'generation' => 8,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 101,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ];
        $third = [
            'generation' => 9,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 102,
            'backfill_cursor_postdate' => '2026-01-01 03:04:05',
        ];

        self::assertTrue($store->queueBackfillDelayedAttribution(
            $first,
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            1_000,
        ));
        $store->markBackfillContextRepeat('alt.test', 1_001, 7);

        self::assertTrue($store->queueBackfillDelayedAttribution(
            $second,
            ['cursor_postdate' => '2026-01-01 03:04:05'],
            10_000,
            2_000,
            contextContinuation: true,
        ));
        self::assertNull($store->backfillContextRepeat(2_001));
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $second,
            ['cursor_postdate' => '2026-01-01 03:04:05'],
            10_000,
            2_001,
            contextContinuation: true,
        ));
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $second,
            ['cursor_postdate' => '2026-01-01 03:04:05'],
            10_000,
            2_001,
        ));
        self::assertFalse($store->queueBackfillDelayedAttribution(
            $second,
            ['cursor_postdate' => '2025-12-31 03:04:05'],
            10_000,
            2_002,
            contextContinuation: true,
        ));
        $store->markBackfillContextRepeat('alt.test', 2_100);
        self::assertFalse($store->queueBackfillDelayedAttribution(
            $third,
            ['cursor_postdate' => '2025-12-31 03:04:05'],
            10_000,
            3_000,
            contextContinuation: true,
        ));
        self::assertSame([
            'schema_version' => 2,
            'generation' => 7,
            'group' => 'alt.test',
            'queued_at' => 1_000,
            'settle_after' => 11_000,
            'quality_grace_started_at' => 2_000,
            'release_high_watermark' => 100,
            'cursor_start_postdate' => '2026-01-03 03:04:05',
            'cursor_end_postdate' => '2026-01-01 03:04:05',
            'cursor_delta' => 20_000,
            'chain_count' => 2,
            'continuations' => [[
                'generation' => 8,
                'start_postdate' => '2026-01-02 03:04:05',
                'end_postdate' => '2026-01-01 03:04:05',
                'cursor_delta' => 10_000,
                'queued_at' => 2_000,
            ]],
        ], $store->matureBackfillDelayedAttribution(11_000));
    }

    public function test_delayed_attribution_allows_two_exact_contiguous_context_continuations_then_stops(): void
    {
        config([
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_context_max_chain_windows' => 3,
        ]);
        $store = new WorkerControlStateStore;
        $window = static fn (int $generation, string $start): array => [
            'generation' => $generation,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => $start,
        ];

        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(7, '2026-01-04 03:04:05'),
            ['cursor_postdate' => '2026-01-03 03:04:05'],
            10_000,
            1_000,
        ));
        $store->markBackfillContextRepeat('alt.test', 1_001, 999);
        self::assertFalse($store->backfillDelayedAttributionCanContinue('alt.test', 1_002));
        $store->markBackfillContextRepeat('alt.test', 1_001, 7);
        self::assertTrue($store->backfillDelayedAttributionCanContinue('alt.test', 1_002));
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(8, '2026-01-03 03:04:05'),
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            2_000,
            contextContinuation: true,
        ));
        $store->markBackfillContextRepeat('alt.test', 2_001, 8);
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(8, '2026-01-03 03:04:05'),
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            2_002,
            contextContinuation: true,
        ));
        self::assertSame(8, $store->backfillContextRepeat(2_003)['generation'] ?? null);
        self::assertTrue($store->backfillDelayedAttributionCanContinue('alt.test', 2_002));
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(9, '2026-01-02 03:04:05'),
            ['cursor_postdate' => '2026-01-01 03:04:05'],
            10_000,
            3_000,
            contextContinuation: true,
        ));

        self::assertSame('root', $store->backfillDelayedAttributionGenerationRole('alt.test', 7));
        self::assertSame('continuation', $store->backfillDelayedAttributionGenerationRole('alt.test', 8));
        self::assertSame('continuation', $store->backfillDelayedAttributionGenerationRole('alt.test', 9));
        $store->markBackfillContextRepeat('alt.test', 3_001, 9);
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(8, '2026-01-03 03:04:05'),
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            3_002,
            contextContinuation: true,
        ));
        self::assertSame(9, $store->backfillContextRepeat(3_003)['generation'] ?? null);
        self::assertFalse($store->backfillDelayedAttributionCanContinue('alt.test', 3_002));
        self::assertFalse($store->queueBackfillDelayedAttribution(
            $window(10, '2026-01-01 03:04:05'),
            ['cursor_postdate' => '2025-12-31 03:04:05'],
            10_000,
            4_000,
            contextContinuation: true,
        ));
        self::assertSame(3, $store->matureBackfillDelayedAttribution(12_000)['chain_count'] ?? null);
        self::assertSame(30_000, $store->matureBackfillDelayedAttribution(12_000)['cursor_delta'] ?? null);
        $store->recordBackfillYield('alt.test', 30_000, 2, 12_000, 7, [8, 9]);
        self::assertTrue($store->completeBackfillDelayedAttribution(7));
        self::assertFalse($store->queueBackfillDelayedAttribution(
            $window(8, '2026-01-03 03:04:05'),
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            12_001,
        ));
    }

    public function test_audited_four_window_cohort_defers_settlement_until_the_exact_fourth_window(): void
    {
        config([
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_context_max_chain_windows' => 4,
        ]);
        $store = new WorkerControlStateStore;
        $window = static fn (int $generation, string $start): array => [
            'generation' => $generation,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => $start,
        ];

        self::assertTrue($store->queueBackfillDelayedAttribution(
            $window(7, '2026-01-05 03:04:05'),
            ['cursor_postdate' => '2026-01-04 03:04:05'],
            10_000,
            1_000,
        ));
        foreach ([
            [8, '2026-01-04 03:04:05', '2026-01-03 03:04:05', 2_000, 7],
            [9, '2026-01-03 03:04:05', '2026-01-02 03:04:05', 3_000, 8],
            [10, '2026-01-02 03:04:05', '2026-01-01 03:04:05', 4_000, 9],
        ] as [$generation, $start, $end, $queuedAt, $predecessor]) {
            $store->markBackfillContextRepeat('alt.test', $queuedAt - 1, $predecessor);
            self::assertTrue($store->backfillDelayedAttributionCanContinue('alt.test', $queuedAt));
            self::assertTrue($store->queueBackfillDelayedAttribution(
                $window($generation, $start),
                ['cursor_postdate' => $end],
                10_000,
                $queuedAt,
                contextContinuation: true,
            ));
        }

        $store->markBackfillContextRepeat('alt.test', 4_001, 10);
        self::assertFalse($store->backfillDelayedAttributionCanContinue('alt.test', 4_002));
        $mature = $store->matureBackfillDelayedAttribution(13_000);
        self::assertSame(4, $mature['chain_count'] ?? null);
        self::assertSame(40_000, $mature['cursor_delta'] ?? null);
    }

    public function test_larger_than_ten_thousand_root_cannot_authorize_a_context_chain(): void
    {
        $store = new WorkerControlStateStore;

        self::assertTrue($store->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 20_000,
            'backfill_expected_cursor_delta' => 20_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-03 03:04:05',
        ], ['cursor_postdate' => '2026-01-01 03:04:05'], 20_000, 1_000));
        $store->markBackfillContextRepeat('alt.test', 1_001, 7);

        self::assertFalse($store->backfillDelayedAttributionCanContinue('alt.test', 1_002));
    }

    public function test_malformed_or_inconsistent_schema_two_chain_fails_closed(): void
    {
        Cache::store('array')->forever('nntmux:orchestrator:backfill-delayed-attribution', [
            '7' => [
                'schema_version' => 2,
                'generation' => 7,
                'group' => 'alt.test',
                'queued_at' => 1_000,
                'settle_after' => 10_000,
                'quality_grace_started_at' => 2_000,
                'release_high_watermark' => 100,
                'cursor_start_postdate' => '2026-01-04 03:04:05',
                'cursor_end_postdate' => '2026-01-02 03:04:05',
                'cursor_delta' => 30_000,
                'chain_count' => 3,
                'continuations' => [[
                    'generation' => 8,
                    'start_postdate' => '2026-01-03 03:04:05',
                    'end_postdate' => '2026-01-02 03:04:05',
                    'cursor_delta' => 10_000,
                    'queued_at' => 2_000,
                ], ['generation' => 9]],
            ],
        ]);
        $store = new WorkerControlStateStore;
        $store->markBackfillContextRepeat('alt.test', 2_001, 8);

        self::assertFalse($store->backfillDelayedAttributionCanContinue('alt.test', 2_002));
        self::assertNull($store->backfillDelayedAttributionGenerationRole('alt.test', 7));
        self::assertNull($store->backfillDelayedAttributionGenerationRole('alt.test', 8));
    }

    public function test_delayed_attribution_context_extension_requires_one_exact_contiguous_probe(): void
    {
        $store = new WorkerControlStateStore;
        $first = [
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-03 03:04:05',
        ];
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $first,
            ['cursor_postdate' => '2026-01-02 03:04:05'],
            10_000,
            1_000,
        ));

        foreach ([
            'missing marker' => [10_000, '2026-01-02 03:04:05', '2026-01-01 03:04:05', false],
            'partial probe' => [6_387, '2026-01-02 03:04:05', '2026-01-01 03:04:05', true],
            'non contiguous' => [10_000, '2026-01-04 03:04:05', '2026-01-01 03:04:05', true],
        ] as $label => [$delta, $start, $end, $mark]) {
            if ($mark) {
                $store->markBackfillContextRepeat('alt.test', 1_100);
            }
            self::assertFalse($store->queueBackfillDelayedAttribution([
                'generation' => 8,
                'backfill_group' => 'alt.test',
                'backfill_quantity' => 10_000,
                'backfill_expected_cursor_delta' => $delta,
                'release_high_watermark' => 101,
                'backfill_cursor_postdate' => $start,
            ], ['cursor_postdate' => $end], $delta, 1_200, contextContinuation: true), $label);
            $store->clearBackfillContextRepeat('alt.test');
        }

        self::assertSame(['alt.test'], $store->pendingBackfillDelayedAttributionGroups());
    }

    public function test_delayed_attribution_rejects_partial_or_malformed_input(): void
    {
        $store = new WorkerControlStateStore;
        $valid = [
            'generation' => 7,
            'backfill_group' => 'alt.test',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ];
        $outcome = ['cursor_postdate' => '2026-01-01 03:04:05'];

        self::assertFalse($store->queueBackfillDelayedAttribution($valid, $outcome, 9_999, 1_000));
        self::assertFalse($store->queueBackfillDelayedAttribution([...$valid, 'generation' => 0], $outcome, 10_000, 1_000));
        self::assertFalse($store->queueBackfillDelayedAttribution([...$valid, 'backfill_group' => ''], $outcome, 10_000, 1_000));
        self::assertFalse($store->queueBackfillDelayedAttribution($valid, ['cursor_postdate' => 'invalid'], 10_000, 1_000));
        self::assertSame([], $store->pendingBackfillDelayedAttributionGroups());
    }

    public function test_near_floor_observation_queues_the_whole_remaining_range(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            partsBacklog: 1,
            binariesBacklog: 2,
            collectionsBacklog: 3,
            releasesBacklog: 0,
            nzbsBacklog: 0,
            backfillGroup: 'alt.terminal',
            backfillCursor: 16_389,
            backfillRemainingArticles: 16_387,
        ), generation: 8, now: 1_000, outcome: [
            'cursor' => 16_389,
            'cursor_postdate' => '2008-10-24 01:12:31',
            'ready_collections' => 0,
            'releases' => 0,
            'release_high_watermark' => 100,
        ], quantity: 10_000);
        $observation = $store->permitObservation();

        // The grant is the expected walk: 10k of the 16_387 left above the
        // source floor. It used to be 6_387, the fringe over a 10k reserve the
        // lane never spent, so the real delta never matched the expectation.
        self::assertSame(10_000, $observation['backfill_expected_cursor_delta'] ?? null);
        self::assertFalse($store->queueBackfillDelayedAttribution(
            $observation ?? [],
            ['cursor_postdate' => '2008-10-18 20:34:25'],
            6_387,
            1_100,
        ));
        self::assertTrue($store->queueBackfillDelayedAttribution(
            $observation ?? [],
            ['cursor_postdate' => '2008-10-18 20:34:25'],
            10_000,
            1_100,
        ));
        self::assertSame(10_000, $store->matureBackfillDelayedAttribution(10_100)['cursor_delta'] ?? null);
    }

    public function test_delayed_yield_is_generation_idempotent(): void
    {
        $store = new WorkerControlStateStore;

        $store->recordBackfillYield('alt.test', 10_000, 3, 1_000, generation: 7);
        $store->markBackfillTargetAttempted('alt.other', 1_500);
        $store->recordBackfillYield('alt.test', 10_000, 3, 2_000, generation: 7);

        self::assertSame(1, $store->backfillYieldHistory()['alt.test']['attempts'] ?? null);
        self::assertSame(3.0, $store->backfillYieldHistory()['alt.test']['ewma_nzbs_per_10k'] ?? null);
        self::assertSame(1_000, $store->backfillYieldHistory()['alt.test']['last_attempt_at'] ?? null);
    }

    public function test_permit_observation_retains_peak_backlogs_after_later_drain(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            partsBacklog: 11,
            binariesBacklog: 22,
            collectionsBacklog: 33,
            releasesBacklog: 44,
            nzbsBacklog: 55,
            backfillGroup: 'alt.test',
        ), generation: 8, now: 9, outcome: [
            'cursor' => 12345,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 66,
            'releases' => 77,
            'release_high_watermark' => 88,
        ]);

        $store->updatePermitObservationPeaks(new PipelineSnapshot(15, 20, 50, 44, 55));
        $observation = $store->updatePermitObservationPeaks(new PipelineSnapshot(12, 30, 40, 44, 55));

        self::assertSame([
            'parts' => 11,
            'binaries' => 22,
            'collections' => 33,
        ], $observation['baseline_backlogs'] ?? null);
        self::assertSame([
            'parts' => 15,
            'binaries' => 30,
            'collections' => 50,
        ], $observation['peak_backlogs'] ?? null);
    }

    public function test_growth_safety_rejects_invalid_telemetry_and_conflicting_pressure(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            -1, 2, 3, 4, 5,
            highPressure: true,
            lowPressure: true,
            backfillGroup: 'alt.test',
        ), 8, 9, [
            'cursor' => 10_000,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 0,
            'releases' => 0,
            'release_high_watermark' => 10,
        ]);

        self::assertFalse($store->permitObservation()['safety_clean'] ?? true);
    }

    public function test_growth_safety_rejects_database_admission_telemetry_during_soft_hysteresis(): void
    {
        $store = new WorkerControlStateStore;
        $store->beginPermitObservation(new PipelineSnapshot(
            1, 2, 3, 4, 5,
            databaseAdmissionSafe: false,
            backfillGroup: 'alt.test',
        ), 8, 9, [
            'cursor' => 10_000,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 0,
            'releases' => 0,
            'release_high_watermark' => 10,
        ]);

        self::assertFalse($store->permitObservation()['safety_clean'] ?? true);
    }

    public function test_exact_completed_permits_learn_conservative_backlog_growth_without_lowering_static_priors(): void
    {
        config()->set('nntmux.orchestrator.backfill_growth_per_10k', [
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $store = new WorkerControlStateStore;
        $observation = [
            'schema_version' => 2,
            'generation' => 1,
            'safety_clean' => true,
            'backfill_quantity' => 20_000,
            'baseline_backlogs' => ['parts' => 100, 'binaries' => 200, 'collections' => 300],
            'peak_backlogs' => ['parts' => 20_100, 'binaries' => 1_400, 'collections' => 2_100],
        ];

        self::assertTrue($store->recordBackfillGrowth('alt.test', $observation, 20_000, 20_000));
        self::assertSame([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ], $store->backfillGrowthFor('alt.other'));

        self::assertTrue($store->recordBackfillGrowth('alt.test', [...$observation, 'generation' => 2], 20_000, 20_000));
        self::assertSame([
            'parts' => 12_500,
            'binaries' => 750,
            'collections' => 1_125,
        ], $store->backfillGrowthFor('alt.test'));
        self::assertSame([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ], $store->backfillGrowthFor('alt.other'));
    }

    public function test_growth_learning_rejects_partial_or_legacy_observations(): void
    {
        $store = new WorkerControlStateStore;
        $observation = [
            'schema_version' => 2,
            'generation' => 1,
            'safety_clean' => true,
            'backfill_quantity' => 20_000,
            'baseline_backlogs' => ['parts' => 100, 'binaries' => 200, 'collections' => 300],
            'peak_backlogs' => ['parts' => 20_100, 'binaries' => 1_400, 'collections' => 2_100],
        ];

        self::assertFalse($store->recordBackfillGrowth('alt.test', $observation, 10_000, 20_000));
        self::assertFalse($store->recordBackfillGrowth('alt.test', ['schema_version' => 1], 20_000, 20_000));
        self::assertFalse($store->recordBackfillGrowth('alt.test', [
            ...$observation,
            'safety_clean' => false,
        ], 20_000, 20_000));
        self::assertFalse($store->recordBackfillGrowth('alt.test', [
            ...$observation,
            'baseline_backlogs' => ['parts' => -1, 'binaries' => 200, 'collections' => 300],
        ], 20_000, 20_000));
    }

    public function test_mature_target_growth_uses_a_doubled_observed_envelope_with_a_prior_floor(): void
    {
        config()->set('nntmux.orchestrator.backfill_growth_per_10k', [
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        config()->set('nntmux.orchestrator.backfill_growth_learning_min_samples', 12);
        config()->set('nntmux.orchestrator.backfill_growth_learning_safety_multiplier', 2.0);
        config()->set('nntmux.orchestrator.backfill_growth_learning_prior_floor_fraction', 0.25);
        $store = new WorkerControlStateStore;
        $observation = [
            'schema_version' => 2,
            'generation' => 1,
            'safety_clean' => true,
            'backfill_quantity' => 20_000,
            'baseline_backlogs' => ['parts' => 100, 'binaries' => 200, 'collections' => 300],
            'peak_backlogs' => [
                'parts' => 100 + 23_386,
                'binaries' => 200 + 218,
                'collections' => 300 + 16,
            ],
        ];

        for ($sample = 0; $sample < 11; $sample++) {
            self::assertTrue($store->recordBackfillGrowth('alt.test', [
                ...$observation,
                'generation' => $sample + 1,
            ], 20_000, 20_000));
        }
        self::assertSame([
            'parts' => 14_617,
            'binaries' => 500,
            'collections' => 1_000,
        ], $store->backfillGrowthFor('alt.test'));

        $twelfth = [...$observation, 'generation' => 12];
        self::assertTrue($store->recordBackfillGrowth('alt.test', $twelfth, 20_000, 20_000));
        for ($replay = 0; $replay < 12; $replay++) {
            self::assertTrue($store->recordBackfillGrowth('alt.test', $twelfth, 20_000, 20_000));
        }

        self::assertSame([
            'parts' => 23_386,
            'binaries' => 218,
            'collections' => 250,
        ], $store->backfillGrowthFor('alt.test'));
        self::assertSame([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ], $store->backfillGrowthFor('alt.other'));
        $history = Cache::store('array')->get('nntmux:orchestrator:backfill-growth');
        self::assertCount(12, $history['targets']['alt.test']['recent_samples'] ?? []);
        self::assertSame(12, $history['targets']['alt.test']['samples'] ?? null);
        self::assertSame(12, $history['global']['samples'] ?? null);

        self::assertTrue($store->recordBackfillGrowth('alt.test', [
            ...$observation,
            'generation' => 13,
            'peak_backlogs' => [
                'parts' => 2_000_100,
                'binaries' => 200,
                'collections' => 300,
            ],
        ], 20_000, 20_000));
        self::assertSame([
            'parts' => 1_250_000,
            'binaries' => 500,
            'collections' => 1_000,
        ], $store->backfillGrowthFor('alt.test'));
        $history = Cache::store('array')->get('nntmux:orchestrator:backfill-growth');
        self::assertCount(1, $history['targets']['alt.test']['recent_samples'] ?? []);
    }

    public function test_future_or_malformed_growth_samples_never_enable_the_learned_override(): void
    {
        config()->set('nntmux.orchestrator.backfill_growth_per_10k', [
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $sample = [
            'schema_version' => 1,
            'observed_at' => time() + 60,
            'requested_quantity' => 20_000,
            'cursor_delta' => 20_000,
            'safety_clean' => true,
            'parts' => 1,
            'binaries' => 1,
            'collections' => 1,
        ];
        Cache::store('array')->forever('nntmux:orchestrator:backfill-growth', [
            'global' => ['samples' => 0, 'growth' => []],
            'targets' => [
                'alt.test' => [
                    'samples' => 12,
                    'growth' => [],
                    'recent_samples' => array_map(
                        static fn (int $generation): array => [...$sample, 'generation' => $generation],
                        range(1, 12),
                    ),
                ],
            ],
        ]);

        self::assertSame([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ], (new WorkerControlStateStore)->backfillGrowthFor('alt.test'));
    }

    public function test_missing_state_uses_the_conservative_initial_profile(): void
    {
        self::assertEquals(ControlState::initial(), (new WorkerControlStateStore)->loadState());
        self::assertNull((new WorkerControlStateStore)->previousSnapshot());
    }

    public function test_it_publishes_the_last_decision_for_metrics(): void
    {
        $decision = ['mode' => 'shadow', 'profile' => 'drain', 'observed_at' => 123];

        (new WorkerControlStateStore)->storeDecision($decision);

        self::assertSame($decision, Cache::store('array')->get(WorkerControlStateStore::DECISION_KEY));
    }

    public function test_it_records_cursor_normalized_target_nzb_yield(): void
    {
        $store = new WorkerControlStateStore;

        $store->recordBackfillYield('alt.test', cursorDelta: 10_000, nzbCreatedDelta: 5, now: 1_000);
        $store->recordBackfillYield('alt.test', cursorDelta: 10_000, nzbCreatedDelta: 0, now: 2_000);

        self::assertSame([
            'alt.test' => [
                'attempts' => 2,
                'ewma_nzbs_per_10k' => 2.5,
                'last_attempt_at' => 2_000,
                'last_effective_at' => 1_000,
                'last_cursor_delta' => 10_000,
            ],
        ], $store->backfillYieldHistory());
    }

    public function test_zero_cursor_movement_never_scores_output(): void
    {
        $store = new WorkerControlStateStore;

        $store->recordBackfillYield('alt.test', cursorDelta: 0, nzbCreatedDelta: 5, now: 1_000);

        self::assertSame(0.0, $store->backfillYieldHistory()['alt.test']['ewma_nzbs_per_10k']);
        self::assertSame(0, $store->backfillYieldHistory()['alt.test']['last_effective_at']);
        self::assertSame(0, $store->backfillYieldHistory()['alt.test']['last_cursor_delta']);
    }

    public function test_marking_a_retry_attempt_consumes_its_cooldown_without_incrementing_outcomes(): void
    {
        $store = new WorkerControlStateStore;
        $store->recordBackfillYield('alt.test', cursorDelta: 10_000, nzbCreatedDelta: 0, now: 1_000);

        $store->markBackfillTargetAttempted('alt.test', 2_000);

        self::assertSame([
            'attempts' => 1,
            'ewma_nzbs_per_10k' => 0.0,
            'last_attempt_at' => 2_000,
            'last_effective_at' => 0,
            'last_cursor_delta' => 10_000,
        ], $store->backfillYieldHistory()['alt.test']);
    }

    public function test_yield_history_is_bounded_to_the_sixteen_most_recent_groups(): void
    {
        $store = new WorkerControlStateStore;

        for ($group = 1; $group <= 17; $group++) {
            $store->recordBackfillYield('alt.test.'.$group, 10_000, 1, $group);
        }

        $history = $store->backfillYieldHistory();
        self::assertCount(16, $history);
        self::assertArrayNotHasKey('alt.test.1', $history);
        self::assertArrayHasKey('alt.test.17', $history);
    }
}
