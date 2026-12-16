<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Releases\ReleaseSearchService;
use App\Services\Search\SearchService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Web search (/search) filters on the search-index path of ReleaseSearchService::search().
 */
final class ReleaseWebSearchFiltersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        // MySQL FIELD(needle, a, b, ...) for ORDER BY FIELD(r.id, ...).
        $pdo = DB::connection()->getPdo();
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('FIELD', static function (mixed $needle, mixed ...$list): int {
                $pos = array_search((string) $needle, array_map('strval', $list), true);

                return $pos === false ? 0 : $pos + 1;
            });
        }

        $this->createSchema();
        $this->seedData();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function the_total_is_not_served_from_a_cache_entry_of_another_filter(): void
    {
        // Same first page (ids 1,2) for two different filters, different totals.
        $search = $this->mockSearch();
        $search->shouldReceive('searchReleasesFiltered')
            ->twice()
            ->andReturn(
                ['ids' => [1, 2], 'total' => 6338, 'fuzzy' => false],
                ['ids' => [1, 2], 'total' => 2, 'fuzzy' => false],
            );

        $unfiltered = $this->service()->search(['searchname' => 'show'], -1, -1, -1, -1, -1, 0, 2, '', -1, [], 'advanced');
        $this->assertSame(6338, $unfiltered[0]->_totalrows);

        $lastTwoDays = $this->service()->search(['searchname' => 'show'], -1, -1, -1, -1, '2', 0, 2, '', -1, [], 'advanced');
        $this->assertSame(2, $lastTwoDays[0]->_totalrows);
    }

    #[Test]
    public function an_unknown_group_matches_nothing_instead_of_dropping_the_filter(): void
    {
        $search = $this->mockSearch();
        $search->shouldReceive('searchReleasesFiltered')->never();

        $results = $this->service()->search(['searchname' => 'show'], 'alt.binaries.nope', -1, -1, -1, -1, 0, 50, '', -1, [], 'advanced');

        $this->assertCount(0, $results);
    }

    #[Test]
    public function a_known_group_and_megabyte_size_bounds_reach_the_index_criteria(): void
    {
        $search = $this->mockSearch();
        $search->shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(function (array $criteria, int $limit, int $offset): bool {
                return $criteria['groups_id'] === 7
                    && $criteria['min_size'] === 500 * 1048576
                    && $criteria['max_size'] === 2000 * 1048576
                    && $limit === 50
                    && $offset === 0;
            })
            ->andReturn(['ids' => [3], 'total' => 1, 'fuzzy' => false]);

        $results = $this->service()->search(
            ['searchname' => 'show'], 'alt.binaries.teevee', -1, -1, -1, -1, 0, 50, '', -1, [], 'advanced', [-1],
            500 * 1048576, 2000 * 1048576
        );

        $this->assertCount(1, $results);
        $this->assertSame(3, (int) $results[0]->id);
    }

    #[Test]
    public function a_blank_group_is_no_filter(): void
    {
        $search = $this->mockSearch();
        $search->shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(fn (array $criteria): bool => $criteria['groups_id'] === null)
            ->andReturn(['ids' => [1], 'total' => 1, 'fuzzy' => false]);

        $results = $this->service()->search(['searchname' => 'show'], '', -1, -1, -1, -1, 0, 50, '', -1, [], 'advanced');

        $this->assertCount(1, $results);
    }

    #[Test]
    public function name_sort_orders_the_candidate_pool_by_searchname_in_sql(): void
    {
        $search = $this->mockSearch();
        $search->shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(function (array $criteria, int $limit, int $offset): bool {
                return $criteria['sort_field'] === 'postdate_ts' && $limit === 2000 && $offset === 0;
            })
            ->andReturn(['ids' => [1, 2, 3], 'total' => 3, 'fuzzy' => false]);

        $results = $this->service()->search(['searchname' => 'show'], -1, -1, -1, -1, -1, 1, 2, 'name_asc', -1, [], 'basic');

        // Alpha, Mango, Zebra sorted by name; offset 1, limit 2 skips Alpha.
        $this->assertSame(['Mango.Show.S01E01', 'Zebra.Show.S01E01'], $results->pluck('searchname')->all());
        $this->assertSame(3, $results[0]->_totalrows);
    }

    private function service(): ReleaseSearchService
    {
        return new class extends ReleaseSearchService
        {
            // The production SELECT uses MySQL-only GROUP_CONCAT(... SEPARATOR); keep the shape, not the joins.
            protected function buildSearchBaseSql(string $whereSql): string
            {
                return 'SELECT r.id, r.searchname, r.postdate, r.size, r.groups_id FROM releases r '.$whereSql;
            }
        };
    }

    private function mockSearch(): MockInterface
    {
        $mock = Mockery::mock(SearchService::class, [$this->app]);
        $mock->shouldReceive('isAvailable')->andReturn(true);
        $this->app->instance(SearchService::class, $mock);

        return $mock;
    }

    private function createSchema(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->text('value')->nullable();
        });

        Schema::create('root_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->integer('status')->default(1);
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->unsignedInteger('root_categories_id')->nullable();
            $table->integer('status')->default(1);
            $table->text('description')->nullable();
        });

        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->boolean('active')->default(true);
        });

        Schema::create('releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('searchname')->default('');
            $table->string('postdate')->nullable();
            $table->unsignedInteger('groups_id')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->integer('passwordstatus')->default(0);
        });
    }

    private function seedData(): void
    {
        DB::table('settings')->insert([
            ['name' => 'showpasswordedrelease', 'value' => '0'],
            ['name' => 'catwebdl', 'value' => '0'],
            ['name' => 'categorizeforeign', 'value' => '0'],
        ]);

        DB::table('usenet_groups')->insert(['id' => 7, 'name' => 'alt.binaries.teevee', 'active' => 1]);

        $now = now()->toDateTimeString();
        DB::table('releases')->insert([
            ['id' => 1, 'searchname' => 'Zebra.Show.S01E01', 'postdate' => $now, 'groups_id' => 7, 'size' => 10],
            ['id' => 2, 'searchname' => 'Alpha.Show.S01E01', 'postdate' => $now, 'groups_id' => 7, 'size' => 20],
            ['id' => 3, 'searchname' => 'Mango.Show.S01E01', 'postdate' => $now, 'groups_id' => 7, 'size' => 30],
        ]);
    }
}
