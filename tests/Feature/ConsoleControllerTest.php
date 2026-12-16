<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\ConsoleController;
use App\Models\Category;
use App\Models\User;
use App\Services\ConsoleService;
use App\Services\GenreService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

class ConsoleControllerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'nntmux.items_per_cover_page' => 50,
            'nntmux.cache_expiry_long' => 5,
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        $this->createSchema();
        $this->seedCategories();
    }

    public function test_show_passes_an_integer_page_to_the_console_service(): void
    {
        // ConsoleController declares strict_types: a raw "2" from the query
        // string used to raise a TypeError on every page after the first.
        Cache::put('genres_'.md5(GenreService::CONSOLE_TYPE.'_1'), new EloquentCollection, 60);

        $consoleService = Mockery::mock(ConsoleService::class);
        $consoleService->shouldReceive('getConsoleOrdering')->once()->andReturn(['posted_desc']);
        $consoleService->shouldReceive('getConsoleRange')
            ->once()
            ->with(2, [Category::GAME_ROOT], 50, 50, '', [])
            ->andReturn(collect());

        $controller = new ConsoleController($consoleService);
        $user = new User;
        $user->categoryexclusions = [];
        $controller->userdata = $user;

        $response = $controller->show(Request::create('/Console', 'GET', ['page' => '2']));

        $this->assertSame(2, $response->getData()['results']->currentPage());
    }

    private function createSchema(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->text('value')->nullable();
        });

        Schema::create('root_categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->integer('status')->default(1);
            $table->boolean('disablepreview')->default(false);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->unsignedInteger('parentid')->nullable();
            $table->integer('status')->default(1);
            $table->text('description')->nullable();
            $table->boolean('disablepreview')->default(false);
            $table->unsignedBigInteger('minsizetoformrelease')->default(0);
            $table->unsignedBigInteger('maxsizetoformrelease')->default(0);
            $table->unsignedInteger('root_categories_id')->nullable();
        });

        Schema::create('content', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->string('url')->nullable();
            $table->text('body')->nullable();
            $table->string('metadescription')->default('');
            $table->string('metakeywords')->default('');
            $table->integer('contenttype')->default(1);
            $table->integer('status')->default(1);
            $table->integer('ordinal')->nullable();
            $table->integer('role')->default(0);
        });
    }

    private function seedCategories(): void
    {
        DB::table('root_categories')->insert([
            'id' => Category::GAME_ROOT,
            'title' => 'Console',
            'status' => 1,
            'disablepreview' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('categories')->insert([
            'id' => Category::GAME_PS4,
            'title' => 'PS4',
            'parentid' => Category::GAME_ROOT,
            'status' => 1,
            'description' => 'Console',
            'disablepreview' => 0,
            'minsizetoformrelease' => 0,
            'maxsizetoformrelease' => 0,
            'root_categories_id' => Category::GAME_ROOT,
        ]);
    }
}
