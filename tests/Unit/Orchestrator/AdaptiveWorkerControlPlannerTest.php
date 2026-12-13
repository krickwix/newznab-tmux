<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\AdaptiveWorkerControlPlanner;
use App\Services\Orchestrator\ControlDecision;
use App\Services\Orchestrator\ControlProfile;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\PipelineSnapshot;
use App\Services\Orchestrator\WorkerControlProfile;
use Tests\TestCase;

final class AdaptiveWorkerControlPlannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'nntmux.orchestrator.pressure_projection_horizon_minutes' => 120,
            'nntmux.orchestrator.adaptive_projection_horizon_minutes' => 120,
            'nntmux.orchestrator.high_watermarks' => [
                'parts' => 300_000_000,
                'binaries' => 1_000_000,
                'collections' => 20_000,
                'collections_total' => 80_000,
                'releases' => 20_000,
                'nzbs' => 12_000,
            ],
            'nntmux.orchestrator.age_slo_seconds' => [
                'binaries' => 172_800,
                'collections' => 172_800,
                'releases' => 86_400,
                'nzbs' => 86_400,
            ],
        ]);
    }

    public function test_it_slows_header_input_while_draining_old_downstream_work_and_idles_empty_nzb_scans(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 192_755_815,
                binariesBacklog: 108_271,
                collectionsBacklog: 10_814,
                releasesBacklog: 12,
                nzbsBacklog: 6_797,
                oldestBinaryAgeSeconds: 2_781_923,
                oldestCollectionAgeSeconds: 2_559_463,
                oldestReleaseAgeSeconds: 2_441_735,
                eligibleNzbs: 0,
                collectionsTotalBacklog: 59_250,
                backlogEwmaPerMinute: [
                    'parts' => 0.0,
                    'binaries' => 0.0,
                    'collections_total' => 0.0,
                    'releases' => 0.0,
                    'nzbs' => 0.0,
                ],
            ),
        );

        self::assertSame(60, $decision->profile->binariesSleepSeconds);
        self::assertSame(10, $decision->profile->releasesSleepSeconds);
        self::assertSame(60, $decision->profile->nzbSleepSeconds);
        self::assertSame(5, $decision->profile->nzbBatchSize);
        self::assertSame(60, $decision->profile->backfillSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
        self::assertContains('adaptive_releases_drain', $decision->reasons);
        self::assertContains('adaptive_nzb_idle', $decision->reasons);
    }

    public function test_it_accelerates_actionable_nzbs_and_keeps_a_safe_backfill_permit_pollable(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, true),
            new PipelineSnapshot(
                partsBacklog: 80_000_000,
                binariesBacklog: 50_000,
                collectionsBacklog: 1_000,
                releasesBacklog: 8,
                nzbsBacklog: 100,
                readyCollections: 8,
                eligibleNzbs: 24,
                collectionsTotalBacklog: 20_000,
            ),
        );

        self::assertSame(20, $decision->profile->binariesSleepSeconds);
        self::assertSame(10, $decision->profile->releasesSleepSeconds);
        self::assertSame(20, $decision->profile->nzbSleepSeconds);
        self::assertSame(20, $decision->profile->nzbBatchSize);
        self::assertSame(10, $decision->profile->backfillSleepSeconds);
        self::assertTrue($decision->profile->backfillEnabled);
        self::assertSame(1, $decision->profile->backfillGroups);
        self::assertSame(1, $decision->profile->backfillThreads);
        self::assertSame(10_000, $decision->profile->backfillQuantity);
        self::assertContains('adaptive_nzb_drain', $decision->reasons);
        self::assertContains('adaptive_backfill_ready', $decision->reasons);
    }

    public function test_it_keeps_backfill_pollable_while_delayed_attribution_can_unlock_a_continuation(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 80_000_000,
                binariesBacklog: 50_000,
                collectionsBacklog: 1_000,
                releasesBacklog: 0,
                nzbsBacklog: 0,
                collectionsTotalBacklog: 20_000,
            ),
            backfillAttributionPending: true,
        );

        self::assertSame(10, $decision->profile->backfillSleepSeconds);
        self::assertSame(20, $decision->profile->binariesSleepSeconds);
        self::assertSame(60, $decision->profile->nzbSleepSeconds);
        self::assertSame(5, $decision->profile->nzbBatchSize);
        self::assertTrue($decision->profile->backfillEnabled);
        self::assertSame(1, $decision->profile->backfillGroups);
        self::assertSame(1, $decision->profile->backfillThreads);
        self::assertSame(10_000, $decision->profile->backfillQuantity);
        self::assertContains('adaptive_backfill_attribution', $decision->reasons);
        self::assertNotContains('adaptive_backfill_idle', $decision->reasons);
    }

    public function test_it_does_not_accelerate_idle_release_or_backfill_polling(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 80_000_000,
                binariesBacklog: 50_000,
                collectionsBacklog: 1_000,
                releasesBacklog: 0,
                nzbsBacklog: 0,
                collectionsTotalBacklog: 10_000,
            ),
        );

        self::assertSame(60, $decision->profile->releasesSleepSeconds);
        self::assertSame(60, $decision->profile->backfillSleepSeconds);
        self::assertContains('adaptive_releases_idle', $decision->reasons);
        self::assertContains('adaptive_backfill_idle', $decision->reasons);
    }

    public function test_projected_collection_growth_throttles_input_before_the_hard_limit(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 190_000_000,
                binariesBacklog: 50_000,
                collectionsBacklog: 8_000,
                releasesBacklog: 0,
                nzbsBacklog: 0,
                collectionsTotalBacklog: 50_000,
                backlogEwmaPerMinute: ['collections_total' => 100.0],
            ),
        );

        self::assertSame(60, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_parts_pressure_alone_throttles_header_ingestion_before_exhaustion(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 270_000_000,
                binariesBacklog: 10_000,
                collectionsBacklog: 1_000,
                releasesBacklog: 0,
                nzbsBacklog: 0,
                collectionsTotalBacklog: 5_000,
            ),
        );

        self::assertSame(160, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_header_ingestion_timer_is_monotonic_across_parts_pressure_boundaries(): void
    {
        $planner = new AdaptiveWorkerControlPlanner;
        $timers = [];
        foreach ([87_000_000, 90_000_000, 177_000_000, 180_000_000, 207_000_000, 210_000_000, 255_000_000] as $parts) {
            $decision = $planner->plan(
                $this->decision(ControlProfile::Fill, false),
                new PipelineSnapshot(
                    partsBacklog: $parts,
                    binariesBacklog: 10_000,
                    collectionsBacklog: 1_000,
                    releasesBacklog: 0,
                    nzbsBacklog: 0,
                    collectionsTotalBacklog: 5_000,
                ),
            );
            $timers[] = $decision->profile->binariesSleepSeconds;
        }

        self::assertSame([20, 40, 40, 40, 40, 60, 160], $timers);
        for ($index = 1; $index < count($timers); $index++) {
            self::assertGreaterThanOrEqual($timers[$index - 1], $timers[$index]);
        }
    }

    public function test_configured_sleeps_shorten_header_tiers_and_idle_nzb_polling(): void
    {
        config([
            'nntmux.orchestrator.adaptive_binaries_sleep_seconds' => ['guard' => 60, 'throttle' => 90, 'steady' => 30],
            'nntmux.orchestrator.adaptive_nzb_idle_sleep_seconds' => 30,
        ]);
        $planner = new AdaptiveWorkerControlPlanner;
        $timers = [];
        $nzbTimers = [];
        foreach ([87_000_000, 90_000_000, 210_000_000, 255_000_000] as $parts) {
            $decision = $planner->plan(
                $this->decision(ControlProfile::Fill, false),
                new PipelineSnapshot(
                    partsBacklog: $parts,
                    binariesBacklog: 10_000,
                    collectionsBacklog: 1_000,
                    releasesBacklog: 0,
                    nzbsBacklog: 0,
                    collectionsTotalBacklog: 5_000,
                ),
            );
            $timers[] = $decision->profile->binariesSleepSeconds;
            $nzbTimers[] = $decision->profile->nzbSleepSeconds;
        }

        // The throttle tier is clamped to the guard tier so a misconfigured
        // value cannot make higher pressure sleep less.
        self::assertSame([20, 30, 60, 60], $timers);
        self::assertSame([30, 30, 30, 30], $nzbTimers);
    }

    public function test_fail_safe_profile_is_never_relaxed_by_adaptive_planning(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::FailSafe, false),
            new PipelineSnapshot(1, 1, 1, 1, 1, eligibleNzbs: 100),
            backfillAttributionPending: true,
        );

        self::assertEquals(WorkerControlProfile::for(ControlProfile::FailSafe), $decision->profile);
        self::assertNotContains('adaptive_nzb_drain', $decision->reasons);
        self::assertNotContains('adaptive_backfill_attribution', $decision->reasons);
    }

    public function test_qualified_supply_starvation_throttles_ingestion_but_keeps_downstream_demand_driven(): void
    {
        config(['nntmux.orchestrator.qualified_supply_binaries_sleep_seconds' => 300]);
        $base = $this->decision(ControlProfile::Fill, false);
        $base = new ControlDecision(
            profile: $base->profile,
            backfillPermitted: false,
            reasons: $base->reasons,
            nextState: new ControlState(profile: ControlProfile::Fill, qualifiedSupplyStarved: true),
            transitioned: false,
        );

        $decision = (new AdaptiveWorkerControlPlanner)->plan($base, new PipelineSnapshot(
            partsBacklog: 290_000_000,
            binariesBacklog: 900_000,
            collectionsBacklog: 18_000,
            releasesBacklog: 0,
            nzbsBacklog: 3_000,
            schedulablePartsBacklog: 100,
            schedulableBinariesBacklog: 20,
            schedulableCollectionsBacklog: 0,
            eligibleNzbs: 0,
        ));

        self::assertSame(300, $decision->profile->binariesSleepSeconds);
        self::assertSame(60, $decision->profile->releasesSleepSeconds);
        self::assertSame(60, $decision->profile->nzbSleepSeconds);
        self::assertContains('qualified_supply_growth_throttle', $decision->reasons);
    }

    public function test_routine_pressure_uses_schedulable_not_global_backlogs(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: 290_000_000,
                binariesBacklog: 900_000,
                collectionsBacklog: 18_000,
                releasesBacklog: 0,
                nzbsBacklog: 3_000,
                schedulablePartsBacklog: 100,
                schedulableBinariesBacklog: 20,
                schedulableCollectionsBacklog: 0,
            ),
        );

        self::assertSame(20, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_fill', $decision->reasons);
    }

    public function test_a_fast_ewma_burst_alone_no_longer_holds_header_ingest_at_the_guard_timer(): void
    {
        // Live 2026-12-13: a binaries run's own insert burst drove the fast
        // EWMA to +58k/min; x 120 min that projected a breach on a backlog at
        // half its watermark. The slow projection EWMA carries the trend.
        config(['nntmux.orchestrator.adaptive_projection_horizon_minutes' => 60]);

        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            $this->growthSnapshot(binaries: 500_000, fast: 58_000.0, slow: 2_000.0),
        );

        // (500k + 2k x 60) / 1M = 0.62: steady (40 s by default), not guard.
        self::assertSame(40, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_steady', $decision->reasons);
        self::assertNotContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_sustained_growth_on_the_slow_ewma_still_reaches_the_guard_tier(): void
    {
        config(['nntmux.orchestrator.adaptive_projection_horizon_minutes' => 60]);

        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            $this->growthSnapshot(binaries: 500_000, fast: 0.0, slow: 8_000.0),
        );

        // (500k + 8k x 60) / 1M = 0.98.
        self::assertSame(160, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_a_backlog_near_its_watermark_reaches_the_guard_tier_with_no_growth_at_all(): void
    {
        config(['nntmux.orchestrator.adaptive_projection_horizon_minutes' => 30]);

        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            $this->growthSnapshot(binaries: 900_000, fast: -40_000.0, slow: -1_000.0),
        );

        self::assertSame(160, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_a_non_finite_projection_fails_toward_the_guard_tier(): void
    {
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            $this->growthSnapshot(binaries: 10_000, fast: 0.0, slow: INF),
        );

        self::assertSame(160, $decision->profile->binariesSleepSeconds);
    }

    public function test_without_a_projection_ewma_the_planner_falls_back_to_the_fast_one(): void
    {
        $snapshot = $this->growthSnapshot(binaries: 500_000, fast: 58_000.0, slow: 0.0);
        $decision = (new AdaptiveWorkerControlPlanner)->plan(
            $this->decision(ControlProfile::Fill, false),
            new PipelineSnapshot(
                partsBacklog: $snapshot->partsBacklog,
                binariesBacklog: $snapshot->binariesBacklog,
                collectionsBacklog: $snapshot->collectionsBacklog,
                releasesBacklog: 0,
                nzbsBacklog: 0,
                backlogEwmaPerMinute: $snapshot->backlogEwmaPerMinute,
            ),
        );

        self::assertSame(160, $decision->profile->binariesSleepSeconds);
    }

    public function test_windowed_growth_outranks_both_ewmas_when_the_snapshot_carries_it(): void
    {
        config(['nntmux.orchestrator.adaptive_projection_horizon_minutes' => 60]);
        $base = $this->growthSnapshot(binaries: 500_000, fast: 58_000.0, slow: 8_000.0);
        $withWindow = static fn (float $growth): PipelineSnapshot => new PipelineSnapshot(
            partsBacklog: $base->partsBacklog,
            binariesBacklog: $base->binariesBacklog,
            collectionsBacklog: $base->collectionsBacklog,
            releasesBacklog: 0,
            nzbsBacklog: 0,
            collectionsTotalBacklog: 1_000,
            backlogEwmaPerMinute: $base->backlogEwmaPerMinute,
            backlogProjectionEwmaPerMinute: $base->backlogProjectionEwmaPerMinute,
            backlogPressureGrowthPerMinute: ['parts' => 0.0, 'binaries' => $growth, 'collections' => 0.0, 'collections_total' => 0.0],
        );

        // The slow EWMA alone: (500k + 8k x 60) / 1M = 0.98, guard.
        // Flat over the window: 0.5, steady.
        $decision = (new AdaptiveWorkerControlPlanner)->plan($this->decision(ControlProfile::Fill, false), $withWindow(0.0));
        self::assertSame(40, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_steady', $decision->reasons);

        // A real trend over the window still reaches the guard.
        $decision = (new AdaptiveWorkerControlPlanner)->plan($this->decision(ControlProfile::Fill, false), $withWindow(7_000.0));
        self::assertSame(160, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    private function growthSnapshot(int $binaries, float $fast, float $slow): PipelineSnapshot
    {
        return new PipelineSnapshot(
            partsBacklog: 1_000_000,
            binariesBacklog: $binaries,
            collectionsBacklog: 1_000,
            releasesBacklog: 0,
            nzbsBacklog: 0,
            collectionsTotalBacklog: 1_000,
            backlogEwmaPerMinute: ['parts' => 0.0, 'binaries' => $fast, 'collections' => 0.0, 'collections_total' => 0.0],
            backlogProjectionEwmaPerMinute: ['parts' => 0.0, 'binaries' => $slow, 'collections' => 0.0, 'collections_total' => 0.0],
        );
    }

    private function decision(ControlProfile $profile, bool $backfillPermitted): ControlDecision
    {
        return new ControlDecision(
            profile: WorkerControlProfile::for($profile),
            backfillPermitted: $backfillPermitted,
            reasons: ['test'],
            nextState: new ControlState(profile: $profile),
            transitioned: false,
        );
    }
}
