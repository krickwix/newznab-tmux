<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Models\Category;
use App\Models\Video;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VideoSeriesListTest extends TestCase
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

        $this->createSchema();
        $this->seedShows();
    }

    public function test_title_search_falls_back_to_sql_when_the_search_index_has_no_hit(): void
    {
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchTvShows')->once()->with('Suzh', 800)->andReturn(['id' => [], 'data' => []]);

        $list = Video::getSeriesList(1, '', 'Suzh');

        $this->assertSame(['Suzhal - The Vortex'], array_column($list, 'title'));
    }

    public function test_title_search_uses_search_index_hits_when_present(): void
    {
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchTvShows')->once()->andReturn(['id' => [2], 'data' => []]);

        $list = Video::getSeriesList(1, '', 'anything');

        $this->assertSame(['Heroes'], array_column($list, 'title'));
    }

    public function test_title_search_uses_sql_when_search_is_unavailable(): void
    {
        Search::shouldReceive('isAvailable')->andReturn(false);
        Search::shouldReceive('searchTvShows')->never();

        $list = Video::getSeriesList(1, '', 'Heroes');

        $this->assertSame(['Heroes'], array_column($list, 'title'));
    }

    private function createSchema(): void
    {
        Schema::create('videos', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->tinyInteger('type')->default(0);
            $table->string('title');
            $table->unsignedInteger('countries_id')->nullable();
        });

        Schema::create('tv_info', function (Blueprint $table): void {
            $table->unsignedInteger('videos_id')->primary();
            $table->text('summary')->nullable();
            $table->string('publisher')->nullable();
        });

        Schema::create('tv_episodes', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('videos_id');
            $table->string('title')->default('');
            $table->date('firstaired')->nullable();
        });

        Schema::create('user_series', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('videos_id');
        });

        Schema::create('releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('videos_id')->default(0);
            $table->integer('categories_id')->default(0);
        });
    }

    private function seedShows(): void
    {
        foreach ([1 => 'Suzhal - The Vortex', 2 => 'Heroes'] as $id => $title) {
            DB::table('videos')->insert(['id' => $id, 'type' => 0, 'title' => $title]);
            DB::table('tv_info')->insert(['videos_id' => $id, 'publisher' => 'Net']);
            DB::table('tv_episodes')->insert(['videos_id' => $id, 'title' => 'Pilot', 'firstaired' => '2020-01-01']);
            DB::table('releases')->insert(['videos_id' => $id, 'categories_id' => Category::TV_HD]);
        }
    }
}
