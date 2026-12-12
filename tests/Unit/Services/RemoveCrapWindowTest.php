<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Facades\Search;
use App\Services\ReleaseRemoverService;
use App\Services\RemoveCrapWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RemoveCrapWindowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.removecrap_full_sweep_minutes' => 60,
        ]);
        Cache::store('array')->flush();
        DB::purge();
        DB::reconnect();

        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid TEXT, searchname TEXT, fromname TEXT, adddate DATETIME)');
        DB::statement('CREATE TABLE binaryblacklist (id INTEGER PRIMARY KEY, regex TEXT, groupname TEXT, msgcol INTEGER, optype INTEGER, status INTEGER)');
        DB::table('binaryblacklist')->insert([
            'id' => 1, 'regex' => 'spam', 'groupname' => 'alt.binaries.*', 'msgcol' => 1, 'optype' => 1, 'status' => 1,
        ]);
        foreach ([1, 2, 3] as $id) {
            $this->addRelease($id);
        }

        Search::shouldReceive('searchReleases')->andReturn([]);
        Carbon::setTestNow(Carbon::parse('2026-12-13 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_regexp_types_check_only_new_releases_between_full_sweeps(): void
    {
        // First pass: no watermark yet, so a full sweep widened by the
        // sweep interval (4 h + 1 h) and no id filter.
        $first = $this->removeCrapPass('blacklist');
        self::assertCount(1, $first);
        self::assertStringContainsString('INTERVAL 5 HOUR', $first[0]);
        self::assertStringNotContainsString('r.id >', $first[0]);

        // A new release arrives: only ids above the previous ceiling are checked.
        $this->addRelease(4);
        Carbon::setTestNow(now()->addMinute());
        $second = $this->removeCrapPass('blacklist');
        self::assertCount(1, $second);
        self::assertStringContainsString('INTERVAL 4 HOUR', $second[0]);
        self::assertStringContainsString('AND r.id > 3', $second[0]);

        // Nothing new: the REGEXP queries are skipped entirely.
        Carbon::setTestNow(now()->addMinute());
        $skipped = $this->removeCrapPass('blacklist');
        self::assertSame([], $skipped);

        // Once the sweep interval has passed, the whole window is re-checked so
        // renames and late release_files are still caught.
        Carbon::setTestNow(now()->addMinutes(60));
        $sweep = $this->removeCrapPass('blacklist');
        self::assertCount(1, $sweep);
        self::assertStringContainsString('INTERVAL 5 HOUR', $sweep[0]);
        self::assertStringNotContainsString('r.id >', $sweep[0]);
    }

    public function test_each_type_keeps_its_own_watermark(): void
    {
        $this->removeCrapPass('blacklist');
        $this->addRelease(4);

        // codec has never run, so its first pass is a full sweep even though
        // blacklist already advanced its watermark.
        $codec = $this->removeCrapPass('codec');
        self::assertCount(1, $codec);
        self::assertStringNotContainsString('r.id >', $codec[0]);
        // The time filter belongs to WHERE; appended after GROUP BY it became
        // a grouping expression and the codec pass had no window at all.
        self::assertMatchesRegularExpression('/adddate > \(NOW\(\) - INTERVAL 5 HOUR\)\s+GROUP BY r\.id$/', trim($codec[0]));
    }

    public function test_without_the_flag_or_when_disabled_the_full_window_runs_every_time(): void
    {
        $this->removeCrapPass('blacklist', incremental: false);
        $plain = $this->removeCrapPass('blacklist', incremental: false);
        self::assertStringContainsString('INTERVAL 4 HOUR', $plain[0]);
        self::assertStringNotContainsString('r.id >', $plain[0]);

        config(['nntmux.removecrap_full_sweep_minutes' => 0]);
        $this->removeCrapPass('blacklist');
        $disabled = $this->removeCrapPass('blacklist');
        self::assertStringContainsString('INTERVAL 4 HOUR', $disabled[0]);
        self::assertStringNotContainsString('r.id >', $disabled[0]);

        // A dry run never uses or moves the watermark.
        config(['nntmux.removecrap_full_sweep_minutes' => 60]);
        $dry = $this->removeCrapPass('blacklist', delete: false);
        self::assertStringContainsString('INTERVAL 4 HOUR', $dry[0]);
        self::assertSame('full', (new RemoveCrapWindow)->plan('blacklist')['mode']);
    }

    public function test_non_regexp_types_are_never_incremental(): void
    {
        $window = new RemoveCrapWindow;
        $this->removeCrapPass('passworded');

        self::assertSame('full', $window->plan('passworded')['mode']);
    }

    /**
     * @return list<string>
     */
    private function removeCrapPass(string $type, bool $incremental = true, bool $delete = true): array
    {
        $service = new class extends ReleaseRemoverService
        {
            /** @var list<string> */
            public array $queries = [];

            protected function checkSelectQuery(): bool
            {
                $this->queries[] = $this->cleanSpaces($this->query);

                return false;
            }
        };

        self::assertTrue($service->removeCrap($delete, '4', $type, '', $incremental));

        return $service->queries;
    }

    private function addRelease(int $id): void
    {
        DB::table('releases')->insert([
            'id' => $id, 'guid' => 'g'.$id, 'searchname' => 'Release.'.$id, 'fromname' => 'poster', 'adddate' => now(),
        ]);
    }
}
