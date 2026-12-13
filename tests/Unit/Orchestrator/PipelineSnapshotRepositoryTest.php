<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Models\Settings;
use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Orchestrator\BackfillDateEligibilityPolicy;
use App\Services\Orchestrator\BodyRecoverySourceCriteria;
use App\Services\Orchestrator\ControlProfile;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\PipelineSnapshot;
use App\Services\Orchestrator\PipelineSnapshotRepository;
use App\Services\Orchestrator\PrometheusSafetySignalProvider;
use App\Services\Orchestrator\WorkerControlStateStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class PipelineSnapshotRepositoryTest extends TestCase
{
    public function test_legacy_snapshot_establishes_a_blocked_row_lock_baseline_until_a_clean_window_completes(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');

        $baseline = $method->invoke($repository, 24, 0, 100, [
            'schema_version' => 2,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'observed_at' => 880,
        ], 1_000);

        self::assertTrue($baseline['database_waits_safe']);
        self::assertTrue($baseline['database_row_lock_admission_blocked']);
        self::assertFalse($baseline['database_admission_safe']);
        self::assertSame(1_000, $baseline['database_row_lock_window_started_at']);
        self::assertSame(100, $baseline['database_row_lock_window_start_count']);

        $clean = $method->invoke($repository, 24, 0, 106, [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => true,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => false,
            'observed_at' => 1_000,
        ], 1_120);

        self::assertSame(3.0, $clean['database_row_lock_window_rate']);
        self::assertFalse($clean['database_row_lock_admission_blocked']);
        self::assertTrue($clean['database_admission_safe']);
    }

    public function test_stale_schema_v3_snapshot_reestablishes_a_blocked_fresh_baseline(): void
    {
        config()->set('nntmux.orchestrator.snapshot_max_age_seconds', 180);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');

        $telemetry = $method->invoke($repository, 24, 0, 110, [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 900,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => true,
            'observed_at' => 1_000,
        ], 1_181);

        self::assertTrue($telemetry['database_waits_safe']);
        self::assertSame(0, $telemetry['database_row_lock_delta']);
        self::assertSame(1_181, $telemetry['database_row_lock_window_started_at']);
        self::assertSame(110, $telemetry['database_row_lock_window_start_count']);
        self::assertTrue($telemetry['database_row_lock_admission_blocked']);
        self::assertFalse($telemetry['database_admission_safe']);
    }

    public function test_row_lock_hysteresis_blocks_at_four_and_only_reopens_after_a_complete_clean_window(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => true,
            'observed_at' => 1_000,
        ];

        $blocked = $method->invoke($repository, 24, 0, 101, $previous, 1_015);
        self::assertSame(4.0, $blocked['database_row_lock_instant_rate']);
        self::assertTrue($blocked['database_row_lock_admission_blocked']);
        self::assertFalse($blocked['database_admission_safe']);

        $previous = array_merge($previous, $blocked, [
            'database_row_lock_waits' => 101,
            'observed_at' => 1_015,
        ]);
        $stillBlocked = $method->invoke($repository, 24, 0, 107, $previous, 1_120);
        self::assertSame(3.5, $stillBlocked['database_row_lock_window_rate']);
        self::assertTrue($stillBlocked['database_row_lock_admission_blocked']);

        $previous = array_merge($previous, $stillBlocked, [
            'database_row_lock_waits' => 107,
            'observed_at' => 1_120,
        ]);
        $reopened = $method->invoke($repository, 24, 0, 113, $previous, 1_240);
        self::assertSame(3.0, $reopened['database_row_lock_window_rate']);
        self::assertFalse($reopened['database_row_lock_admission_blocked']);
        self::assertTrue($reopened['database_admission_safe']);
    }

    public function test_row_lock_hard_breaches_cover_window_burst_instant_deadlock_current_wait_and_missing_metrics(): void
    {
        // Every trigger on its first sample; the consecutive-sample rule for
        // deadlock and burst has its own tests below.
        config(['nntmux.orchestrator.database_soft_breach_consecutive' => 1]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 1,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 1_090,
            'database_admission_safe' => true,
            'observed_at' => 1_105,
        ];

        $window = $method->invoke($repository, 24, 0, 112, array_merge($previous, [
            'database_current_waits' => 0,
            'database_current_wait_started_at' => 0,
            'observed_at' => 1_100,
        ]), 1_120);
        self::assertFalse($window['database_waits_safe'], 'Six waits/minute over a complete window is hard.');

        $burst = $method->invoke($repository, 24, 0, 112, array_merge($previous, [
            'database_current_waits' => 0,
            'database_current_wait_started_at' => 0,
        ]), 1_150);
        self::assertFalse($burst['database_waits_safe'], 'Twelve waits inside sixty seconds is hard.');

        $instant = $method->invoke($repository, 24, 0, 105, array_merge($previous, [
            'database_current_waits' => 0,
            'database_current_wait_started_at' => 0,
            'observed_at' => 1_100,
        ]), 1_110);
        self::assertFalse($instant['database_waits_safe'], 'Thirty waits/minute instantaneously is hard.');

        self::assertFalse($method->invoke($repository, 25, 0, 100, $previous, 1_120)['database_waits_safe']);
        self::assertFalse($method->invoke($repository, 24, 1, 100, $previous, 1_120)['database_waits_safe']);
        self::assertFalse($method->invoke($repository, null, 0, 100, $previous, 1_120)['database_waits_safe']);
        self::assertFalse($method->invoke($repository, 24, null, 100, $previous, 1_120)['database_waits_safe']);
        self::assertFalse($method->invoke($repository, 24, 0, null, $previous, 1_120)['database_waits_safe']);
    }

    public function test_deadlock_hard_count_sets_how_many_new_deadlocks_breach(): void
    {
        config(['nntmux.orchestrator.database_soft_breach_consecutive' => 1]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => true,
            'observed_at' => 1_100,
        ];

        self::assertFalse($method->invoke($repository, 25, 0, 100, $previous, 1_120)['database_waits_safe']);

        config(['nntmux.orchestrator.database_deadlock_hard_count' => 3]);
        self::assertTrue($method->invoke($repository, 24, 0, 100, $previous, 1_120)['database_waits_safe']);
        self::assertTrue($method->invoke($repository, 25, 0, 100, $previous, 1_120)['database_waits_safe']);
        self::assertTrue($method->invoke($repository, 26, 0, 100, $previous, 1_120)['database_waits_safe']);
        self::assertFalse($method->invoke($repository, 27, 0, 100, $previous, 1_120)['database_waits_safe']);
    }

    public function test_a_single_deadlock_or_burst_sample_blocks_admission_but_does_not_publish_fail_safe(): void
    {
        config([
            'nntmux.orchestrator.database_deadlock_hard_count' => 3,
            'nntmux.orchestrator.database_soft_breach_consecutive' => 2,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = $this->cleanContentionBaseline();

        // Three new deadlocks, no row-lock waits at all.
        $first = $method->invoke($repository, 27, 0, 100, $previous, 1_120);
        self::assertTrue($first['database_waits_safe'], 'One deadlock sample must not flip the fleet to fail_safe.');
        self::assertSame(1, $first['database_soft_breach_streak']);
        self::assertTrue($first['database_row_lock_admission_blocked']);
        self::assertFalse($first['database_admission_safe']);
        self::assertSame(1_120, $first['database_row_lock_hard_breach_at'], 'Admission cooldown starts at once.');

        $second = $method->invoke($repository, 30, 0, 100, array_merge($previous, $first, [
            'database_deadlocks' => 27,
            'observed_at' => 1_120,
        ]), 1_140);
        self::assertFalse($second['database_waits_safe'], 'The second consecutive deadlock sample is a hard breach.');
        self::assertSame(2, $second['database_soft_breach_streak']);

        // A burst (12 waits in 20 s = 36/min, above the instant rate too, so
        // raise the instant threshold, and start the window recently so it
        // is incomplete, to isolate the burst trigger).
        config(['nntmux.orchestrator.database_row_lock_instant_hard_rate' => 1_000.0]);
        $burst = $method->invoke($repository, 24, 0, 112, array_merge($previous, [
            'database_row_lock_window_started_at' => 1_100,
        ]), 1_120);
        self::assertTrue($burst['database_waits_safe']);
        self::assertSame(1, $burst['database_soft_breach_streak']);
        self::assertTrue($burst['database_row_lock_admission_blocked']);
    }

    public function test_a_clean_sample_resets_the_soft_breach_streak(): void
    {
        config([
            'nntmux.orchestrator.database_deadlock_hard_count' => 3,
            'nntmux.orchestrator.database_soft_breach_consecutive' => 2,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = $this->cleanContentionBaseline();

        $first = $method->invoke($repository, 27, 0, 100, $previous, 1_120);
        $clean = $method->invoke($repository, 27, 0, 100, array_merge($previous, $first, [
            'database_deadlocks' => 27,
            'observed_at' => 1_120,
        ]), 1_140);
        self::assertSame(0, $clean['database_soft_breach_streak']);
        self::assertTrue($clean['database_waits_safe']);

        $again = $method->invoke($repository, 30, 0, 100, array_merge($previous, $clean, [
            'database_deadlocks' => 27,
            'observed_at' => 1_140,
        ]), 1_160);
        self::assertTrue($again['database_waits_safe'], 'Alternating samples are not consecutive.');
        self::assertSame(1, $again['database_soft_breach_streak']);
    }

    public function test_current_wait_and_rate_breaches_stay_immediate_under_the_soft_breach_rule(): void
    {
        config(['nntmux.orchestrator.database_soft_breach_consecutive' => 5]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = $this->cleanContentionBaseline();

        // A current wait that started 30 s ago (the default hard bound).
        $wait = $method->invoke($repository, 24, 1, 100, array_merge($previous, [
            'database_current_waits' => 1,
            'database_current_wait_started_at' => 1_090,
        ]), 1_120);
        self::assertFalse($wait['database_waits_safe']);

        // 30 waits/minute instantaneously.
        $instant = $method->invoke($repository, 24, 0, 105, $previous, 1_110);
        self::assertFalse($instant['database_waits_safe']);
        self::assertSame(0, $instant['database_soft_breach_streak']);

        // Unreadable status counters still fail closed at once.
        self::assertFalse($method->invoke($repository, null, 0, 100, $previous, 1_120)['database_waits_safe']);
    }

    /** @return array<string, int|bool> */
    private function cleanContentionBaseline(): array
    {
        return [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => false,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => true,
            'observed_at' => 1_100,
        ];
    }

    public function test_row_lock_rates_above_the_former_config_clamps_take_effect(): void
    {
        config([
            'nntmux.orchestrator.database_row_lock_admission_block_rate' => 300.0,
            'nntmux.orchestrator.database_row_lock_admission_reopen_rate' => 200.0,
            'nntmux.orchestrator.database_row_lock_hard_rate' => 400.0,
            'nntmux.orchestrator.database_row_lock_burst_waits' => 10_000,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 1_000,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => true,
            'database_row_lock_hard_breach_at' => 0,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => false,
            'observed_at' => 1_000,
        ];

        // 150 waits/minute over a complete window: hard under the old 120
        // cap, below the configured reopen rate now.
        $moderate = $method->invoke($repository, 24, 0, 400, $previous, 1_120);
        self::assertSame(150.0, $moderate['database_row_lock_window_rate']);
        self::assertTrue($moderate['database_waits_safe']);
        self::assertFalse($moderate['database_row_lock_admission_blocked']);

        // 450 waits/minute is still a hard breach.
        $heavy = $method->invoke($repository, 24, 0, 1_000, $previous, 1_120);
        self::assertFalse($heavy['database_waits_safe']);
        self::assertTrue($heavy['database_row_lock_admission_blocked']);
    }

    public function test_config_file_accepts_row_lock_rates_up_to_the_widened_clamps(): void
    {
        $keys = [
            'NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_ADMISSION_BLOCK_RATE' => '300',
            'NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_ADMISSION_REOPEN_RATE' => '200',
            'NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_HARD_RATE' => '400',
            'NNTMUX_ORCHESTRATOR_DB_DEADLOCK_HARD_COUNT' => '3',
        ];
        $saved = [];
        foreach ($keys as $key => $value) {
            $saved[$key] = getenv($key);
            $this->setEnvironmentValue($key, $value);
        }

        try {
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame(300.0, $orchestrator['database_row_lock_admission_block_rate']);
            self::assertSame(200.0, $orchestrator['database_row_lock_admission_reopen_rate']);
            self::assertSame(400.0, $orchestrator['database_row_lock_hard_rate']);
            self::assertSame(3, $orchestrator['database_deadlock_hard_count']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_ADMISSION_BLOCK_RATE', '5000');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_HARD_RATE', '5000');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_DB_DEADLOCK_HARD_COUNT', '0');
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame(1000.0, $orchestrator['database_row_lock_admission_block_rate']);
            self::assertSame(2000.0, $orchestrator['database_row_lock_hard_rate']);
            self::assertSame(1, $orchestrator['database_deadlock_hard_count']);
        } finally {
            foreach ($saved as $key => $value) {
                $this->setEnvironmentValue($key, $value === false ? null : $value);
            }
        }
    }

    public function test_config_file_parses_the_new_orchestrator_keys_tolerantly(): void
    {
        $keys = [
            'NNTMUX_ORCHESTRATOR_DB_SOFT_BREACH_CONSECUTIVE',
            'NNTMUX_ORCHESTRATOR_PROJECTION_EWMA_ALPHA',
            'NNTMUX_ORCHESTRATOR_ADAPTIVE_PROJECTION_HORIZON_MINUTES',
            'NNTMUX_ORCHESTRATOR_OLDEST_BINARY_AGE_MODE',
        ];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
        }

        try {
            // A blank ConfigMap key (envsubst) must mean "default", not 0.
            foreach ($keys as $key) {
                $this->setEnvironmentValue($key, '');
            }
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame(2, $orchestrator['database_soft_breach_consecutive']);
            self::assertSame(0.05, $orchestrator['projection_ewma_alpha']);
            self::assertSame(60, $orchestrator['adaptive_projection_horizon_minutes']);
            self::assertSame('walk', $orchestrator['oldest_binary_age_mode']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_DB_SOFT_BREACH_CONSECUTIVE', '0');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_PROJECTION_EWMA_ALPHA', '0.3');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_ADAPTIVE_PROJECTION_HORIZON_MINUTES', '120');
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame(1, $orchestrator['database_soft_breach_consecutive']);
            self::assertSame(0.3, $orchestrator['projection_ewma_alpha']);
            self::assertSame(120, $orchestrator['adaptive_projection_horizon_minutes']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_OLDEST_BINARY_AGE_MODE', 'Legacy');
            self::assertSame('legacy', (require base_path('config/nntmux.php'))['orchestrator']['oldest_binary_age_mode']);
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_OLDEST_BINARY_AGE_MODE', 'nonsense');
            self::assertSame('walk', (require base_path('config/nntmux.php'))['orchestrator']['oldest_binary_age_mode']);
        } finally {
            foreach ($saved as $key => $value) {
                $this->setEnvironmentValue($key, $value === false ? null : $value);
            }
        }
    }

    public function test_hard_breach_cooldown_requires_a_post_cooldown_clean_window_before_admission(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseContentionTelemetry');
        $previous = [
            'schema_version' => 3,
            'database_deadlocks' => 24,
            'database_current_waits' => 0,
            'database_row_lock_waits' => 100,
            'database_row_lock_window_started_at' => 500,
            'database_row_lock_window_start_count' => 100,
            'database_row_lock_admission_blocked' => true,
            'database_row_lock_hard_breach_at' => 100,
            'database_current_wait_started_at' => 0,
            'database_admission_safe' => false,
            'observed_at' => 500,
        ];

        $duringCooldown = $method->invoke($repository, 24, 0, 100, $previous, 620);
        self::assertTrue($duringCooldown['database_row_lock_admission_blocked']);
        self::assertFalse($duringCooldown['database_admission_safe']);

        $previous = array_merge($previous, $duringCooldown, ['observed_at' => 620]);
        $afterCooldown = $method->invoke($repository, 24, 0, 100, $previous, 740);
        self::assertFalse($afterCooldown['database_row_lock_admission_blocked']);
        self::assertTrue($afterCooldown['database_admission_safe']);
    }

    public function test_database_admission_requires_the_control_profile_to_be_stable_for_two_minutes(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'databaseProfileStable');

        self::assertFalse($method->invoke($repository, new ControlState(lastTransitionAt: 1_000), 1_119));
        self::assertTrue($method->invoke($repository, new ControlState(lastTransitionAt: 1_000), 1_120));
        self::assertTrue($method->invoke($repository, ControlState::initial(), 1_000));
    }

    public function test_current_database_waits_block_backfill_even_before_persistent_fail_safe(): void
    {
        $snapshot = new PipelineSnapshot(
            partsBacklog: 1,
            binariesBacklog: 1,
            collectionsBacklog: 1,
            releasesBacklog: 0,
            nzbsBacklog: 0,
            databaseWaitsSafe: true,
            databaseCurrentWaits: 1,
            eligibleBackfillSupply: true,
            backfillSafeQuantity: 10_000,
        );

        self::assertFalse($snapshot->backfillGatesPassed());
        self::assertSame(1, $snapshot->withPermitOutcome(true, false)->databaseCurrentWaits);
    }

    public function test_database_admission_safety_is_preserved_by_permit_outcome_and_required_by_backfill(): void
    {
        $snapshot = new PipelineSnapshot(
            1,
            1,
            1,
            0,
            0,
            eligibleBackfillSupply: true,
            backfillSafeQuantity: 10_000,
            databaseAdmissionSafe: false,
            databaseRowLockWaits: 88,
            databaseRowLockDelta: 2,
            databaseRowLockInstantRate: 4.5,
            databaseRowLockWindowStartedAt: 100,
            databaseRowLockWindowStartCount: 80,
            databaseRowLockWindowRate: 3.5,
            databaseRowLockAdmissionBlocked: true,
            databaseRowLockHardBreachAt: 90,
            databaseCurrentWaitStartedAt: 75,
        );

        self::assertFalse($snapshot->backfillGatesPassed());
        $outcome = $snapshot->withPermitOutcome(true, true);
        self::assertFalse($outcome->databaseAdmissionSafe);
        self::assertSame(88, $outcome->databaseRowLockWaits);
        self::assertSame(2, $outcome->databaseRowLockDelta);
        self::assertSame(4.5, $outcome->databaseRowLockInstantRate);
        self::assertSame(100, $outcome->databaseRowLockWindowStartedAt);
        self::assertSame(80, $outcome->databaseRowLockWindowStartCount);
        self::assertSame(3.5, $outcome->databaseRowLockWindowRate);
        self::assertTrue($outcome->databaseRowLockAdmissionBlocked);
        self::assertSame(90, $outcome->databaseRowLockHardBreachAt);
        self::assertSame(75, $outcome->databaseCurrentWaitStartedAt);
    }

    public function test_body_recovery_source_backlog_uses_the_exact_bounded_reconciliation_contract(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('COUNT(*)', $sql);
                self::assertStringContainsString('c.filecheck = 0', $sql);
                self::assertStringContainsString('c.releases_id IS NULL', $sql);
                self::assertStringContainsString("c.subject LIKE '[PRiVATE]%[newzNZB]%'", $sql);
                self::assertStringContainsString('c.collection_regexes_id IN (?)', $sql);
                self::assertStringNotContainsString('b.currentparts <= ?', $sql);
                self::assertStringNotContainsString('b.totalparts >= ?', $sql);
                self::assertStringContainsString('c.totalfiles > 1', $sql);
                self::assertStringContainsString('NOT EXISTS', $sql);
                self::assertStringContainsString('b2.collections_id = c.id', $sql);
                self::assertStringNotContainsString('c.dateadded < ?', $sql);
                self::assertStringContainsString('c.groups_id IN (?, ?)', $sql);
                self::assertSame([11, 22, -20], $bindings);

                return true;
            })
            ->andReturn((object) ['backlog' => 4321, 'oldest_age' => 7200]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'bodyRecoverySourceSnapshot');

        self::assertSame(['backlog' => 4321, 'oldest_age' => 7200], $method->invoke(
            $repository,
            new BodyRecoverySourceCriteria([11, 22], [-20], 2, 10, '2026-07-12 16:00:00'),
        ));
    }

    public function test_body_recovery_identity_is_stable_while_work_eligibility_keeps_dynamic_bounds(): void
    {
        $criteria = new BodyRecoverySourceCriteria([11], [-20], 2, 10, '2026-07-12 16:00:00');
        $identity = $criteria->identityPredicate();
        $eligibility = $criteria->eligibilityPredicate();

        self::assertStringNotContainsString('dateadded < ?', $identity['sql']);
        self::assertStringNotContainsString('currentparts <= ?', $identity['sql']);
        self::assertSame([11, -20], $identity['bindings']);
        self::assertStringContainsString('dateadded < ?', $eligibility['sql']);
        self::assertStringContainsString('currentparts <= ?', $eligibility['sql']);
        self::assertStringContainsString('totalparts >= ?', $eligibility['sql']);
        self::assertSame([11, -20, '2026-07-12 16:00:00', 2, 10], $eligibility['bindings']);
    }

    public function test_safe_backfill_quantity_is_zero_when_any_stage_lacks_one_quantum_of_headroom(): void
    {
        config()->set('nntmux.orchestrator.backfill_headroom_fraction', 0.10);
        config()->set('nntmux.orchestrator.high_watermarks', [
            'parts' => 300_000_000,
            'binaries' => 1_000_000,
            'collections' => 100_000,
        ]);
        config()->set('nntmux.orchestrator.backfill_growth_per_10k', [
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $state = Mockery::mock(WorkerControlStateStore::class);
        $state->shouldReceive('backfillGrowthFor')->once()->with('')->andReturn([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'safeBackfillQuantity');

        $quantity = $method->invoke($repository, [
            'parts' => 186_000_000,
            'binaries' => 95_000,
            'collections' => 99_500,
            'releases' => 0,
            'nzbs' => 0,
        ]);

        self::assertSame(0, $quantity);
    }

    #[DataProvider('permitHandoffTargetSafetyCases')]
    public function test_permit_handoff_target_safety_requires_the_exact_pinned_candidate_and_capacity(
        ?array $observation,
        array $candidates,
        bool $expected,
    ): void {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'permitHandoffTargetSafe');

        self::assertSame($expected, $method->invoke($repository, $candidates, $observation));
    }

    /** @return array<string, array{array<string, mixed>|null, list<array<string, mixed>>, bool}> */
    public static function permitHandoffTargetSafetyCases(): array
    {
        $observation = [
            'backfill_group' => 'alt.test',
            'backfill_cursor' => 20_000,
            'backfill_quantity' => 10_000,
        ];
        $candidate = [
            'name' => 'alt.test',
            'cursor' => 20_000,
            'cursor_postdate' => '2026-07-13 04:12:34',
            'remaining_articles' => 20_000,
            'safe_quantity' => 10_000,
        ];

        return [
            'exact pinned candidate remains safe' => [$observation, [$candidate], true],
            'candidate capacity fell below pinned quantity' => [$observation, [[...$candidate, 'safe_quantity' => 9_999]], false],
            'candidate cursor moved unexpectedly' => [$observation, [[...$candidate, 'cursor' => 19_999]], false],
            'only a different group is safe' => [$observation, [[...$candidate, 'name' => 'alt.other']], false],
            'no permit observation exists' => [null, [$candidate], false],
        ];
    }

    public function test_release_or_nzb_headroom_can_independently_close_backfill_admission(): void
    {
        config()->set('nntmux.orchestrator.backfill_headroom_fraction', 0.20);
        config()->set('nntmux.orchestrator.high_watermarks', [
            'parts' => 300_000_000,
            'binaries' => 1_000_000,
            'collections' => 20_000,
            'collections_total' => 80_000,
            'releases' => 20_000,
            'nzbs' => 12_000,
        ]);
        config()->set('nntmux.orchestrator.backfill_growth_per_10k', [
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
            'releases' => 100,
            'nzbs' => 100,
        ]);
        $state = Mockery::mock(WorkerControlStateStore::class);
        $state->shouldReceive('backfillGrowthFor')->twice()->with('')->andReturn([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'safeBackfillQuantity');
        $base = [
            'parts' => 100_000_000,
            'binaries' => 100_000,
            'collections' => 5_000,
            'collections_total' => 30_000,
            'releases' => 100,
            'nzbs' => 100,
        ];

        self::assertSame(0, $method->invoke($repository, [...$base, 'releases' => 19_999]));
        self::assertSame(0, $method->invoke($repository, [...$base, 'nzbs' => 11_999]));
    }

    public function test_zero_capacity_candidates_are_removed_before_yield_ranking(): void
    {
        config()->set('nntmux.orchestrator.backfill_headroom_fraction', 0.20);
        config()->set('nntmux.orchestrator.high_watermarks', [
            'parts' => 300_000_000,
            'binaries' => 1_000_000,
            'collections' => 20_000,
            'collections_total' => 80_000,
        ]);
        $state = Mockery::mock(WorkerControlStateStore::class);
        $state->shouldReceive('backfillGrowthFor')->once()->with('alt.unsafe')->andReturn([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 5_000,
        ]);
        $state->shouldReceive('backfillGrowthFor')->once()->with('alt.safe')->andReturn([
            'parts' => 10_000,
            'binaries' => 500,
            'collections' => 1_000,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'safeBackfillCandidates');
        $candidates = [
            ['name' => 'alt.unsafe', 'cursor' => 20_000, 'cursor_postdate' => '2026-01-02 00:00:00', 'remaining_articles' => 20_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2026-01-03 00:00:00', 'remaining_articles' => 30_000],
        ];

        self::assertSame([[
            ...$candidates[1],
            'safe_quantity' => 20_000,
        ]], $method->invoke($repository, $candidates, [
            'parts' => 192_000_000,
            'binaries' => 98_000,
            'collections' => 9_000,
            'collections_total' => 57_500,
            'releases' => 12,
            'nzbs' => 6_794,
        ]));
    }

    public function test_free_run_candidates_bypass_only_soft_capacity_admission(): void
    {
        $original = config('nntmux.orchestrator');
        config([
            'nntmux.orchestrator.backfill_fill_quantity' => 100_000,
            'nntmux.orchestrator.backfill_max_quantity' => 100_000,
            'nntmux.orchestrator.high_watermarks' => [
                'parts' => 300_000_000,
                'binaries' => 1_000_000,
                'collections' => 220_000,
                'collections_total' => 220_000,
                'releases' => 20_000,
                'nzbs' => 12_000,
            ],
        ]);
        /** @var WorkerControlStateStore&Mockery\MockInterface $state */
        $state = Mockery::mock(WorkerControlStateStore::class);
        $state->expects('backfillGrowthFor')->with('alt.active')->andReturn([]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'safeBackfillCandidates');
        $candidate = [
            'name' => 'alt.active',
            'cursor' => 200_000,
            'cursor_postdate' => '2026-01-03 00:00:00',
            'remaining_articles' => 190_000,
        ];
        $overCapacity = [
            'parts' => 100_000_000,
            'binaries' => 100_000,
            'collections' => 350_000,
            'collections_total' => 350_000,
            'releases' => 100,
            'nzbs' => 1_100,
        ];

        self::assertSame([[
            ...$candidate,
            'safe_quantity' => 100_000,
        ]], $method->invoke($repository, [$candidate], $overCapacity, true));
        config()->set('nntmux.orchestrator', $original);
    }

    public function test_free_run_candidates_still_obey_non_collection_capacity_admission(): void
    {
        $original = config('nntmux.orchestrator');
        config([
            'nntmux.orchestrator.backfill_fill_quantity' => 100_000,
            'nntmux.orchestrator.backfill_max_quantity' => 100_000,
            'nntmux.orchestrator.high_watermarks' => ['parts' => 300_000_000],
        ]);
        /** @var WorkerControlStateStore&Mockery\MockInterface $state */
        $state = Mockery::mock(WorkerControlStateStore::class);
        $state->expects('backfillGrowthFor')->with('alt.active')->andReturn([]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'safeBackfillCandidates');

        self::assertSame([], $method->invoke($repository, [[
            'name' => 'alt.active',
            'cursor' => 200_000,
            'cursor_postdate' => '2026-01-03 00:00:00',
            'remaining_articles' => 190_000,
        ]], [
            'parts' => 300_000_001,
            'binaries' => 0,
            'collections' => 0,
            'collections_total' => 0,
            'releases' => 0,
            'nzbs' => 0,
        ], true));
        config()->set('nntmux.orchestrator', $original);
    }

    public function test_repository_wires_the_durable_context_repeat_into_target_selection(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.untried', 'alt.repeat'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.repeat',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2009-01-03 00:00:00',
        ], ['cursor_postdate' => '2009-01-02 00:00:00'], 10_000, 1_999_999_800));
        $state->markBackfillContextRepeat('alt.repeat', 1_999_999_900, 7);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');

        $target = $method->invoke($repository, [
            ['name' => 'alt.untried', 'cursor' => 30_000, 'cursor_postdate' => '2009-01-03 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
            ['name' => 'alt.repeat', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-02 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
        ], [], ControlState::initial(), 2_000_000_000);

        self::assertSame('alt.repeat', $target['name'] ?? null);
        self::assertSame(10_000, $target['safe_quantity'] ?? null);
    }

    public function test_repository_targets_a_near_floor_window_in_every_profile(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => [],
        ]);
        Cache::store('array')->flush();
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: new WorkerControlStateStore,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');
        $candidate = [[
            'name' => 'alt.near-floor',
            'cursor' => 147_219_426,
            'cursor_postdate' => '2008-10-24 01:12:31',
            'remaining_articles' => 10_505,
            'safe_quantity' => 40_000,
        ]];

        // This window used to need the free-run profile; under the pinned fill
        // profile the group was parked above its source floor for good.
        foreach ([ControlProfile::Balanced, ControlProfile::Fill, ControlProfile::FreeRun] as $profile) {
            $target = $method->invoke(
                $repository,
                $candidate,
                [],
                new ControlState(profile: $profile),
                2_000_000_000,
            );

            self::assertSame('alt.near-floor', $target['name'] ?? null, $profile->value);
            self::assertSame(10_000, $target['safe_quantity'] ?? null, $profile->value);
        }
    }

    public function test_repository_rejects_all_supply_when_pending_context_candidate_cursor_drifted(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.repeat', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.repeat',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2009-01-03 00:00:00',
        ], ['cursor_postdate' => '2009-01-02 00:00:00'], 10_000, 1_999_999_800));
        $state->markBackfillContextRepeat('alt.repeat', 1_999_999_900, 7);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');

        $target = $method->invoke($repository, [
            ['name' => 'alt.repeat', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-02 00:00:01', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2009-01-01 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ], [], ControlState::initial(), 2_000_000_000);

        self::assertNull($target);
    }

    public function test_repository_blocks_unrelated_supply_while_delayed_attribution_is_pending(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.pending', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ], ['cursor_postdate' => '2026-01-01 03:04:05'], 10_000, 1_000));
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');

        $target = $method->invoke($repository, [
            ['name' => 'alt.pending', 'cursor' => 40_000, 'cursor_postdate' => '2026-01-03 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2026-01-02 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ], [], ControlState::initial(), 2_000_000_000);

        self::assertNull($target);
    }

    public function test_parallel_attribution_selects_another_group_while_one_is_pending(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.pending', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_parallel_attribution' => true,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ], ['cursor_postdate' => '2026-01-01 03:04:05'], 10_000, 1_000));
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');
        $pending = ['name' => 'alt.pending', 'cursor' => 40_000, 'cursor_postdate' => '2026-01-03 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000];
        $safe = ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2026-01-02 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000];

        $target = $method->invoke($repository, [$pending, $safe], [], ControlState::initial(), 2_000_000_000);

        self::assertSame('alt.safe', $target['name'] ?? null);
        // The pending group itself still waits for its attribution.
        self::assertNull($method->invoke($repository, [$pending], [], ControlState::initial(), 2_000_000_000));
    }

    public function test_repository_allows_only_one_exact_fenced_continuation_when_multiple_groups_are_pending(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.one', 'alt.two', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        foreach ([7 => 'alt.one', 8 => 'alt.two'] as $generation => $group) {
            self::assertTrue($state->queueBackfillDelayedAttribution([
                'generation' => $generation,
                'backfill_group' => $group,
                'backfill_quantity' => 10_000,
                'release_high_watermark' => 100,
                'backfill_cursor_postdate' => '2009-01-03 00:00:00',
            ], ['cursor_postdate' => '2009-01-02 00:00:00'], 10_000, 1_999_999_800));
        }
        $state->markBackfillContextRepeat('alt.one', 1_999_999_900, 7);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');
        $candidates = [
            ['name' => 'alt.one', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-02 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.two', 'cursor' => 50_000, 'cursor_postdate' => '2009-01-02 00:00:00', 'remaining_articles' => 50_000, 'safe_quantity' => 50_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2009-01-01 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ];

        $target = $method->invoke($repository, $candidates, [], ControlState::initial(), 2_000_000_000);

        self::assertSame('alt.one', $target['name'] ?? null);
        self::assertSame(10_000, $target['safe_quantity'] ?? null);

        self::assertTrue($state->clearBackfillContextRepeat('alt.one'));
        self::assertNull($method->invoke($repository, $candidates, [], ControlState::initial(), 2_000_000_001));
    }

    public function test_repository_blocks_all_supply_for_invalid_pending_context_markers(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.pending', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2009-01-03 00:00:00',
        ], ['cursor_postdate' => '2009-01-02 00:00:00'], 10_000, 1_999_999_800));
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');
        $candidates = [
            ['name' => 'alt.pending', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-02 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2009-01-01 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ];
        $markers = [
            ['group' => 'alt.pending', 'marked_at' => 'invalid', 'generation' => 7],
            ['group' => 'alt.pending', 'marked_at' => 1_999_999_900, 'generation' => 99],
            ['group' => 'alt.pending', 'marked_at' => 1_999_999_400, 'generation' => 7],
        ];

        foreach ($markers as $marker) {
            Cache::store('array')->forever('nntmux:orchestrator:backfill-context-repeat', $marker);

            self::assertNull($method->invoke($repository, $candidates, [], ControlState::initial(), 2_000_000_000));
        }
    }

    public function test_repository_blocks_fallback_after_pending_chain_reaches_three_window_cap(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.pending', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
            'nntmux.orchestrator.backfill_context_max_chain_windows' => 3,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2009-01-04 00:00:00',
        ], ['cursor_postdate' => '2009-01-03 00:00:00'], 10_000, 1_999_999_700));
        $state->markBackfillContextRepeat('alt.pending', 1_999_999_750, 7);
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 8,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 101,
            'backfill_cursor_postdate' => '2009-01-03 00:00:00',
        ], ['cursor_postdate' => '2009-01-02 00:00:00'], 10_000, 1_999_999_800, contextContinuation: true));
        $state->markBackfillContextRepeat('alt.pending', 1_999_999_850, 8);
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 9,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 102,
            'backfill_cursor_postdate' => '2009-01-02 00:00:00',
        ], ['cursor_postdate' => '2009-01-01 00:00:00'], 10_000, 1_999_999_900, contextContinuation: true));
        $state->markBackfillContextRepeat('alt.pending', 1_999_999_950, 9);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');

        $target = $method->invoke($repository, [
            ['name' => 'alt.pending', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-01 00:00:00', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2008-12-31 00:00:00', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ], [], ControlState::initial(), 2_000_000_000);

        self::assertNull($target);
        self::assertFalse($state->backfillDelayedAttributionCanContinue('alt.pending', 2_000_000_000));
    }

    public function test_repository_allows_only_the_marked_pending_chain_with_one_remaining_range(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.pending', 'alt.safe'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
            'nntmux.orchestrator.backfill_yield_ttl_seconds' => 600,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 7,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2009-01-03 03:04:05',
        ], ['cursor_postdate' => '2009-01-02 03:04:05'], 10_000, 1_999_999_800));
        $state->markBackfillContextRepeat('alt.pending', 1_999_999_900, 7);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');
        $candidates = [
            ['name' => 'alt.pending', 'cursor' => 40_000, 'cursor_postdate' => '2009-01-02 03:04:05', 'remaining_articles' => 40_000, 'safe_quantity' => 40_000],
            ['name' => 'alt.safe', 'cursor' => 30_000, 'cursor_postdate' => '2009-01-01 03:04:05', 'remaining_articles' => 30_000, 'safe_quantity' => 30_000],
        ];
        $controlState = new ControlState(
            profile: ControlProfile::Balanced,
            ineffectiveBackfillPermitsByTarget: ['alt.pending' => 1],
        );

        $continuation = $method->invoke($repository, $candidates, [], $controlState, 2_000_000_000);

        self::assertSame('alt.pending', $continuation['name'] ?? null);
        self::assertSame(10_000, $continuation['safe_quantity'] ?? null);

        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 8,
            'backfill_group' => 'alt.pending',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 101,
            'backfill_cursor_postdate' => '2009-01-02 03:04:05',
        ], ['cursor_postdate' => '2009-01-01 03:04:05'], 10_000, 2_000_000_001, contextContinuation: true));

        $afterMerge = $method->invoke($repository, $candidates, [], $controlState, 2_000_000_002);

        self::assertNull($afterMerge);

        self::assertTrue($state->completeBackfillDelayedAttribution(7));
        $state->markBackfillContextRepeat('alt.pending', 2_000_000_003);

        $afterSettlementCrash = $method->invoke($repository, $candidates, [], $controlState, 2_000_000_004);

        self::assertSame('alt.safe', $afterSettlementCrash['name'] ?? null);
    }

    public function test_repository_excludes_an_otherwise_eligible_terminal_group_with_pending_attribution(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.backfill_probe_groups' => ['alt.terminal'],
            'nntmux.orchestrator.backfill_delayed_attribution_seconds' => 9_000,
        ]);
        Cache::store('array')->flush();
        $state = new WorkerControlStateStore;
        self::assertTrue($state->queueBackfillDelayedAttribution([
            'generation' => 8,
            'backfill_group' => 'alt.terminal',
            'backfill_quantity' => 10_000,
            'release_high_watermark' => 100,
            'backfill_cursor_postdate' => '2026-01-02 03:04:05',
        ], ['cursor_postdate' => '2026-01-01 03:04:05'], 10_000, 1_000));
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            state: $state,
        );
        $method = new ReflectionMethod($repository, 'selectBackfillTarget');

        $target = $method->invoke($repository, [[
            'name' => 'alt.terminal',
            'cursor' => 16_389,
            'cursor_postdate' => '2008-10-24 01:12:31',
            'remaining_articles' => 16_387,
            'safe_quantity' => 50_000,
        ]], [
            'alt.terminal' => [
                'attempts' => 54,
                'ewma_nzbs_per_10k' => 1.442194,
                'last_attempt_at' => 1_999_999_000,
                'last_effective_at' => 1_999_998_000,
                'last_cursor_delta' => 80_000,
            ],
        ], ControlState::initial(), 2_000_000_000);

        self::assertNull($target);
    }

    public function test_legacy_snapshot_resets_new_collection_split_rates_without_a_fake_drain(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');
        [$rates, $ewma] = $method->invoke($repository, [
            'parts' => 190_000_000,
            'binaries' => 80_000,
            'collections' => 8_000,
            'collections_total' => 48_000,
            'recovery_sources' => 40_000,
            'releases' => 12,
            'nzbs' => 6_791,
        ], [
            'parts' => 189_999_000,
            'binaries' => 80_100,
            'collections' => 49_000,
            'observed_at' => time() - 60,
            'ewma_collections' => 123.0,
        ]);

        self::assertSame(0.0, $rates['collections']);
        self::assertSame(0.0, $rates['collections_total']);
        self::assertSame(0.0, $rates['recovery_sources']);
        self::assertSame(0.0, $ewma['collections']);
        self::assertSame(0.0, $rates['parts']);
    }

    public function test_schema_three_global_rates_cannot_seed_schema_four_schedulable_ewma(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');
        [$rates, $ewma] = $method->invoke($repository, [
            'parts' => 100,
            'binaries' => 20,
            'collections' => 5,
            'releases' => 3,
            'nzbs' => 4,
        ], [
            'schema_version' => 3,
            'parts' => 200_000_000,
            'binaries' => 70_000,
            'collections' => 5_000,
            'releases' => 2,
            'nzbs' => 4,
            'ewma_parts' => -1_000_000.0,
            'ewma_binaries' => -1_000.0,
            'observed_at' => time() - 60,
        ]);

        self::assertSame(0.0, $rates['parts']);
        self::assertSame(0.0, $rates['binaries']);
        self::assertSame(0.0, $rates['collections']);
        self::assertSame(0.0, $ewma['parts']);
        self::assertEquals(1.0, $rates['releases']);
    }

    public function test_binaries_capacity_never_reads_the_innodb_sampled_row_estimate(): void
    {
        // 2026-08-07: information_schema.TABLES.TABLE_ROWS is an InnoDB sample.
        // It read 1,006,566 against an exact 959,687 and pushed a table that was
        // 40k rows under its 1,000,000 watermark 6,566 rows over it, which zeroed
        // the backfill headroom, emptied the candidate list and killed backfill
        // fleet-wide while still reporting backfill_permitted=true.
        //
        // capture() cannot run end to end here -- information_schema does not
        // exist on sqlite -- so this asserts on the SQL it actually issues.
        // Keep body recovery out of the way so the information_schema read is
        // the first statement capture() issues.
        config()->set('nntmux.orchestrator.body_recovery_source_groups', []);
        config()->set('nntmux.orchestrator.body_recovery_source_regex_ids', []);

        $statements = [];
        DB::shouldReceive('selectOne')->andReturnUsing(
            function (string $sql) use (&$statements) {
                $statements[] = $sql;

                throw new RuntimeException('capture aborted after statement capture');
            }
        );
        DB::shouldReceive('select')->andReturn([]);
        DB::shouldReceive('scalar')->andReturn(0);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        try {
            $repository->capture();
        } catch (Throwable) {
            // Expected: the capture is aborted once the statements are recorded.
        }

        $informationSchema = array_values(array_filter(
            $statements,
            static fn (string $sql): bool => str_contains($sql, 'information_schema.TABLES'),
        ));

        self::assertNotSame([], $informationSchema, 'capture() no longer reads information_schema at all.');
        foreach ($informationSchema as $sql) {
            self::assertStringNotContainsString(
                'binaries',
                $sql,
                'The binaries watermark must never be fed from a sampled row estimate again.',
            );
        }
    }

    public function test_physical_collection_fences_remain_hard_after_routine_pressure_becomes_schedulable(): void
    {
        config(['nntmux.orchestrator.high_watermarks' => [
            'parts' => 300_000_000,
            'binaries' => 1_000_000,
            'collections' => 20_000,
            'collections_total' => 80_000,
            'recovery_sources' => 60_000,
        ]]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'physicalCapacityHigh');

        self::assertFalse($method->invoke($repository, 1, 1, 19_999, 79_999, 59_999));
        self::assertTrue($method->invoke($repository, 1, 1, 20_000, 20_000, 0));
        self::assertTrue($method->invoke($repository, 1, 1, 0, 60_000, 60_000));
    }

    public function test_in_flight_collections_leave_every_gated_collection_figure_together(): void
    {
        // 2026-11-27 live reading: 519,402 pending collections, 341,627 of them
        // boneless one-binary collections younger than the 20 minute purge age.
        $method = new ReflectionMethod(PipelineSnapshotRepository::class, 'withoutInFlightCollections');

        self::assertSame(
            ['total' => 177_775, 'ordinary' => 177_775, 'schedulable' => 158_373, 'in_flight' => 341_627],
            $method->invoke(null, 519_402, 519_402, 500_000, 341_627),
        );
        // Disabled: nothing moves.
        self::assertSame(
            ['total' => 519_402, 'ordinary' => 500_000, 'schedulable' => 490_000, 'in_flight' => 0],
            $method->invoke(null, 519_402, 500_000, 490_000, 0),
        );
        // Counts read at different instants: never negative, never more than the total.
        self::assertSame(
            ['total' => 0, 'ordinary' => 0, 'schedulable' => 0, 'in_flight' => 1_000],
            $method->invoke(null, 1_000, 900, 800, 5_000),
        );
        self::assertSame(
            ['total' => 0, 'ordinary' => 0, 'schedulable' => 0, 'in_flight' => 0],
            $method->invoke(null, 0, 0, 0, -3),
        );
    }

    public function test_in_flight_collections_move_the_physical_capacity_fence(): void
    {
        config(['nntmux.orchestrator.high_watermarks' => [
            'parts' => 300_000_000,
            'binaries' => 1_500_000,
            'collections' => 600_000,
            'collections_total' => 600_000,
            'recovery_sources' => 60_000,
        ]]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $fence = new ReflectionMethod($repository, 'physicalCapacityHigh');
        $split = new ReflectionMethod(PipelineSnapshotRepository::class, 'withoutInFlightCollections');

        // The 2026-11-26 peak: 682k raw, held high; ~400k of it in flight.
        self::assertTrue($fence->invoke($repository, 1, 1, 682_497, 682_497, 0));
        $gated = $split->invoke(null, 682_497, 682_497, 660_000, 400_000);
        self::assertFalse($fence->invoke($repository, 1, 1, $gated['ordinary'], $gated['total'], 0));
        // A real backlog still trips it with the pool removed.
        $gated = $split->invoke(null, 1_050_000, 1_050_000, 1_000_000, 400_000);
        self::assertTrue($fence->invoke($repository, 1, 1, $gated['ordinary'], $gated['total'], 0));
    }

    public function test_in_flight_boneless_binaries_leave_the_schedulable_binaries_figure(): void
    {
        // 2026-12-13 01:13 UTC: ~1,005,000 schedulable binaries, 561,015
        // in-flight collections holding 563,700 pending binaries (one each).
        $method = new ReflectionMethod(PipelineSnapshotRepository::class, 'withoutInFlightBinaries');

        self::assertSame(443_985, $method->invoke(null, 1_005_000, 561_015, true));
        // Rollback switch off: untouched.
        self::assertSame(1_005_000, $method->invoke(null, 1_005_000, 561_015, false));
        // Read at different instants: never negative.
        self::assertSame(0, $method->invoke(null, 1_000, 5_000, true));
        self::assertSame(1_000, $method->invoke(null, 1_000, -3, true));
    }

    public function test_a_schema_five_or_other_basis_binaries_reading_cold_starts_the_binaries_rate(): void
    {
        config(['nntmux.orchestrator.snapshot_max_age_seconds' => 180, 'nntmux.orchestrator.in_flight_binaries_excluded' => true]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');
        $now = ['parts' => 100, 'binaries' => 440_000, 'collections' => 200_000, 'releases' => 3, 'nzbs' => 4];
        $previous = [
            'parts' => 100,
            'binaries' => 1_000_000,
            'collections' => 200_000,
            'releases' => 3,
            'nzbs' => 4,
            'ewma_binaries' => 500.0,
            'projection_ewma_binaries' => 500.0,
            'observed_at' => time() - 20,
        ];

        // Without this the first cycle after deploy reads the in-flight pool
        // leaving the figure as a -1.68M/min drain.
        foreach ([
            ['schema_version' => 5],
            ['schema_version' => 6, 'binaries_in_flight_excluded' => false],
        ] as $basis) {
            [$rates, $ewma, $projection] = $method->invoke($repository, $now, [...$previous, ...$basis]);
            self::assertSame(0.0, $rates['binaries']);
            self::assertSame(0.0, $ewma['binaries']);
            self::assertSame(0.0, $projection['binaries']);
            // Other stages keep their continuity.
            self::assertEqualsWithDelta(0.0, $rates['collections'], 0.001);
        }

        [$rates] = $method->invoke($repository, $now, [...$previous, 'schema_version' => 6, 'binaries_in_flight_excluded' => true, 'binaries' => 430_000]);
        self::assertEqualsWithDelta(30_000.0, $rates['binaries'], 2_000.0);
    }

    public function test_rates_carry_a_windowed_growth_ring_that_resets_with_the_rates(): void
    {
        config([
            'nntmux.orchestrator.snapshot_max_age_seconds' => 180,
            'nntmux.orchestrator.projection_window_minutes' => 15,
            'nntmux.orchestrator.in_flight_binaries_excluded' => true,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');
        $now = time();
        $previous = [
            'schema_version' => 6,
            'binaries_in_flight_excluded' => true,
            'binaries' => 440_000,
            'observed_at' => $now - 20,
            'growth_samples' => [[$now - 1_000, ['binaries' => 400_000]], [$now - 300, ['binaries' => 430_000]]],
        ];

        [, , , $window] = $method->invoke($repository, ['binaries' => 450_000], $previous);
        // (450k - 400k) x 60 / 1,000 s, from the newest sample >= 15 min old.
        self::assertEqualsWithDelta(3_000.0, $window['growth']['binaries'], 10.0);
        self::assertSame($now - 1_000, $window['samples'][0][0]);
        self::assertSame(450_000, $window['samples'][array_key_last($window['samples'])][1]['binaries']);

        // A restart gap, a schema 5 reading or another binaries basis starts over.
        foreach ([
            ['observed_at' => $now - 181],
            ['schema_version' => 5],
            ['binaries_in_flight_excluded' => false],
        ] as $override) {
            [, , , $window] = $method->invoke($repository, ['binaries' => 450_000], [...$previous, ...$override]);
            self::assertSame(0.0, $window['growth']['binaries']);
            self::assertCount(1, $window['samples']);
        }
    }

    public function test_projection_mode_defaults_to_delta_and_only_an_exact_ewma_selects_ewma(): void
    {
        foreach ([['delta', 'delta'], ['', 'delta'], ['ewmaa', 'delta'], [' EWMA ', 'ewma']] as [$value, $expected]) {
            config(['nntmux.orchestrator.projection_mode' => $value]);
            self::assertSame($expected, PipelineSnapshotRepository::projectionMode(), var_export($value, true));
        }

        $saved = [];
        foreach (['NNTMUX_ORCHESTRATOR_PROJECTION_MODE', 'NNTMUX_ORCHESTRATOR_PROJECTION_WINDOW_MINUTES'] as $key) {
            $saved[$key] = getenv($key);
        }
        try {
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_PROJECTION_MODE', null);
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_PROJECTION_WINDOW_MINUTES', '');
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame('delta', $orchestrator['projection_mode']);
            self::assertSame(15, $orchestrator['projection_window_minutes']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_PROJECTION_MODE', 'ewma');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_PROJECTION_WINDOW_MINUTES', '9999');
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame('ewma', $orchestrator['projection_mode']);
            self::assertSame(240, $orchestrator['projection_window_minutes']);
        } finally {
            foreach ($saved as $key => $value) {
                $this->setEnvironmentValue($key, $value === false ? null : $value);
            }
        }
    }

    public function test_config_file_parses_the_in_flight_binaries_switch_tolerantly(): void
    {
        $saved = getenv('NNTMUX_ORCHESTRATOR_IN_FLIGHT_BINARIES_EXCLUDED');

        try {
            foreach ([[null, true], ['', true], ['true', true], ['junk', true], ['false', false], [' OFF ', false], ['0', false]] as [$value, $expected]) {
                $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_BINARIES_EXCLUDED', $value);
                self::assertSame($expected, (require base_path('config/nntmux.php'))['orchestrator']['in_flight_binaries_excluded'], var_export($value, true));
            }
        } finally {
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_BINARIES_EXCLUDED', $saved === false ? null : $saved);
        }
    }

    public function test_in_flight_count_issues_no_query_unless_both_groups_and_minutes_are_set(): void
    {
        DB::shouldReceive('select')->never();
        DB::shouldReceive('scalar')->never();
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'inFlightCollections');

        foreach ([[[], 20], [['alt.binaries.boneless'], 0], [[], 0]] as [$groups, $minutes]) {
            config()->set('nntmux.orchestrator.in_flight_collection_groups', $groups);
            config()->set('nntmux.orchestrator.in_flight_collection_minutes', $minutes);
            self::assertSame(0, $method->invoke($repository));
        }
    }

    public function test_in_flight_count_matches_the_gated_population_and_binds_its_inputs(): void
    {
        config()->set('nntmux.orchestrator.in_flight_collection_groups', ['alt.binaries.boneless', 'alt.binaries.other']);
        config()->set('nntmux.orchestrator.in_flight_collection_minutes', 20);
        $groupsQuery = $countQuery = null;
        DB::shouldReceive('select')->once()->andReturnUsing(
            function (string $sql, array $bindings) use (&$groupsQuery): array {
                $groupsQuery = [$sql, $bindings];

                return [(object) ['id' => 111240], (object) ['id' => 7]];
            }
        );
        DB::shouldReceive('scalar')->once()->andReturnUsing(
            function (string $sql, array $bindings) use (&$countQuery): int {
                $countQuery = [$sql, $bindings];

                return 341_627;
            }
        );
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(341_627, (new ReflectionMethod($repository, 'inFlightCollections'))->invoke($repository));
        // Must stay a subset of collections_backlog and the schedulable count:
        // the same pending filechecks, the same active-or-backfill groups.
        self::assertStringContainsString('name IN (?, ?)', $groupsQuery[0]);
        self::assertStringNotContainsString('LOWER(', $groupsQuery[0], 'LOWER(name) cannot use ix_groups_name.');
        self::assertStringContainsString('(active = 1 OR backfill = 1)', $groupsQuery[0]);
        self::assertSame(['alt.binaries.boneless', 'alt.binaries.other'], $groupsQuery[1]);
        self::assertStringNotContainsString('JOIN', $countQuery[0], 'Joined, the count walks the whole stage6 index.');
        self::assertStringContainsString('groups_id IN (?, ?)', $countQuery[0]);
        self::assertStringContainsString('filecheck IN (0, 1, 2, 15, 16)', $countQuery[0]);
        self::assertStringContainsString('dateadded > NOW() - INTERVAL ? MINUTE', $countQuery[0]);
        self::assertSame([111240, 7, 20], $countQuery[1]);
    }

    public function test_in_flight_count_is_zero_without_counting_when_no_listed_group_is_active(): void
    {
        config()->set('nntmux.orchestrator.in_flight_collection_groups', ['alt.binaries.boneless']);
        config()->set('nntmux.orchestrator.in_flight_collection_minutes', 20);
        DB::shouldReceive('select')->once()->andReturn([]);
        DB::shouldReceive('scalar')->never();
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(0, (new ReflectionMethod($repository, 'inFlightCollections'))->invoke($repository));
    }

    public function test_config_file_parses_in_flight_collection_groups_and_clamps_minutes(): void
    {
        $keys = ['NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_GROUPS', 'NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
        }

        try {
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_GROUPS', null);
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES', null);
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame([], $orchestrator['in_flight_collection_groups']);
            self::assertSame(0, $orchestrator['in_flight_collection_minutes']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_GROUPS', ' Alt.Binaries.Boneless , ,alt.binaries.x ');
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES', '20');
            $orchestrator = (require base_path('config/nntmux.php'))['orchestrator'];
            self::assertSame(['alt.binaries.boneless', 'alt.binaries.x'], $orchestrator['in_flight_collection_groups']);
            self::assertSame(20, $orchestrator['in_flight_collection_minutes']);

            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES', '9999');
            self::assertSame(120, (require base_path('config/nntmux.php'))['orchestrator']['in_flight_collection_minutes']);
            $this->setEnvironmentValue('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES', '-5');
            self::assertSame(0, (require base_path('config/nntmux.php'))['orchestrator']['in_flight_collection_minutes']);
        } finally {
            foreach ($saved as $key => $value) {
                $this->setEnvironmentValue($key, $value === false ? null : $value);
            }
        }
    }

    public function test_projection_ewma_is_a_slow_ewma_of_the_same_rate_seeded_from_its_own_key(): void
    {
        config([
            'nntmux.orchestrator.snapshot_max_age_seconds' => 180,
            'nntmux.orchestrator.projection_ewma_alpha' => 0.05,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');

        // +60,000 binaries in 60 s: a single run's burst.
        [$rates, $ewma, $projection] = $method->invoke($repository, ['binaries' => 160_000, 'releases' => 5], [
            'schema_version' => 6,
            'binaries_in_flight_excluded' => true,
            'binaries' => 100_000,
            'releases' => 5,
            'ewma_binaries' => 0.0,
            'projection_ewma_binaries' => 1_000.0,
            'observed_at' => time() - 60,
        ]);

        self::assertEqualsWithDelta(60_000.0, $rates['binaries'], 2_000.0);
        // fast: 0.3 x rate; slow: 0.05 x rate + 0.95 x its own previous value.
        self::assertEqualsWithDelta(0.3 * $rates['binaries'], $ewma['binaries'], 0.001);
        self::assertEqualsWithDelta(0.05 * $rates['binaries'] + 950.0, $projection['binaries'], 0.001);
        // A previous snapshot without the new key seeds it at zero, never
        // from the fast EWMA.
        self::assertSame(0.0, $projection['releases']);
    }

    public function test_stale_previous_snapshots_reset_the_projection_ewma_too(): void
    {
        config(['nntmux.orchestrator.snapshot_max_age_seconds' => 180]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');

        [, , $projection] = $method->invoke($repository, ['parts' => 200], [
            'parts' => 100,
            'projection_ewma_parts' => 99.0,
            'observed_at' => time() - 181,
        ]);

        self::assertSame(0.0, $projection['parts']);
    }

    public function test_stale_or_future_previous_snapshots_cannot_influence_rates_or_ewma(): void
    {
        config(['nntmux.orchestrator.snapshot_max_age_seconds' => 180]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'rates');

        foreach ([time() - 181, time() + 1] as $observedAt) {
            [$rates, $ewma] = $method->invoke($repository, ['parts' => 200], [
                'parts' => 100,
                'ewma_parts' => 99.0,
                'observed_at' => $observedAt,
            ]);

            self::assertSame(0.0, $rates['parts']);
            self::assertSame(0.0, $ewma['parts']);
        }
    }

    public function test_release_yield_uses_only_fresh_monotonic_creation_counters(): void
    {
        config(['nntmux.orchestrator.snapshot_max_age_seconds' => 180]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'releaseYield');

        self::assertSame(3.0, $this->yieldOnly($method->invoke($repository, 103, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 1_000,
        ], 1_060)));

        // Each of the three below is unmeasurable, not idle, and must report
        // null: a zero here is indistinguishable from a pipeline that genuinely
        // produced nothing, which is what let a stale sample reset recovery
        // progress on a healthy pipeline.
        self::assertNull($this->yieldOnly($method->invoke($repository, 99, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 1_000,
        ], 1_060)), 'A counter that moved backwards is a reset, not zero yield.');
        self::assertNull($this->yieldOnly($method->invoke($repository, 103, [
            'schema_version' => 4,
            'release_created_total' => 100,
            'observed_at' => 1_000,
        ], 1_060)), 'An older schema cannot be compared against.');
        self::assertNull($this->yieldOnly($method->invoke($repository, 103, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 800,
        ], 1_060)), 'A window beyond snapshot_max_age_seconds is stale, not zero.');

        // A measured zero is still zero.
        self::assertSame(0.0, $this->yieldOnly($method->invoke($repository, 100, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 1_000,
        ], 1_060)));
    }

    public function test_release_yield_is_measured_over_a_trailing_window_not_one_cycle(): void
    {
        config([
            'nntmux.orchestrator.snapshot_max_age_seconds' => 180,
            'nntmux.orchestrator.release_yield_window_seconds' => 600,
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'releaseYield');

        // Live shape: 10 releases in one batch, then 20 s cycles with none.
        // A one-cycle delta reads 0 here; the 10 min window does not.
        $previous = ['schema_version' => 5, 'release_created_total' => 100, 'observed_at' => 1_000, 'release_created_samples' => []];
        $yields = [];
        $total = 100;
        for ($now = 1_020; $now <= 1_800; $now += 20) {
            if ($now === 1_100) {
                $total += 10;
            }
            [$yield, $ring] = $method->invoke($repository, $total, $previous, $now);
            $yields[$now] = $yield;
            $previous = [
                'schema_version' => 5,
                'release_created_total' => $total,
                'observed_at' => $now,
                'release_created_samples' => $ring,
            ];
            self::assertLessThanOrEqual(256, count($ring));
        }

        self::assertSame(0.0, $yields[1_020]);
        // 10 releases over the 600 s window: 1/min, not 0 one cycle later.
        self::assertSame(1.0, $yields[1_640]);
        self::assertGreaterThan(0.0, $yields[1_120]);
        // Once the batch leaves the window the yield returns to 0.
        self::assertSame(0.0, $yields[1_720]);
        // Anchor plus samples newer than the window, never the whole history.
        self::assertLessThanOrEqual(32, count($previous['release_created_samples']));
    }

    public function test_release_yield_ring_resets_on_stale_reset_or_untrusted_samples(): void
    {
        config(['nntmux.orchestrator.snapshot_max_age_seconds' => 180]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'releaseYield');

        [$yield, $ring] = $method->invoke($repository, 90, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 1_000,
            'release_created_samples' => [[900, 50], [1_000, 100]],
        ], 1_020);
        self::assertNull($yield);
        self::assertSame([[1_020, 90]], $ring);

        // A stored sample newer than the previous observation or with a
        // higher count is not trusted; the window falls back to one cycle.
        [$yield, $ring] = $method->invoke($repository, 106, [
            'schema_version' => 5,
            'release_created_total' => 100,
            'observed_at' => 1_000,
            'release_created_samples' => [[900, 500], [1_000, 100]],
        ], 1_060);
        self::assertSame(6.0, $yield);
        self::assertSame([[1_000, 100], [1_060, 106]], $ring);
    }

    /** @param array{0: ?float, 1: list<array{0: int, 1: int}>} $result */
    private function yieldOnly(array $result): ?float
    {
        return $result[0];
    }

    public function test_backfill_candidates_are_bounded_to_fresh_current_valid_ranges(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', ['alt.backfill-only', 'alt.active']);

        DB::shouldReceive('select')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('g.backfill = 1', $sql);
                self::assertStringContainsString('BINARY g.name IN (?, ?)', $sql);
                self::assertStringContainsString('g.active = 1', $sql);
                self::assertStringContainsString('g.active = 0', $sql);
                self::assertStringContainsString('s.updated >= NOW() - INTERVAL 10 MINUTE', $sql);
                self::assertStringContainsString('CAST(s.last_record AS SIGNED) - CAST(g.last_record AS SIGNED) <= 10000', $sql);
                self::assertStringContainsString('CAST(g.last_record AS SIGNED) BETWEEN CAST(s.first_record AS SIGNED) AND CAST(s.last_record AS SIGNED)', $sql);
                self::assertStringContainsString('CAST(g.first_record AS SIGNED) <= CAST(g.last_record AS SIGNED) + 1', $sql);
                // The lane's own floor, not a 10k provider reserve: granting a
                // permit the lane would skip leaves it unclaimed forever.
                self::assertStringContainsString('CAST(g.first_record AS SIGNED) - CAST(s.first_record AS SIGNED) >= 100', $sql);
                self::assertStringContainsString("g.first_record_postdate >= '2000-01-01'", $sql);
                self::assertStringContainsString("g.last_record_postdate >= '2000-01-01'", $sql);
                self::assertStringContainsString('CAST(g.last_record AS SIGNED) < 9223372036854775807', $sql);
                self::assertStringContainsString('LIMIT 16', $sql);
                self::assertSame(['alt.backfill-only', 'alt.active'], $bindings);

                return true;
            })
            ->andReturn([(object) [
                'name' => 'alt.test',
                'backfill_cursor' => 100_000,
                'cursor_postdate' => '2020-01-01 00:00:00',
                'remaining_articles' => 90_000,
            ]]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            eligibility: new BackfillDateEligibilityPolicy(1),
        );

        self::assertSame([[
            'name' => 'alt.test',
            'cursor' => 100_000,
            'cursor_postdate' => '2020-01-01 00:00:00',
            'remaining_articles' => 90_000,
        ]], $repository->backfillCandidates());
    }

    public function test_backfill_candidates_admit_only_groups_with_the_backfill_flag(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', ['all']);

        DB::shouldReceive('select')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('WHERE g.backfill = 1', $sql);
                self::assertStringNotContainsString('OR g.active = 1', $sql);
                self::assertStringContainsString('(NOW() - INTERVAL g.backfill_target DAY) < g.first_record_postdate', $sql);
                self::assertSame([], $bindings);

                return true;
            })
            ->andReturn([]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            eligibility: new BackfillDateEligibilityPolicy(1),
        );

        self::assertSame([], $repository->backfillCandidates());
    }

    public function test_backfill_candidate_remaining_articles_are_capped_at_the_configured_source_stop_cursor(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', ['alt.test']);
        config()->set('nntmux.orchestrator.backfill_stop_cursors', 'alt.test:60000');
        DB::shouldReceive('select')->once()->andReturn([(object) [
            'name' => 'alt.test',
            'backfill_cursor' => 100_000,
            'cursor_postdate' => '2020-01-01 00:00:00',
            'remaining_articles' => 90_000,
        ]]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            eligibility: new BackfillDateEligibilityPolicy(1),
        );

        // Exactly the distance to the audited floor, so the final permit lands
        // on it. It used to report 10k more -- the provider reserve the lane
        // never spent -- and no permit ever reached the boundary.
        self::assertSame([[
            'name' => 'alt.test',
            'cursor' => 100_000,
            'cursor_postdate' => '2020-01-01 00:00:00',
            'remaining_articles' => 40_000,
        ]], $repository->backfillCandidates());
    }

    public function test_backfill_candidate_stop_cursor_fails_closed_once_reached_or_when_invalid(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'remainingArticlesWithinStopCursor');

        config()->set('nntmux.orchestrator.backfill_stop_cursors', 'alt.test:60000');
        self::assertSame(0, $method->invoke($repository, 'alt.test', 60_000, 50_000));

        config()->set('nntmux.orchestrator.backfill_stop_cursors', 'alt.test:not-a-cursor');
        self::assertSame(0, $method->invoke($repository, 'alt.test', 100_000, 90_000));
    }

    public function test_backfill_candidates_use_the_configured_current_group_lag(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', ['all']);
        config()->set('nntmux.orchestrator.current_group_max_lag', 50_000);
        DB::shouldReceive('select')
            ->once()
            ->withArgs(function (string $sql): bool {
                self::assertStringContainsString('CAST(g.last_record AS SIGNED) <= 50000)', $sql);
                self::assertStringNotContainsString('CAST(g.last_record AS SIGNED) <= 10000)', $sql);

                return true;
            })
            ->andReturn([]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            eligibility: new BackfillDateEligibilityPolicy(1),
        );

        self::assertSame([], $repository->backfillCandidates());
    }

    public function test_current_group_lag_defaults_to_ten_thousand_and_is_bounded(): void
    {
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(10_000, $repository->currentGroupMaxLag());
        config()->set('nntmux.orchestrator.current_group_max_lag', 50_000);
        self::assertSame(50_000, $repository->currentGroupMaxLag());
        config()->set('nntmux.orchestrator.current_group_max_lag', 0);
        self::assertSame(1_000, $repository->currentGroupMaxLag());
        config()->set('nntmux.orchestrator.current_group_max_lag', 999_999_999);
        self::assertSame(1_000_000, $repository->currentGroupMaxLag());
    }

    public function test_backfill_candidates_fail_closed_without_an_explicit_allowlist(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', []);
        DB::shouldReceive('select')->never();

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([], $repository->backfillCandidates());
    }

    public function test_backfill_candidates_trim_deduplicate_and_bind_exact_allowlist_values(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', [
            ' alt.exact ',
            'alt.exact',
            "alt.quote'bound",
            '',
        ]);
        DB::shouldReceive('select')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('BINARY g.name IN (?, ?)', $sql);
                self::assertSame(['alt.exact', "alt.quote'bound"], $bindings);

                return true;
            })
            ->andReturn([]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            eligibility: new BackfillDateEligibilityPolicy(1),
        );

        self::assertSame([], $repository->backfillCandidates());
    }

    public function test_backfill_candidates_fail_closed_when_allowlist_exceeds_retained_history_bound(): void
    {
        config()->set('nntmux.orchestrator.backfill_probe_groups', array_map(
            static fn (int $index): string => 'alt.probe.'.$index,
            range(1, 17),
        ));
        DB::shouldReceive('select')->never();

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([], $repository->backfillCandidates());
    }

    public function test_pending_cohort_query_matches_collection_and_binary_completion_gates(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 14_400);
        Schema::dropIfExists('settings');
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->string('value');
        });
        Settings::query()->updateOrCreate(['name' => 'completionpercent'], ['value' => '94']);
        DB::shouldReceive('scalar')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('c.filecheck IN (0, 1, 2, 3, 10, 15, 16)', $sql);
                self::assertStringContainsString('GROUP BY c.id, c.totalfiles, c.filecheck, c.dateadded', $sql);
                self::assertStringContainsString('COALESCE(NULLIF(c.totalfiles, 0), MAX(NULLIF(b.filenumber, 0)), 0) > 0', $sql);
                self::assertStringContainsString('COUNT(DISTINCT CASE WHEN b.filenumber > 0 THEN b.filenumber ELSE b.id END)', $sql);
                self::assertStringContainsString('WHEN b.totalparts > 0 AND b.currentparts >= CEIL(b.totalparts * ? / 100) THEN 1', $sql);
                self::assertStringContainsString('END) >= GREATEST(1, CEIL(COALESCE(NULLIF(c.totalfiles, 0), MAX(NULLIF(b.filenumber, 0)), 0) * ? / 100))', $sql);
                self::assertStringContainsString('c.filecheck IN (0, 1, 10)', $sql);
                self::assertStringContainsString('c.dateadded < DATE_SUB(NOW(), INTERVAL ? HOUR)', $sql);
                self::assertSame(2, substr_count(
                    $sql,
                    'COUNT(DISTINCT CASE WHEN b.filenumber > 0 THEN b.filenumber ELSE b.id END)',
                ));
                self::assertStringContainsString('END) = COUNT(b.id)', $sql);
                self::assertStringContainsString('c.filecheck = 3', $sql);
                self::assertSame([
                    'alt.test',
                    '2026-07-13 04:13:35',
                    '2026-07-13 04:12:34',
                    14_400,
                    '2026-07-13 04:13:35',
                    '2026-07-13 04:12:34',
                    14_400,
                    94,
                    94,
                    94,
                    2,
                    94,
                    94,
                ], $bindings);

                return true;
            })
            ->andReturn(0);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(0, $repository->backfillPendingCollectionsForCohort(
            'alt.test',
            '2026-07-13 04:13:35',
            '2026-07-13 04:12:34',
        ));
    }

    public function test_pending_cohort_completion_uses_the_release_pipeline_zero_fallback(): void
    {
        Schema::dropIfExists('settings');
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->string('value');
        });
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'backfillCompletionPercent');

        Settings::query()->updateOrCreate(['name' => 'completionpercent'], ['value' => '0']);
        self::assertSame(100, $method->invoke($repository));

        Settings::query()->updateOrCreate(['name' => 'completionpercent'], ['value' => '94']);
        self::assertSame(94, $method->invoke($repository));
    }

    public function test_group_outcome_uses_a_mariadb_safe_cursor_alias(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('AS backfill_cursor', $sql);
                self::assertDoesNotMatchRegularExpression('/\bAS cursor(?:\s|,|$)/i', $sql);
                self::assertStringContainsString('g.active AS group_active', $sql);
                self::assertStringContainsString('AS raw_collections', $sql);
                self::assertStringContainsString('AS raw_binaries', $sql);
                self::assertStringContainsString('AS partial_collections', $sql);
                self::assertStringContainsString('AS complete_binaries', $sql);
                self::assertSame(['alt.test'], $bindings);

                return true;
            })
            ->andReturn((object) [
                'backfill_cursor' => 12345,
                'cursor_postdate' => '2026-01-02 03:04:05',
                'ready_collections' => 6,
                'releases' => 7,
                'release_high_watermark' => 8,
                'group_active' => 0,
                'raw_collections' => 11,
                'raw_binaries' => 12,
                'partial_collections' => 9,
                'complete_binaries' => 10,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'cursor' => 12345,
            'cursor_postdate' => '2026-01-02 03:04:05',
            'ready_collections' => 6,
            'releases' => 7,
            'release_high_watermark' => 8,
            'group_active' => 0,
            'raw_collections' => 11,
            'raw_binaries' => 12,
            'partial_collections' => 9,
            'complete_binaries' => 10,
        ], $repository->backfillOutcomeForGroup('alt.test'));
    }

    public function test_completed_nzbs_for_a_carried_release_cohort_are_bounded_by_id_and_postdate(): void
    {
        DB::shouldReceive('scalar')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('r.id > ?', $sql);
                self::assertStringContainsString('r.id <= ?', $sql);
                self::assertStringContainsString('r.nzbstatus = 1', $sql);
                self::assertSame(['alt.test', 100, 103, '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600, '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600], $bindings);

                return true;
            })
            ->andReturn(2);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(2, $repository->backfillCompletedNzbsForReleaseCohort(
            'alt.test',
            100,
            103,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_carried_cohort_category_counts_keep_the_release_id_upper_bound(): void
    {
        config()->set('nntmux.orchestrator.backfill_min_payload_bytes', 104857600);

        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('r.id > ?', $sql);
                self::assertStringContainsString('r.id <= ?', $sql);
                self::assertStringContainsString('c.root_categories_id NOT IN (1, 2000, 5000)', $sql);
                self::assertStringContainsString('c.id NOT IN (2999, 5999)', $sql);
                self::assertStringContainsString('c.id IN (2999, 5999)', $sql);
                self::assertSame(6, substr_count($sql, "LOWER(COALESCE(r.name, '')) REGEXP"));
                self::assertSame(6, substr_count($sql, "LOWER(COALESCE(r.searchname, '')) REGEXP"));
                self::assertSame(2, substr_count($sql, 'r.size >= ?'));
                $episode = '(^|[^[:alnum:]])s[0-9]{1,2}[ ._-]*e[0-9]{1,3}([^[:alnum:]]|$)';
                $dateRange = '(^|[^[:alnum:]])(0?[1-9]|[12][0-9]|3[01])\.-(0?[1-9]|[12][0-9]|3[01])\.(0?[1-9]|1[0-2])\.[0-9]{2}([^[:alnum:]]|$)';
                $completeSeries = '(^|[^[:alnum:]])komplett[ ._-]+abenteuerserie[ ._-]+(19|20)[0-9]{2}([^[:alnum:]]|$).*(avi|mkv|mp4|mpeg|xvid|divx|h\\.?26[45])([^[:alnum:]]|$)';
                self::assertSame([
                    $episode, $episode, 0, $dateRange, $dateRange, 0, $completeSeries, $completeSeries, 104857600,
                    $episode, $episode, 0, $dateRange, $dateRange, 0, $completeSeries, $completeSeries, 104857600,
                    'alt.test', 100, 103,
                    '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600,
                    '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600,
                ], $bindings);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 0,
                'non_target_count' => 1,
                'uncategorized_count' => 0,
                'target_bytes' => 0,
                'non_target_bytes' => 100,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'target' => 0,
            'non_target' => 1,
            'uncategorized' => 0,
        ], $repository->backfillCompletedNzbCategoryCountsForReleaseCohort(
            'alt.test',
            100,
            103,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    #[DataProvider('tvEpisodeIdentityProvider')]
    public function test_tv_other_episode_identity_is_conservative_and_null_safe(
        ?string $name,
        ?string $searchName,
        bool $expected,
    ): void {
        $reflection = new ReflectionClass(PipelineSnapshotRepository::class);
        $pattern = $reflection->getReflectionConstant('BACKFILL_TV_EPISODE_PATTERN')?->getValue();

        self::assertIsString($pattern);
        self::assertSame(
            $expected,
            preg_match('/'.$pattern.'/i', $name ?? '') === 1
                || preg_match('/'.$pattern.'/i', $searchName ?? '') === 1,
        );
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function tvEpisodeIdentityProvider(): iterable
    {
        yield 'search name SxxExx' => [null, 'Show.S01E02.1080p', true];
        yield 'release name only with separators' => ['Show S1 E2', null, true];
        yield 'nullable search name' => ['Another.Show.S12E103.WEB', null, true];
        yield 'unsafe one-x form' => ['Show.1x02.1080p', null, false];
        yield 'embedded token without boundaries' => ['XS01E01Y', null, false];
        yield 'token split across fields' => ['Show.S01', 'E02.1080p', false];
        yield 'both fields null' => [null, null, false];
        yield 'TV Other without an episode token' => ['Show Season One Pack', null, false];
    }

    #[DataProvider('tvDateRangeIdentityProvider')]
    public function test_tv_other_date_range_identity_requires_a_valid_explicit_day_range(
        string $name,
        bool $expected,
    ): void {
        $reflection = new ReflectionClass(PipelineSnapshotRepository::class);
        $pattern = $reflection->getReflectionConstant('BACKFILL_TV_DATE_RANGE_PATTERN')?->getValue();

        self::assertIsString($pattern);
        self::assertSame($expected, preg_match('/'.$pattern.'/i', $name) === 1);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function tvDateRangeIdentityProvider(): iterable
    {
        yield 'observed Unter uns batch' => ['Unter uns 6.-9.7.26 by Uwealex01', true];
        yield 'observed Alles was zaehlt batch' => ['Alles was zaehlt 6.-10.7.26', true];
        yield 'single date is not a batch' => ['Release 9.7.26', false];
        yield 'missing dotted range separator' => ['Software 6-9.7.26', false];
        yield 'invalid first day' => ['Show 36.-9.7.26', false];
        yield 'invalid second day' => ['Show 6.-39.7.26', false];
        yield 'invalid month' => ['Show 6.-9.17.26', false];
        yield 'four digit year is outside observed identity' => ['Show 6.-9.7.2026', false];
    }

    public function test_group_cohort_nzb_count_is_bounded_by_release_id_and_tolerates_provider_date_disorder(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 3600);

        DB::shouldReceive('scalar')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('r.id > ?', $sql);
                self::assertStringContainsString('r.nzbstatus = 1', $sql);
                self::assertStringContainsString('r.postdate BETWEEN DATE_SUB(LEAST(?, ?), INTERVAL ? SECOND)', $sql);
                self::assertStringContainsString('AND DATE_ADD(GREATEST(?, ?), INTERVAL ? SECOND)', $sql);
                self::assertSame([
                    'alt.test',
                    123,
                    '2026-01-02 03:04:05',
                    '2026-01-01 03:04:05',
                    3600,
                    '2026-01-02 03:04:05',
                    '2026-01-01 03:04:05',
                    3600,
                ], $bindings);

                return true;
            })
            ->andReturn(3);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(3, $repository->backfillCreatedNzbsForCohort(
            'alt.test',
            123,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_group_cohort_completed_nzbs_are_split_into_target_wrong_and_uncategorized_roots(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 3600);
        config()->set('nntmux.orchestrator.backfill_min_payload_bytes', 104857600);

        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('AS target', $sql);
                self::assertStringContainsString('AS non_target', $sql);
                self::assertStringContainsString('AS uncategorized', $sql);
                self::assertStringContainsString('LEFT JOIN categories c ON c.id = r.categories_id', $sql);
                self::assertStringContainsString('c.root_categories_id IN (2000, 5000)', $sql);
                self::assertStringContainsString('c.root_categories_id NOT IN (1, 2000, 5000)', $sql);
                self::assertStringContainsString('c.root_categories_id = 1', $sql);
                self::assertStringContainsString('c.id NOT IN (2999, 5999)', $sql);
                self::assertStringContainsString('c.id IN (2999, 5999)', $sql);
                self::assertSame(6, substr_count($sql, "LOWER(COALESCE(r.name, '')) REGEXP"));
                self::assertSame(6, substr_count($sql, "LOWER(COALESCE(r.searchname, '')) REGEXP"));
                self::assertStringContainsString('r.id > ?', $sql);
                self::assertStringContainsString('r.nzbstatus = 1', $sql);
                self::assertSame(2, substr_count($sql, 'r.size >= ?'));
                $episode = '(^|[^[:alnum:]])s[0-9]{1,2}[ ._-]*e[0-9]{1,3}([^[:alnum:]]|$)';
                $dateRange = '(^|[^[:alnum:]])(0?[1-9]|[12][0-9]|3[01])\.-(0?[1-9]|[12][0-9]|3[01])\.(0?[1-9]|1[0-2])\.[0-9]{2}([^[:alnum:]]|$)';
                $completeSeries = '(^|[^[:alnum:]])komplett[ ._-]+abenteuerserie[ ._-]+(19|20)[0-9]{2}([^[:alnum:]]|$).*(avi|mkv|mp4|mpeg|xvid|divx|h\\.?26[45])([^[:alnum:]]|$)';
                self::assertSame([
                    $episode, $episode, 0, $dateRange, $dateRange, 0, $completeSeries, $completeSeries, 104857600,
                    $episode, $episode, 0, $dateRange, $dateRange, 0, $completeSeries, $completeSeries, 104857600,
                    'alt.test', 123,
                    '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600,
                    '2026-01-02 03:04:05', '2026-01-01 03:04:05', 3600,
                ], $bindings);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 2,
                'non_target_count' => 1,
                'uncategorized_count' => 3,
                'target_bytes' => 900,
                'non_target_bytes' => 100,
                'uncategorized_bytes' => 300,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'target' => 2,
            'non_target' => 1,
            'uncategorized' => 3,
        ], $repository->backfillCreatedNzbCategoryCountsForCohort(
            'alt.test',
            123,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_group_cohort_created_releases_are_classified_before_their_nzbs_complete(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 3600);
        config()->set('nntmux.orchestrator.backfill_min_payload_bytes', 104857600);
        config()->set('nntmux.orchestrator.backfill_tv_date_range_groups', ['alt.other']);

        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('AS target', $sql);
                self::assertStringContainsString('AS non_target', $sql);
                self::assertStringContainsString('AS uncategorized', $sql);
                self::assertStringNotContainsString('r.nzbstatus = 1', $sql);
                self::assertSame('alt.test', $bindings[18] ?? null);
                self::assertSame(123, $bindings[19] ?? null);
                self::assertSame(0, $bindings[2] ?? null);
                self::assertSame(0, $bindings[5] ?? null);
                self::assertSame(0, $bindings[11] ?? null);
                self::assertSame(0, $bindings[14] ?? null);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 4,
                'non_target_count' => 0,
                'uncategorized_count' => 0,
                'target_bytes' => 4_000,
                'non_target_bytes' => 0,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'target' => 4,
            'non_target' => 0,
            'uncategorized' => 0,
        ], $repository->backfillCreatedReleaseCategoryCountsForCohort(
            'alt.test',
            123,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_group_cohort_category_bytes_use_the_same_payload_identity_and_completed_nzb_fence(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 3600);
        config()->set('nntmux.orchestrator.backfill_min_payload_bytes', 104857600);
        config()->set('nntmux.orchestrator.backfill_tv_date_range_groups', ['alt.test']);
        config()->set('nntmux.orchestrator.backfill_tv_complete_series_groups', ['alt.test']);

        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('THEN classified.size ELSE 0 END', $sql);
                self::assertStringContainsString('AS target_count', $sql);
                self::assertStringContainsString('AS target_bytes', $sql);
                self::assertStringContainsString('r.nzbstatus = 1', $sql);
                self::assertStringNotContainsString('r.id <= ?', $sql);
                self::assertSame('alt.test', $bindings[18] ?? null);
                self::assertSame(123, $bindings[19] ?? null);
                self::assertSame(1, $bindings[2] ?? null);
                self::assertSame(1, $bindings[5] ?? null);
                self::assertSame(1, $bindings[11] ?? null);
                self::assertSame(1, $bindings[14] ?? null);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 1,
                'non_target_count' => 1,
                'uncategorized_count' => 0,
                'target_bytes' => 3_867_698_952,
                'non_target_bytes' => 324_000_760,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'target' => 3_867_698_952,
            'non_target' => 324_000_760,
            'uncategorized' => 0,
        ], $repository->backfillCreatedNzbCategoryBytesForCohort(
            'alt.test',
            123,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_created_release_category_bytes_do_not_require_completed_nzbs(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('THEN classified.size ELSE 0 END', $sql);
                self::assertStringNotContainsString('r.nzbstatus = 1', $sql);
                self::assertSame('alt.test', $bindings[18] ?? null);
                self::assertSame(123, $bindings[19] ?? null);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 1,
                'non_target_count' => 1,
                'uncategorized_count' => 0,
                'target_bytes' => 900,
                'non_target_bytes' => 100,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(
            ['target' => 900, 'non_target' => 100, 'uncategorized' => 0],
            $repository->backfillCreatedReleaseCategoryBytesForCohort(
                'alt.test',
                123,
                '2026-01-02 03:04:05',
                '2026-01-01 03:04:05',
            ),
        );
    }

    public function test_carried_release_category_bytes_are_generation_bounded(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('r.nzbstatus = 1', $sql);
                self::assertStringContainsString('r.id <= ?', $sql);
                self::assertSame('alt.test', $bindings[18] ?? null);
                self::assertSame(100, $bindings[19] ?? null);
                self::assertSame(103, $bindings[20] ?? null);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 1,
                'non_target_count' => 1,
                'uncategorized_count' => 0,
                'target_bytes' => 900,
                'non_target_bytes' => 100,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(
            ['target' => 900, 'non_target' => 100, 'uncategorized' => 0],
            $repository->backfillCompletedNzbCategoryBytesForReleaseCohort(
                'alt.test',
                100,
                103,
                '2026-01-02 03:04:05',
                '2026-01-01 03:04:05',
            ),
        );

        self::assertSame(
            ['target' => 0, 'non_target' => 0, 'uncategorized' => 0],
            $repository->backfillCompletedNzbCategoryBytesForReleaseCohort(
                'alt.test',
                103,
                103,
                '2026-01-02 03:04:05',
                '2026-01-01 03:04:05',
            ),
        );
    }

    public function test_atomic_carried_release_quality_returns_counts_and_bytes_with_one_upper_bounded_query(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('AS target_count', $sql);
                self::assertStringContainsString('AS target_bytes', $sql);
                self::assertStringContainsString('r.id <= ?', $sql);
                self::assertSame(103, $bindings[20] ?? null);

                return true;
            })
            ->andReturn((object) [
                'target_count' => 3,
                'non_target_count' => 1,
                'uncategorized_count' => 0,
                'target_bytes' => 3_867_698_952,
                'non_target_bytes' => 324_000_760,
                'uncategorized_bytes' => 0,
            ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'counts' => ['target' => 3, 'non_target' => 1, 'uncategorized' => 0],
            'bytes' => ['target' => 3_867_698_952, 'non_target' => 324_000_760, 'uncategorized' => 0],
        ], $repository->backfillCompletedNzbCategoryQualityForReleaseCohort(
            'alt.test',
            100,
            103,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_release_backlog_only_counts_collections_from_processable_groups(): void
    {
        $source = file_get_contents(__DIR__.'/../../../app/Services/Orchestrator/PipelineSnapshotRepository.php');

        self::assertIsString($source);
        self::assertStringContainsString('sc.ready_collections AS releases_backlog', $source);
        self::assertStringContainsString('COALESCE(SUM(c.filecheck = 3), 0) AS ready_collections', $source);
        self::assertStringContainsString(
            'FROM collections c INNER JOIN usenet_groups g ON g.id = c.groups_id
                WHERE c.filecheck IN (0, 1, 2, 3, 15, 16) AND (g.active = 1 OR g.backfill = 1)) AS sc',
            $source,
        );
        self::assertStringNotContainsString(
            '(SELECT COUNT(*) FROM collections WHERE filecheck = 3) AS releases_backlog',
            $source,
        );
    }

    public function test_exact_release_quality_reuses_misc_pattern_and_minimum_payload_policy(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux.orchestrator.backfill_min_payload_bytes' => 100,
            'nntmux.orchestrator.backfill_tv_date_range_groups' => [],
            'nntmux.orchestrator.backfill_tv_complete_series_groups' => [],
        ]);
        DB::purge('sqlite');
        Schema::create('categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('root_categories_id')->nullable();
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('searchname');
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('categories_id')->nullable();
            $table->unsignedTinyInteger('nzbstatus');
        });
        DB::table('categories')->insert([
            ['id' => 2040, 'root_categories_id' => 2000],
            ['id' => 2999, 'root_categories_id' => 2000],
            ['id' => 3040, 'root_categories_id' => 3000],
        ]);
        DB::table('releases')->insert([
            ['id' => 1, 'name' => 'Movie.2026', 'searchname' => 'Movie 2026', 'size' => 1_000, 'categories_id' => 2040, 'nzbstatus' => 1],
            ['id' => 2, 'name' => 'Show.S01E02', 'searchname' => 'Show S01E02', 'size' => 1_000, 'categories_id' => 2999, 'nzbstatus' => 1],
            ['id' => 3, 'name' => 'Unknown.Payload', 'searchname' => 'Unknown Payload', 'size' => 1_000, 'categories_id' => 2999, 'nzbstatus' => 1],
            ['id' => 4, 'name' => 'Tiny.Movie', 'searchname' => 'Tiny Movie', 'size' => 99, 'categories_id' => 2040, 'nzbstatus' => 1],
            ['id' => 5, 'name' => 'Lossless.Audio', 'searchname' => 'Lossless Audio', 'size' => 1_000, 'categories_id' => 3040, 'nzbstatus' => 1],
        ]);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame([
            'counts' => ['target' => 2, 'non_target' => 1, 'uncategorized' => 1],
            'bytes' => ['target' => 2_000, 'non_target' => 1_000, 'uncategorized' => 1_000],
        ], $repository->currentForwardReleaseQualityForIds([1, 2, 3, 4, 5], 'alt.test'));
    }

    public function test_group_cohort_release_count_uses_the_same_exact_attribution_window_without_requiring_an_nzb(): void
    {
        config()->set('nntmux.orchestrator.backfill_cohort_postdate_tolerance_seconds', 3600);

        DB::shouldReceive('scalar')
            ->once()
            ->withArgs(function (string $sql, array $bindings): bool {
                self::assertStringContainsString('r.id > ?', $sql);
                self::assertStringNotContainsString('r.nzbstatus = 1', $sql);
                self::assertStringContainsString('r.postdate BETWEEN DATE_SUB(LEAST(?, ?), INTERVAL ? SECOND)', $sql);
                self::assertStringContainsString('AND DATE_ADD(GREATEST(?, ?), INTERVAL ? SECOND)', $sql);
                self::assertSame([
                    'alt.test',
                    123,
                    '2026-01-02 03:04:05',
                    '2026-01-01 03:04:05',
                    3600,
                    '2026-01-02 03:04:05',
                    '2026-01-01 03:04:05',
                    3600,
                ], $bindings);

                return true;
            })
            ->andReturn(2);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );

        self::assertSame(2, $repository->backfillCreatedReleasesForCohort(
            'alt.test',
            123,
            '2026-01-02 03:04:05',
            '2026-01-01 03:04:05',
        ));
    }

    public function test_body_recovery_queue_excludes_ordinary_and_exhausted_missed_parts(): void
    {
        config()->set('nntmux.body_preamble_deobfuscate_groups', 'alt.test');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255))');
        DB::statement('CREATE TABLE missed_parts (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER,
            attempts INTEGER,
            recovery_kind VARCHAR(32)
        )');
        DB::table('usenet_groups')->insert(['id' => 1, 'name' => 'alt.test']);
        DB::table('missed_parts')->insert([
            ['id' => 1, 'groups_id' => 1, 'attempts' => 0, 'recovery_kind' => 'body_preamble'],
            ['id' => 2, 'groups_id' => 1, 'attempts' => 0, 'recovery_kind' => null],
            ['id' => 3, 'groups_id' => 1, 'attempts' => 3, 'recovery_kind' => 'body_preamble'],
        ]);

        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
        );
        $method = new ReflectionMethod($repository, 'bodyRecoveryQueueBacklog');

        self::assertSame(1, $method->invoke($repository));
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
