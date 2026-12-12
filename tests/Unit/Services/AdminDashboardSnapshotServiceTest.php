<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Release;
use App\Services\AdminDashboardSnapshotService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\TestCase;

final class AdminDashboardSnapshotServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge();
        DB::reconnect();

        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, adddate DATETIME NOT NULL)');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_releases_today_counts_the_whole_day_with_a_sargable_range(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 15:30:00'));

        DB::table('releases')->insert([
            ['id' => 1, 'adddate' => '2026-12-12 23:59:59'],
            ['id' => 2, 'adddate' => '2026-12-13 00:00:00'],
            ['id' => 3, 'adddate' => '2026-12-13 12:00:00'],
            ['id' => 4, 'adddate' => '2026-12-13 23:59:59'],
            ['id' => 5, 'adddate' => '2026-12-14 00:00:00'],
        ]);

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $service = (new ReflectionClass(AdminDashboardSnapshotService::class))->newInstanceWithoutConstructor();
        $count = (new ReflectionClass($service))->getMethod('countToday')->invoke($service, Release::query(), 'adddate');

        self::assertSame(3, $count);
        self::assertCount(1, $statements);
        self::assertStringNotContainsString('strftime', $statements[0], 'DATE(adddate) cannot use the adddate index.');
        self::assertStringNotContainsString('date(', $statements[0]);
        self::assertStringContainsString('"adddate" >= ?', $statements[0]);
        self::assertStringContainsString('"adddate" < ?', $statements[0]);
    }

    public function test_dashboard_warmer_runs_every_ten_minutes(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'admin:warm-dashboard'));

        self::assertCount(1, $events);
        self::assertSame('*/10 * * * *', $events->first()->expression);
    }
}
