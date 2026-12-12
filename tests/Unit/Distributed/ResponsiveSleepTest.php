<?php

declare(strict_types=1);

namespace Tests\Unit\Distributed;

use App\Services\Distributed\ResponsiveSleep;
use App\Services\Tmux\TmuxMonitorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ResponsiveSleepTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nntmux.distributed_control_sleep_slice_seconds' => 5,
            'nntmux.distributed_responsive_sleep_disabled_lanes' => [],
        ]);
    }

    /** @return array<string, array{string, string, int, int}> */
    public static function laneTimerDrops(): array
    {
        return [
            // job, timer key, planned sleep, newly published timer
            'binaries 300 -> 30' => ['binaries', 'orchestrator_bins_timer', 300, 30],
            'binaries 160 -> 30' => ['binaries', 'orchestrator_bins_timer', 160, 30],
            'nzb-backlog 180 -> 20' => ['nzb-backlog', 'orchestrator_nzb_timer', 180, 20],
            'backfill 60 -> 10' => ['backfill', 'orchestrator_back_timer', 60, 10],
            'releases 180 -> 10' => ['releases', 'orchestrator_rel_timer', 180, 10],
        ];
    }

    #[DataProvider('laneTimerDrops')]
    public function test_sleep_ends_once_the_newly_published_timer_has_elapsed(
        string $job,
        string $timerKey,
        int $planned,
        int $published,
    ): void {
        [$sleeper, $slept] = $this->recordingSleeper();
        $shortened = [];

        $total = $sleeper->sleep(
            $job,
            $planned,
            fn (array $keys): array => $this->controls([$timerKey => $published]),
            static function (int $from, int $to) use (&$shortened): void {
                $shortened[] = [$from, $to];
            },
        );

        // Wakes on the first slice boundary at or past the new timer, and
        // never before it.
        self::assertGreaterThanOrEqual($published, $total);
        self::assertLessThan($published + 5, $total);
        self::assertSame([[$planned, $published]], $shortened);
        self::assertSame($total, array_sum($slept()));
    }

    public function test_never_wakes_before_the_new_timer_even_when_it_drops_mid_sleep(): void
    {
        [$sleeper, $slept] = $this->recordingSleeper();
        $reads = 0;

        $total = $sleeper->sleep('binaries', 300, function () use (&$reads): array {
            $reads++;

            // Spike for the first 20 s, then the orchestrator publishes 45 s.
            return $this->controls(['orchestrator_bins_timer' => $reads < 4 ? 300 : 45]);
        });

        self::assertSame(45, $total);
        self::assertSame([5, 5, 5, 5, 5, 5, 5, 5, 5], $slept());
    }

    public function test_a_stale_lease_never_shortens_the_fail_safe_sleep(): void
    {
        [$sleeper, $slept] = $this->recordingSleeper();

        $total = $sleeper->sleep('binaries', 300, fn (): array => $this->controls(
            ['orchestrator_bins_timer' => 30],
            leaseUntil: time() - 1,
        ));

        self::assertSame(300, $total);
        self::assertCount(60, $slept());
    }

    public function test_a_non_active_mode_or_unfresh_read_never_shortens_the_sleep(): void
    {
        self::assertSame(180, ResponsiveSleep::target('nzb-backlog', 180, $this->controls(
            ['orchestrator_nzb_timer' => 20],
            mode: 'failsafe',
        )));
        self::assertSame(180, ResponsiveSleep::target('nzb-backlog', 180, [
            'fresh' => false,
            'settings' => ['orchestrator_mode' => 'active', 'orchestrator_lease_until' => time() + 60, 'orchestrator_nzb_timer' => 20],
        ]));
    }

    public function test_a_failed_control_read_keeps_the_original_duration(): void
    {
        [$sleeper] = $this->recordingSleeper();

        $total = $sleeper->sleep('nzb-backlog', 180, static function (): array {
            throw new RuntimeException('settings read failed');
        });

        self::assertSame(180, $total);
    }

    public function test_a_missing_timer_row_keeps_the_original_duration(): void
    {
        self::assertSame(300, ResponsiveSleep::target('binaries', 300, $this->controls([])));
        self::assertSame(300, ResponsiveSleep::target('binaries', 300, $this->controls(['orchestrator_bins_timer' => ''])));
    }

    public function test_refreshed_timers_never_lengthen_the_sleep(): void
    {
        self::assertSame(20, ResponsiveSleep::target('releases', 20, $this->controls(['orchestrator_rel_timer' => 180])));
    }

    public function test_nzb_wake_respects_the_catalog_floor_of_twenty_seconds(): void
    {
        self::assertSame(20, ResponsiveSleep::target('nzb-backlog', 180, $this->controls(['orchestrator_nzb_timer' => 1])));
    }

    public function test_exit_or_releases_stop_wakes_immediately_under_a_fresh_lease(): void
    {
        self::assertSame(0, ResponsiveSleep::target('binaries', 300, $this->controls(['exit' => 1, 'orchestrator_bins_timer' => 300])));
        self::assertSame(0, ResponsiveSleep::target('releases', 180, $this->controls(['releases_run' => 0, 'orchestrator_rel_timer' => 180])));
        // releases_run is a releases-only control.
        self::assertSame(300, ResponsiveSleep::target('binaries', 300, $this->controls(['releases_run' => 0, 'orchestrator_bins_timer' => 300])));
    }

    public function test_lanes_can_be_disabled_and_unknown_lanes_are_never_responsive(): void
    {
        self::assertTrue(ResponsiveSleep::enabledFor('binaries'));
        self::assertFalse(ResponsiveSleep::enabledFor('fixnames'));

        config(['nntmux.distributed_responsive_sleep_disabled_lanes' => ['binaries']]);

        self::assertFalse(ResponsiveSleep::enabledFor('binaries'));
        self::assertTrue(ResponsiveSleep::enabledFor('nzb-backlog'));
    }

    public function test_slice_length_is_configurable(): void
    {
        config(['nntmux.distributed_control_sleep_slice_seconds' => 15]);
        [$sleeper, $slept] = $this->recordingSleeper();

        $sleeper->sleep('binaries', 40, static fn (): array => ['fresh' => false, 'settings' => []]);

        self::assertSame([15, 15, 10], $slept());
    }

    public function test_release_controls_are_fresh_without_a_releases_run_row(): void
    {
        $monitor = $this->monitorWithSettings([
            ['name' => 'orchestrator_mode', 'value' => 'active'],
            ['name' => 'orchestrator_lease_until', 'value' => (string) (time() + 60)],
            ['name' => 'orchestrator_rel_timer', 'value' => '10'],
        ]);

        $runVar = $monitor->refreshReleaseControlSettings();
        self::assertTrue($runVar['release_controls_fresh']);
        self::assertSame(1, $runVar['settings']['releases_run']);
        self::assertSame(0, $runVar['settings']['exit']);

        $controls = $monitor->readSleepControlSettings(ResponsiveSleep::controlKeys('releases'));
        self::assertTrue($controls['fresh']);

        [$sleeper] = $this->recordingSleeper();
        $total = $sleeper->sleep('releases', 180, static fn (array $keys): array => $monitor->readSleepControlSettings($keys));

        self::assertSame(10, $total);
    }

    public function test_sleep_controls_are_not_fresh_without_the_lease_row(): void
    {
        $monitor = $this->monitorWithSettings([
            ['name' => 'orchestrator_mode', 'value' => 'active'],
            ['name' => 'orchestrator_bins_timer', 'value' => '30'],
        ]);

        $controls = $monitor->readSleepControlSettings(ResponsiveSleep::controlKeys('binaries'));

        self::assertFalse($controls['fresh']);
        self::assertSame(300, ResponsiveSleep::target('binaries', 300, $controls));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{fresh: bool, settings: array<string, mixed>}
     */
    private function controls(array $extra, string $mode = 'active', ?int $leaseUntil = null): array
    {
        return [
            'fresh' => true,
            'settings' => array_replace([
                'orchestrator_mode' => $mode,
                'orchestrator_lease_until' => $leaseUntil ?? time() + 60,
                'exit' => 0,
            ], $extra),
        ];
    }

    /** @return array{ResponsiveSleep, \Closure(): list<int>} */
    private function recordingSleeper(): array
    {
        $slept = [];
        $sleeper = new ResponsiveSleep(static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });

        return [$sleeper, static function () use (&$slept): array {
            return $slept;
        }];
    }

    /** @param list<array{name: string, value: string}> $rows */
    private function monitorWithSettings(array $rows): TmuxMonitorService
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->string('value');
        });
        DB::table('settings')->insert($rows);

        return new TmuxMonitorService;
    }
}
