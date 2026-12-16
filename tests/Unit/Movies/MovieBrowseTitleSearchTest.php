<?php

declare(strict_types=1);

namespace Tests\Unit\Movies;

use App\Facades\Search;
use App\Services\MovieBrowseService;
use App\Services\Releases\ReleaseBrowseService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class MovieBrowseTitleSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        Cache::flush();
        DB::purge();
        DB::reconnect();

        $browse = $this->createStub(ReleaseBrowseService::class);
        $browse->method('showPasswords')->willReturn('<= 0');
        $this->app->instance(ReleaseBrowseService::class, $browse);
    }

    #[Test]
    public function index_hits_restrict_movies_to_their_imdbids_and_skip_like_filters(): void
    {
        $this->withRequest(['title' => 'matrix']);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchMoviesByFields')
            ->once()
            ->with(['title' => 'matrix'], 8000)
            ->andReturn(['imdbids' => ['0133093', '0234215'], 'movieinfo_ids' => [1, 2], 'data' => []]);

        [$clause, $skip] = $this->service()->resolve();

        self::assertSame(" AND m.imdbid IN ('0133093','0234215') ", $clause);
        self::assertSame(['title', 'director', 'actors', 'genre'], $skip);
    }

    #[Test]
    public function empty_index_falls_back_to_like_filters_instead_of_no_results(): void
    {
        $this->withRequest(['title' => 'matrix']);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchMoviesByFields')
            ->once()
            ->andReturn(['imdbids' => [], 'movieinfo_ids' => [], 'data' => []]);

        $service = $this->service();
        [$clause, $skip] = $service->resolve();

        self::assertSame('', $clause);
        self::assertSame([], $skip);
        self::assertStringContainsString("m.title LIKE '%matrix%'", $service->browseBy($skip));
    }

    #[Test]
    public function index_error_falls_back_to_like_filters(): void
    {
        $this->withRequest(['title' => 'matrix']);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchMoviesByFields')->andThrow(new \RuntimeException('connection refused'));

        self::assertSame(['', []], $this->service()->resolve());
    }

    #[Test]
    public function unavailable_index_is_not_queried(): void
    {
        $this->withRequest(['title' => 'matrix']);
        Search::shouldReceive('isAvailable')->andReturn(false);
        Search::shouldReceive('searchMoviesByFields')->never();

        self::assertSame(['', []], $this->service()->resolve());
    }

    #[Test]
    public function no_text_filters_skip_the_index(): void
    {
        $this->withRequest(['title' => '  ', 'year' => '1999']);
        Search::shouldReceive('isAvailable')->never();
        Search::shouldReceive('searchMoviesByFields')->never();

        self::assertSame(['', []], $this->service()->resolve());
    }

    #[Test]
    public function movie_range_title_search_matches_movieinfo_when_index_is_empty(): void
    {
        DB::statement('CREATE TABLE movieinfo (id INTEGER PRIMARY KEY, imdbid TEXT, tmdbid INTEGER, traktid INTEGER, title TEXT, year TEXT, rating TEXT, plot TEXT, genre TEXT, director TEXT, actors TEXT, cover INTEGER)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, imdbid TEXT, guid TEXT, searchname TEXT, size INTEGER, postdate DATETIME, adddate DATETIME, haspreview INTEGER, passwordstatus INTEGER, categories_id INTEGER)');
        DB::table('movieinfo')->insert([
            ['id' => 1, 'imdbid' => '0133093', 'title' => 'The Matrix', 'year' => '1999'],
            ['id' => 2, 'imdbid' => '0076759', 'title' => 'Star Wars', 'year' => '1977'],
        ]);
        DB::table('releases')->insert([
            ['id' => 1, 'imdbid' => '0133093', 'guid' => 'a', 'searchname' => 'The.Matrix.1999', 'postdate' => '2026-12-01 00:00:00', 'passwordstatus' => 0, 'categories_id' => 2040],
            ['id' => 2, 'imdbid' => '0076759', 'guid' => 'b', 'searchname' => 'Star.Wars.1977', 'postdate' => '2026-12-02 00:00:00', 'passwordstatus' => 0, 'categories_id' => 2040],
        ]);

        $this->withRequest(['title' => 'matrix']);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchMoviesByFields')
            ->andReturn(['imdbids' => [], 'movieinfo_ids' => [], 'data' => []]);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        try {
            $movies = app(MovieBrowseService::class)->getMovieRange(1, [], 0, 24, '');
        } catch (QueryException $e) {
            // SQLite rejects the MySQL-only parenthesised UNION ALL of step 3;
            // steps 1 and 2 are what this test checks.
            $movies = null;
        }

        $count = collect($queries)->first(static fn (string $sql): bool => str_starts_with($sql, 'SELECT COUNT(DISTINCT m.imdbid)'));
        self::assertNotNull($count, 'the title search returned before counting movies');
        self::assertStringContainsString("m.title LIKE '%matrix%'", $count);

        $list = collect($queries)->first(static fn (string $sql): bool => str_starts_with($sql, 'SELECT m.imdbid, m.tmdbid'));
        self::assertNotNull($list, 'no movie matched the title through the DB fallback');
        self::assertStringContainsString("m.title LIKE '%matrix%'", $list);

        if ($movies !== null) {
            self::assertSame(['0133093'], $movies->pluck('imdbid')->all());
        }
    }

    /**
     * @param  array<string, string>  $query
     */
    private function withRequest(array $query): void
    {
        $this->app->instance('request', Request::create('/Movies', 'GET', $query));
    }

    private function service(): object
    {
        return new class extends MovieBrowseService
        {
            /**
             * @return array{0: string, 1: list<string>}
             */
            public function resolve(): array
            {
                return $this->resolveIndexedFieldFilter();
            }

            /**
             * @param  array<int, string>  $skip
             */
            public function browseBy(array $skip): string
            {
                return $this->getBrowseBy($skip);
            }
        };
    }
}
