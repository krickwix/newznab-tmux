<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Orchestrator\AdaptiveWorkerControlPlanner;
use App\Services\Orchestrator\ControlDecision;
use App\Services\Orchestrator\ControlProfile;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\PipelineSnapshot;
use App\Services\Orchestrator\PipelineSnapshotRepository;
use App\Services\Orchestrator\PrometheusSafetySignalProvider;
use App\Services\Orchestrator\WorkerControlProfile;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The global high/low flag (PipelinePressureClassifier, which denies
 * backfill) and the adaptive header timer (AdaptiveWorkerControlPlanner)
 * must read ONE binaries level -- in-flight boneless binaries excluded --
 * and ONE growth signal. On v319 the classifier read the raw figure with
 * the fast EWMA (~0.67 + noise: pressure=high on 79% of cycles) while the
 * planner was meant to read the residual.
 */
final class PipelinePressureSingleSourceTest extends TestCase
{
    private const int RAW_SCHEDULABLE_BINARIES = 1_005_000;

    private const int IN_FLIGHT_COLLECTIONS = 561_015;

    protected function setUp(): void
    {
        parent::setUp();
        // Live nntmux-worker-orchestrator values, 2026-12-13.
        config([
            'nntmux.orchestrator.high_watermarks' => [
                'parts' => 300_000_000,
                'binaries' => 1_500_000,
                'collections' => 600_000,
                'collections_total' => 600_000,
                'recovery_sources' => 60_000,
                'releases' => 20_000,
                'nzbs' => 12_000,
            ],
            'nntmux.orchestrator.low_watermarks' => ['collections_total' => 400_000, 'recovery_sources' => 50_000],
            'nntmux.orchestrator.age_slo_seconds' => ['binaries' => 388_800, 'collections' => 388_800, 'releases' => 86_400, 'nzbs' => 86_400],
            'nntmux.orchestrator.pressure_projection_horizon_minutes' => 120,
            'nntmux.orchestrator.adaptive_projection_horizon_minutes' => 60,
            'nntmux.orchestrator.adaptive_binaries_sleep_seconds' => ['guard' => 160, 'throttle' => 40, 'steady' => 30],
            'nntmux.orchestrator.snapshot_max_age_seconds' => 180,
            'nntmux.orchestrator.projection_window_minutes' => 15,
            'nntmux.orchestrator.in_flight_binaries_excluded' => true,
            'nntmux.orchestrator.backfill_window.collections_low' => 0,
        ]);
    }

    public function test_classifier_and_planner_both_read_the_in_flight_excluded_level_and_the_windowed_growth(): void
    {
        config(['nntmux.orchestrator.projection_mode' => 'delta']);
        $binaries = $this->binariesLevel();
        self::assertSame(443_985, $binaries);

        // v319 shape: residual flat over the window, while the fast and slow
        // EWMAs still carry a binaries-run burst (43k/min, 12k/min).
        [$signals, $snapshot] = $this->signalsAndSnapshot($binaries, anchorBinaries: $binaries, fastEwma: 43_000.0, slowEwma: 12_000.0);

        self::assertFalse($signals['high'], 'The global flag must not trip on a flat residual at 0.30 of the watermark.');
        self::assertSame($binaries, $snapshot->schedulableBinariesBacklog());
        self::assertSame(0.0, $snapshot->backlogPressureGrowthPerMinute['binaries']);
        $decision = $this->plan($snapshot);
        self::assertSame(30, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_steady', $decision->reasons);
    }

    public function test_a_real_residual_trend_trips_both_the_flag_and_the_guard_together(): void
    {
        config(['nntmux.orchestrator.projection_mode' => 'delta']);
        $binaries = $this->binariesLevel();

        // +15k/min of real binaries work over the window: (444k + 15k x 60)
        // / 1.5M = 0.90 for the planner (guard); the flag projects the
        // watermark breach in 70 min, inside its 120 min horizon.
        [$signals, $snapshot] = $this->signalsAndSnapshot($binaries, anchorBinaries: $binaries - 15_000 * 16, fastEwma: 0.0, slowEwma: 0.0);

        self::assertTrue($signals['high']);
        self::assertEqualsWithDelta(15_000.0, $snapshot->backlogPressureGrowthPerMinute['binaries'], 50.0);
        $decision = $this->plan($snapshot);
        self::assertSame(160, $decision->profile->binariesSleepSeconds);
        self::assertContains('adaptive_binaries_input_guard', $decision->reasons);
    }

    public function test_ewma_mode_is_the_v319_rollback_for_the_flag(): void
    {
        // Rollback reference: raw level, fast EWMA x 120 min -> high, as live.
        config(['nntmux.orchestrator.projection_mode' => 'ewma', 'nntmux.orchestrator.in_flight_binaries_excluded' => false]);

        [$signals, $snapshot] = $this->signalsAndSnapshot($this->binariesLevel(), anchorBinaries: self::RAW_SCHEDULABLE_BINARIES, fastEwma: 43_000.0, slowEwma: 12_000.0);

        self::assertSame(self::RAW_SCHEDULABLE_BINARIES, $snapshot->schedulableBinariesBacklog());
        self::assertTrue($signals['high']);
        self::assertSame([], $snapshot->backlogPressureGrowthPerMinute);
    }

    public function test_capture_wires_one_backlogs_array_into_the_flag_and_the_snapshot(): void
    {
        // capture() cannot run end to end on sqlite, so pin the wiring: the
        // binaries level is built once (in-flight excluded) into $backlogs,
        // the classifier reads $backlogs through pressureSignals(), and the
        // snapshot the planner reads carries $backlogs['binaries'] and the
        // same call's growth.
        $source = (string) file_get_contents((string) (new ReflectionClass(PipelineSnapshotRepository::class))->getFileName());
        $capture = substr($source, (int) strpos($source, 'private function captureSnapshot('));
        $capture = substr($capture, 0, (int) strpos($capture, "\n    }\n"));

        self::assertMatchesRegularExpression('/\$schedulableBinaries = self::withoutInFlightBinaries\(/', $capture);
        self::assertStringContainsString("'binaries' => \$schedulableBinaries,", $capture);
        self::assertStringContainsString('$pressure = $this->pressureSignals($backlogs, $ages, $previous, $physicalCapacityHigh);', $capture);
        self::assertStringContainsString("schedulableBinariesBacklog: \$backlogs['binaries'],", $capture);
        self::assertStringContainsString("highPressure: \$pressure['high'],", $capture);
        self::assertStringContainsString("lowPressure: \$pressure['low'],", $capture);
        self::assertStringContainsString("backlogPressureGrowthPerMinute: \$pressure['planner_growth'],", $capture);
        self::assertStringNotContainsString('->isHigh(', $capture, 'The flag must be computed only in pressureSignals().');
        self::assertStringNotContainsString('->isLow(', $capture, 'The flag must be computed only in pressureSignals().');
    }

    private function binariesLevel(): int
    {
        return (new ReflectionMethod(PipelineSnapshotRepository::class, 'withoutInFlightBinaries'))->invoke(
            null,
            self::RAW_SCHEDULABLE_BINARIES,
            self::IN_FLIGHT_COLLECTIONS,
            PipelineSnapshotRepository::binariesExcludeInFlight(),
        );
    }

    /**
     * Run pressureSignals() exactly as capture() does and build the snapshot
     * the planner reads from its outputs, the way capture() does.
     *
     * @return array{0: array<string, mixed>, 1: PipelineSnapshot}
     */
    private function signalsAndSnapshot(int $binaries, int $anchorBinaries, float $fastEwma, float $slowEwma): array
    {
        $now = time();
        $backlogs = ['parts' => 80_000_000, 'binaries' => $binaries, 'collections' => 220_000, 'releases' => 0, 'nzbs' => 0];
        $ages = ['binaries' => 345_597, 'collections' => 345_599, 'releases' => 0, 'nzbs' => 0];
        $previous = [
            'schema_version' => 6,
            'binaries_in_flight_excluded' => PipelineSnapshotRepository::binariesExcludeInFlight(),
            ...$backlogs,
            'observed_at' => $now - 18,
            'ewma_binaries' => $fastEwma / 0.7,
            'projection_ewma_binaries' => $slowEwma / 0.95,
            'growth_samples' => [[$now - 960, [...$backlogs, 'binaries' => $anchorBinaries]]],
        ];
        $repository = new PipelineSnapshotRepository(new PrometheusSafetySignalProvider, app(NzbBacklogCreationService::class));
        $signals = (new ReflectionMethod($repository, 'pressureSignals'))->invoke($repository, $backlogs, $ages, $previous, false);

        $snapshot = new PipelineSnapshot(
            partsBacklog: 100_000_000,
            binariesBacklog: self::RAW_SCHEDULABLE_BINARIES,
            collectionsBacklog: $backlogs['collections'],
            releasesBacklog: 0,
            nzbsBacklog: 0,
            collectionsTotalBacklog: $backlogs['collections'],
            highPressure: $signals['high'],
            lowPressure: $signals['low'],
            backlogRatesPerMinute: $signals['rates'],
            backlogEwmaPerMinute: $signals['ewma'],
            schedulablePartsBacklog: $backlogs['parts'],
            schedulableBinariesBacklog: $backlogs['binaries'],
            schedulableCollectionsBacklog: $backlogs['collections'],
            backlogProjectionEwmaPerMinute: $signals['projection_ewma'],
            backlogPressureGrowthPerMinute: $signals['planner_growth'],
            backlogGrowthSamples: $signals['growth_samples'],
        );

        return [$signals, $snapshot];
    }

    private function plan(PipelineSnapshot $snapshot): ControlDecision
    {
        return (new AdaptiveWorkerControlPlanner)->plan(new ControlDecision(
            profile: WorkerControlProfile::for(ControlProfile::Fill),
            backfillPermitted: false,
            reasons: ['test'],
            nextState: new ControlState(profile: ControlProfile::Fill),
            transitioned: false,
        ), $snapshot);
    }
}
