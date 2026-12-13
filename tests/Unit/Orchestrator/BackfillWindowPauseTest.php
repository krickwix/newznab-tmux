<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Models\Settings;
use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Orchestrator\BackfillWindow;
use App\Services\Orchestrator\BackfillWindowPause;
use App\Services\Orchestrator\ControlProfile;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\PipelineSnapshot;
use App\Services\Orchestrator\PipelineSnapshotRepository;
use App\Services\Orchestrator\PrometheusSafetySignalProvider;
use App\Services\Orchestrator\WorkerControlPolicy;
use App\Services\Orchestrator\WorkerControlStateStore;
use App\Services\Orchestrator\WorkerOrchestrator;
use App\Services\Orchestrator\WorkerProfileApplier;
use App\Services\Runners\BinariesRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

final class BackfillWindowPauseTest extends TestCase
{
    private const int NOW = 1_765_591_200;

    private const array HDTV = [
        'name' => 'alt.binaries.hdtv.x264',
        'cursor' => 5_000_000,
        'cursor_postdate' => '2026-01-01 00:00:00',
        'remaining_articles' => 4_000_000,
        'safe_quantity' => 200_000,
    ];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_open_window_without_a_target_does_not_pause(): void
    {
        $decision = $this->pause()->decide(true, false, false, null, self::NOW);

        self::assertTrue($decision['open']);
        self::assertFalse($decision['active']);
        self::assertSame('backfill_not_admissible', $decision['reason']);
    }

    public function test_open_window_with_an_admissible_target_or_an_active_permit_pauses(): void
    {
        $admissible = $this->pause()->decide(true, false, true, null, self::NOW);
        self::assertTrue($admissible['active']);
        self::assertSame('backfill_admissible', $admissible['reason']);
        self::assertSame(self::NOW, $admissible['since']);

        $permit = $this->pause()->decide(true, true, false, null, self::NOW);
        self::assertTrue($permit['active']);
        self::assertSame('backfill_permit_active', $permit['reason']);
    }

    public function test_closed_window_never_pauses(): void
    {
        $decision = $this->pause()->decide(false, true, true, ['active' => true, 'since' => self::NOW - 60, 'updated_at' => self::NOW - 20], self::NOW);

        self::assertFalse($decision['open']);
        self::assertFalse($decision['active']);
        self::assertSame('window_closed', $decision['reason']);
    }

    public function test_rollback_switch_pauses_on_the_clock_alone(): void
    {
        $decision = (new BackfillWindowPause(requireTarget: false))->decide(true, false, false, null, self::NOW);

        self::assertTrue($decision['active']);
        self::assertSame('clock_only', $decision['reason']);
    }

    public function test_pause_is_held_for_the_minimum_unless_backfill_stays_inadmissible(): void
    {
        $pause = $this->pause();
        $state = $pause->decide(true, false, true, null, self::NOW);
        $since = $state['since'];

        // Pool empties 2 min in: held, the streak counts.
        $now = self::NOW + 120;
        for ($cycle = 1; $cycle <= 2; $cycle++) {
            $state = $pause->decide(true, false, false, $state, $now);
            self::assertTrue($state['active']);
            self::assertSame('hold_min_pause', $state['reason']);
            self::assertSame($cycle, $state['empty_streak']);
            self::assertSame($since, $state['since']);
            $now += 24;
        }
        // The third consecutive empty cycle releases it early.
        $state = $pause->decide(true, false, false, $state, $now);
        self::assertFalse($state['active']);
        self::assertSame('backfill_not_admissible_released', $state['reason']);

        // A candidate resets the streak; past the minimum one empty cycle releases.
        $state = $pause->decide(true, false, true, $state, self::NOW + 200);
        for ($now = self::NOW + 224; $now <= self::NOW + 800; $now += 24) {
            $state = $pause->decide(true, false, $now !== self::NOW + 224, $state, $now);
        }
        self::assertTrue($state['active']);
        self::assertSame(0, $state['empty_streak']);
        self::assertSame(self::NOW + 200, $state['since']);
        $state = $pause->decide(true, false, false, $state, $now);
        self::assertFalse($state['active']);
    }

    public function test_a_stale_previous_state_is_not_held(): void
    {
        $stale = ['active' => true, 'since' => self::NOW - 100, 'empty_streak' => 0, 'updated_at' => self::NOW - 1_000];

        $decision = $this->pause()->decide(true, false, false, $stale, self::NOW);

        self::assertFalse($decision['active']);
        self::assertSame('backfill_not_admissible', $decision['reason']);
    }

    public function test_binaries_lane_pauses_only_on_a_fresh_published_signal(): void
    {
        $this->useSqliteSettings();
        $pause = $this->pause();

        // No signal ever published (orchestrator down): no pause.
        self::assertFalse($pause->forwardFetchPaused(self::NOW));

        $pause->publish($pause->decide(true, false, true, null, self::NOW), self::NOW);
        $this->forgetSettings();
        self::assertTrue($pause->forwardFetchPaused(self::NOW + 30));
        // Stale: the orchestrator stopped refreshing it.
        self::assertFalse($pause->forwardFetchPaused(self::NOW + 181));
        // An expiry no orchestrator cycle would write is not trusted.
        self::assertFalse($pause->forwardFetchPaused(self::NOW - 1_000));

        $pause->publish($pause->decide(true, false, false, null, self::NOW + 30), self::NOW + 30);
        $this->forgetSettings();
        self::assertFalse($pause->forwardFetchPaused(self::NOW + 31));
        self::assertSame('0', (string) DB::table('settings')->where('name', BackfillWindowPause::SETTING)->value('value'));

        self::assertTrue((new BackfillWindowPause(requireTarget: false))->forwardFetchPaused(self::NOW));
    }

    public function test_published_state_feeds_the_next_cycle_hold(): void
    {
        $this->useSqliteSettings();
        $pause = $this->pause();
        $now = time();

        $pause->publish($pause->decide(true, false, true, null, $now - 24), $now - 24);
        $decision = $pause->decide(true, false, false, $pause->previous(), $now);

        self::assertTrue($decision['active']);
        self::assertSame('hold_min_pause', $decision['reason']);
    }

    public function test_window_candidate_ignores_headroom_and_window_groups_but_not_pending_attribution(): void
    {
        $window = new BackfillWindow('00:00-24:00', ['alt.binaries.boneless'], 500_000);
        $candidates = [
            ['name' => 'alt.binaries.hdtv.x264', 'cursor' => 5_000_000, 'cursor_postdate' => '2026-01-01 00:00:00', 'remaining_articles' => 4_000_000],
        ];

        $free = $this->windowCandidate($window, $candidates, []);
        self::assertSame('alt.binaries.hdtv.x264', $free['name'] ?? null);
        self::assertSame(200_000, $free['safe_quantity'] ?? null, 'headroom is lifted to the maximum permit');

        // Logged 2026-12-13 shape 1: a finished hdtv.x264 permit waiting for
        // delayed attribution. The selector picks nothing, so no candidate.
        self::assertNull($this->windowCandidate($window, $candidates, ['alt.binaries.hdtv.x264']));
    }

    public function test_logged_shape_pending_attribution_without_target_does_not_pause(): void
    {
        // 55 cycles 02:00-03:30: [low_pressure_sample, backfill_provider_unavailable,
        // adaptive_backfill_attribution], pending_groups=[hdtv.x264], permit 0.
        $snapshot = new PipelineSnapshot(1, 2, 3, 0, 0, lowPressure: true, providerAvailable: false, cursorAvailable: false, backfillWindow: ['open' => true, 'candidate' => null]);

        $result = $this->runOrchestrator($snapshot, ['orchestrator_bf_permit' => '0', 'orchestrator_bf_completed' => '41', 'orchestrator_bf_group' => 'alt.binaries.hdtv.x264']);

        self::assertContains('backfill_provider_unavailable', $result['reasons']);
        self::assertFalse($result['backfill_window_pause']['active']);
        self::assertSame('backfill_not_admissible', $result['backfill_window_pause']['reason']);
        self::assertSame([], $result['backfill_window']);
        self::assertFalse((new BackfillWindowPause)->forwardFetchPaused(time()));
    }

    public function test_logged_shape_no_eligible_supply_with_headroom_does_not_pause(): void
    {
        // 33 cycles: [low_pressure_sample, backfill_no_eligible_supply,
        // adaptive_backfill_idle], target hdtv.x264, yield 0.025/10k,
        // safe_quantity 460000: headroom is not the blocker.
        $snapshot = new PipelineSnapshot(
            1, 2, 3, 0, 0,
            lowPressure: true,
            eligibleBackfillSupply: false,
            eligibleNzbs: 120,
            backfillGroup: 'alt.binaries.hdtv.x264',
            backfillCursor: 5_000_000,
            backfillYieldNzbsPer10k: 0.025,
            backfillRemainingArticles: 4_000_000,
            backfillSafeQuantity: 460_000,
            backfillWindow: ['open' => true, 'candidate' => self::HDTV],
        );

        $result = $this->runOrchestrator($snapshot, ['orchestrator_bf_permit' => '0']);

        self::assertContains('backfill_no_eligible_supply', $result['reasons']);
        self::assertFalse($result['backfill_window_pause']['admissible']);
        self::assertFalse($result['backfill_window_pause']['active']);
        self::assertSame('alt.binaries.hdtv.x264', $result['backfill_window_pause']['candidate']);
    }

    public function test_qualified_candidate_blocked_only_by_headroom_pauses(): void
    {
        // Same target, nothing left to make into NZBs, but no headroom for
        // any permit, so no target this cycle: the pause is what would admit it.
        $snapshot = new PipelineSnapshot(
            1, 2, 3, 0, 0,
            lowPressure: true,
            providerAvailable: false,
            cursorAvailable: false,
            eligibleNzbs: 0,
            backfillSafeQuantity: 0,
            backfillWindow: ['open' => true, 'candidate' => self::HDTV],
        );

        $result = $this->runOrchestrator($snapshot, ['orchestrator_bf_permit' => '0']);

        self::assertFalse($result['backfill_permitted']);
        self::assertTrue($result['backfill_window_pause']['admissible']);
        self::assertTrue($result['backfill_window_pause']['active']);
        self::assertSame('backfill_admissible', $result['backfill_window_pause']['reason']);
        self::assertSame(['alt.binaries.boneless'], $result['backfill_window']);
        $this->forgetSettings();
        self::assertTrue((new BackfillWindowPause)->forwardFetchPaused(time()));
    }

    public function test_only_an_unfinished_permit_outside_the_window_holds_the_pause(): void
    {
        $blocked = new PipelineSnapshot(1, 2, 3, 0, 0, lowPressure: true, providerAvailable: false, cursorAvailable: false, backfillWindow: ['open' => true, 'candidate' => null]);

        $running = $this->runOrchestrator($blocked, ['orchestrator_bf_permit' => '42', 'orchestrator_bf_claimed' => '42', 'orchestrator_bf_completed' => '41', 'orchestrator_bf_group' => 'alt.binaries.hdtv.x264']);
        self::assertTrue($running['backfill_window_pause']['permit_active']);
        self::assertTrue($running['backfill_window_pause']['active']);

        $completed = $this->runOrchestrator($blocked, ['orchestrator_bf_permit' => '42', 'orchestrator_bf_completed' => '42', 'orchestrator_bf_group' => 'alt.binaries.hdtv.x264']);
        self::assertFalse($completed['backfill_window_pause']['permit_active']);

        $windowGroup = $this->runOrchestrator($blocked, ['orchestrator_bf_permit' => '42', 'orchestrator_bf_group' => 'alt.binaries.boneless']);
        self::assertFalse($windowGroup['backfill_window_pause']['permit_active']);
    }

    public function test_binaries_runner_keeps_forward_fetch_without_a_fresh_signal(): void
    {
        $this->useSqliteSettings();
        config([
            'nntmux.orchestrator.backfill_window.schedule' => '00:00-24:00',
            'nntmux.orchestrator.backfill_window.paused_groups' => ['alt.binaries.boneless'],
            'nntmux.orchestrator.backfill_window.require_target' => true,
        ]);
        $groups = [(object) ['name' => 'alt.binaries.boneless'], (object) ['name' => 'alt.binaries.teevee']];
        $filter = new ReflectionMethod(BinariesRunner::class, 'withoutWindowPausedGroups');
        $runner = new BinariesRunner;

        $noSignal = $filter->invoke($runner, $groups, 'name');

        (new BackfillWindowPause)->publish(['active' => true], time());
        $this->forgetSettings();
        $fresh = $filter->invoke($runner, $groups, 'name');

        config(['nntmux.orchestrator.backfill_window.require_target' => false]);
        DB::table('settings')->where('name', BackfillWindowPause::SETTING)->update(['value' => '0']);
        $this->forgetSettings();
        $rollback = $filter->invoke($runner, $groups, 'name');

        self::assertSame(['alt.binaries.boneless', 'alt.binaries.teevee'], array_column($noSignal, 'name'));
        self::assertSame(['alt.binaries.teevee'], array_column($fresh, 'name'));
        self::assertSame(['alt.binaries.teevee'], array_column($rollback, 'name'));
    }

    public function test_orchestrator_publishes_the_decision_only_in_active_mode(): void
    {
        $snapshot = new PipelineSnapshot(1, 2, 3, 0, 0, lowPressure: true, providerAvailable: false, cursorAvailable: false, backfillSafeQuantity: 0, backfillWindow: ['open' => true, 'candidate' => self::HDTV]);

        $shadow = $this->runOrchestrator($snapshot, [], true);
        self::assertTrue($shadow['backfill_window_pause']['active']);
        self::assertNull(DB::table('settings')->where('name', BackfillWindowPause::SETTING)->value('value'));
        self::assertNull((new BackfillWindowPause)->previous());
    }

    private function pause(): BackfillWindowPause
    {
        return new BackfillWindowPause(requireTarget: true, minPauseSeconds: 600, releaseEmptyCycles: 3, signalTtlSeconds: 180);
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, mixed>
     */
    private function runOrchestrator(PipelineSnapshot $snapshot, array $settings, bool $shadow = false): array
    {
        $this->useSqliteSettings();
        config([
            'nntmux.orchestrator.auto_backfill' => false,
            'nntmux.orchestrator.lock_store' => 'array',
            'nntmux.orchestrator.backfill_window.paused_groups' => ['alt.binaries.boneless'],
            'nntmux.orchestrator.backfill_window.require_target' => true,
        ]);
        foreach ($settings as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value]);
        }
        $this->forgetSettings();
        $store = new WorkerControlStateStore;
        $store->storeState(new ControlState(profile: ControlProfile::Fill));
        $snapshots = Mockery::mock(PipelineSnapshotRepository::class);
        $snapshots->shouldReceive('capture')->andReturn($snapshot);
        $applier = Mockery::mock(WorkerProfileApplier::class);
        $applier->shouldReceive('apply')->andReturn(8);

        return (new WorkerOrchestrator($snapshots, new WorkerControlPolicy, $store, $applier))->runOnce($shadow);
    }

    /**
     * @param  list<array{name: string, cursor: int, cursor_postdate: string, remaining_articles: int}>  $candidates
     * @param  list<string>  $pending
     * @return array<string, mixed>|null
     */
    private function windowCandidate(BackfillWindow $window, array $candidates, array $pending): ?array
    {
        config(['nntmux.orchestrator.backfill_max_quantity' => 200_000]);
        $state = Mockery::mock(WorkerControlStateStore::class)->shouldIgnoreMissing();
        $state->shouldReceive('pendingBackfillDelayedAttributionGroups')->andReturn($pending);
        $state->shouldReceive('backfillContextRepeat')->andReturn(null);
        $state->shouldReceive('backfillDelayedAttributionExpectedCursorPostdate')->andReturn(null);
        $state->shouldReceive('backfillDelayedAttributionCanContinue')->andReturn(false);
        $repository = new PipelineSnapshotRepository(
            new PrometheusSafetySignalProvider,
            app(NzbBacklogCreationService::class),
            null,
            $state,
            null,
            null,
            $window,
        );
        $method = new ReflectionMethod(PipelineSnapshotRepository::class, 'windowBackfillCandidate');

        return $method->invoke($repository, $candidates, [], new ControlState(profile: ControlProfile::Fill));
    }

    private function useSqliteSettings(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        Cache::store('array')->flush();
        DB::purge('sqlite');
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->string('value');
        });
        $this->forgetSettings();
    }

    private function forgetSettings(): void
    {
        Settings::forgetMemoizedSettings();
        Settings::forgetCachedSettings();
    }
}
