<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SecondarySearchIndex;
use App\Facades\Search;
use App\Support\SearchIndexSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Metadata services write through the query builder, which fires no model
 * events, so they push rows to the search engine through SearchIndexSync.
 */
final class MetadataSearchIndexSyncTest extends TestCase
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

        // Resolving artisan commands constructs services that read settings.
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->text('value')->nullable();
        });

        Schema::create('movieinfo', function (Blueprint $table): void {
            $table->id();
            $table->string('imdbid')->unique();
            $table->unsignedInteger('tmdbid')->default(0);
            $table->unsignedInteger('traktid')->default(0);
            $table->string('title')->default('');
            $table->string('year', 4)->default('');
            $table->string('genre', 64)->default('');
            $table->text('actors')->default('');
            $table->string('director', 64)->default('');
            $table->string('rating', 4)->default('');
            $table->string('plot')->default('');
            $table->timestamps();
        });
        Schema::create('anidb_titles', function (Blueprint $table): void {
            $table->unsignedInteger('anidbid');
            $table->string('type', 25);
            $table->string('lang', 25);
            $table->string('title');
        });
        Schema::create('anidb_info', function (Blueprint $table): void {
            $table->unsignedInteger('anidbid')->primary();
            $table->unsignedInteger('anilist_id')->nullable();
            $table->unsignedInteger('mal_id')->nullable();
            $table->string('media_type')->nullable();
            $table->string('status')->nullable();
        });
        Schema::create('steam_apps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('appid');
            $table->string('name');
        });
    }

    #[Test]
    public function secondary_sync_reloads_the_row_through_the_driver(): void
    {
        Search::shouldReceive('updateSecondary')->once()->with(SecondarySearchIndex::Music, 42);

        SearchIndexSync::secondary(SecondarySearchIndex::Music, 42);
    }

    #[Test]
    public function secondary_sync_ignores_non_positive_ids(): void
    {
        Search::shouldReceive('updateSecondary')->never();

        SearchIndexSync::secondary(SecondarySearchIndex::Books, 0);
        SearchIndexSync::secondary(SecondarySearchIndex::Books, -2);
    }

    #[Test]
    public function sync_failures_never_reach_the_metadata_write_path(): void
    {
        Search::shouldReceive('updateSecondary')->once()->andThrow(new RuntimeException('manticore down'));
        Search::shouldReceive('updateMovie')->once()->andThrow(new RuntimeException('manticore down'));

        SearchIndexSync::secondary(SecondarySearchIndex::Games, 7);
        SearchIndexSync::movie(9);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function movie_sync_resolves_the_row_id_from_the_imdb_id(): void
    {
        DB::table('movieinfo')->insert(['imdbid' => '0111161', 'title' => 'Shawshank']);
        DB::table('movieinfo')->insert(['imdbid' => '0133093', 'title' => 'The Matrix']);

        Search::shouldReceive('updateMovie')->once()->with(2);

        SearchIndexSync::movieByImdbId('0133093');
        SearchIndexSync::movieByImdbId('9999999');
    }

    #[Test]
    public function anime_sync_indexes_every_title_with_its_info_fields(): void
    {
        DB::table('anidb_info')->insert(['anidbid' => 5, 'anilist_id' => 50, 'mal_id' => 500, 'media_type' => 'TV', 'status' => 'FINISHED']);
        DB::table('anidb_titles')->insert([
            ['anidbid' => 5, 'type' => 'main', 'lang' => 'x-jat', 'title' => 'Shingeki no Kyojin'],
            ['anidbid' => 5, 'type' => 'official', 'lang' => 'en', 'title' => 'Attack on Titan'],
            ['anidbid' => 6, 'type' => 'main', 'lang' => 'x-jat', 'title' => 'Other'],
        ]);

        $indexed = [];
        Search::shouldReceive('insertSecondary')->twice()
            ->withArgs(function (SecondarySearchIndex $index, int $id, array $doc) use (&$indexed): bool {
                $indexed[$id] = $doc;

                return $index === SecondarySearchIndex::Anime;
            });

        SearchIndexSync::animeTitles(5);

        $expectedId = SecondarySearchIndex::animeTitleDocumentId(5, 'official', 'en', 'Attack on Titan');
        $this->assertArrayHasKey($expectedId, $indexed);
        $this->assertSame('Attack on Titan', $indexed[$expectedId]['title']);
        $this->assertSame(50, $indexed[$expectedId]['anilist_id']);
        $this->assertSame('FINISHED', $indexed[$expectedId]['status']);
    }

    #[Test]
    public function steam_sync_bulk_indexes_inserted_apps_by_row_id(): void
    {
        DB::table('steam_apps')->insert([
            ['appid' => 440, 'name' => 'Team Fortress 2'],
            ['appid' => 570, 'name' => 'Dota 2'],
        ]);

        Search::shouldReceive('bulkInsertSecondary')->once()->with(
            SecondarySearchIndex::Steam,
            [
                ['id' => 1, 'name' => 'Team Fortress 2', 'appid' => 440],
                ['id' => 2, 'name' => 'Dota 2', 'appid' => 570],
            ]
        )->andReturn(['success' => 2, 'errors' => 0]);

        SearchIndexSync::steamApps([440, 570]);
    }

    #[Test]
    public function populate_movies_backfills_every_row_in_batches(): void
    {
        $this->seedMovies(3);

        Search::shouldReceive('truncateIndex')->once()->with(['movies_rt']);
        $batches = [];
        Search::shouldReceive('bulkInsertMovies')->twice()
            ->andReturnUsing(function (array $docs) use (&$batches): array {
                $batches[] = array_column($docs, 'id');

                return ['success' => count($docs), 'errors' => 0];
            });

        $this->artisan('nntmux:populate', ['--manticore' => true, '--movies' => true, '--batch-size' => 2])
            ->assertExitCode(0);

        $this->assertSame([[1, 2], [3]], $batches);
    }

    #[Test]
    public function populate_fails_when_the_engine_rejects_a_batch(): void
    {
        $this->seedMovies(2);

        Search::shouldReceive('truncateIndex')->once();
        Search::shouldReceive('bulkInsertMovies')->once()->andReturn(['success' => 0, 'errors' => 2]);

        $this->artisan('nntmux:populate', ['--manticore' => true, '--movies' => true])
            ->expectsOutputToContain("2 documents were not written to 'movies_rt'")
            ->assertExitCode(1);
    }

    private function seedMovies(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::table('movieinfo')->insert(['imdbid' => sprintf('%07d', $i), 'title' => "Movie {$i}", 'year' => '2001']);
        }
    }
}
