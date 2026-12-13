<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Releases\ReleaseCandidateGroups;
use App\Services\Runners\ReleasesRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The release lane reads its readiness rows for a cached active/backfill
 * id list instead of scanning usenet_groups every pass. The rows must be
 * exactly those of ReleasesRunner::GROUP_READINESS_SQL.
 */
final class ReleaseCandidateGroupsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.releases_candidate_groups_cache_seconds' => 120,
        ]);
        DB::purge('sqlite');
        Cache::store('array')->flush();
        $this->seedFixture();
    }

    public function test_cached_id_path_returns_the_same_rows_as_the_full_query(): void
    {
        $expected = $this->normalize(DB::select($this->forSqlite(ReleasesRunner::GROUP_READINESS_SQL)));
        self::assertCount(3, $expected);

        self::assertSame($expected, $this->normalize($this->rows()));
        // Second pass reads the ids from the cache and still matches.
        self::assertSame($expected, $this->normalize($this->rows()));
    }

    public function test_cached_path_does_not_scan_usenet_groups_by_flag_and_caches_the_ids(): void
    {
        $this->rows();
        $sql = $this->capture(fn () => $this->rows());

        self::assertCount(1, $sql);
        self::assertStringContainsString('g.id IN (?, ?, ?, ?)', $sql[0]);
        self::assertStringNotContainsString('g.backfill = 1', $sql[0]);
        self::assertSame([1, 2, 3, 4], Cache::store('array')->get(ReleaseCandidateGroups::CACHE_KEY));
    }

    public function test_a_newly_enabled_group_joins_after_the_cache_expires(): void
    {
        $this->rows();
        DB::table('usenet_groups')->where('id', 5)->update(['active' => 1]);

        self::assertSame([1, 2, 3], array_column($this->normalize($this->rows()), 'id'));

        Cache::store('array')->forget(ReleaseCandidateGroups::CACHE_KEY);
        self::assertSame([1, 2, 3, 5], array_column($this->normalize($this->rows()), 'id'));
    }

    public function test_zero_seconds_runs_the_original_statement(): void
    {
        config(['nntmux.releases_candidate_groups_cache_seconds' => 0]);

        $sql = $this->capture(fn () => $this->rows());

        self::assertCount(1, $sql);
        self::assertStringContainsString('(g.active = 1 OR g.backfill = 1)', $sql[0]);
        self::assertNull(Cache::store('array')->get(ReleaseCandidateGroups::CACHE_KEY));
    }

    public function test_an_empty_id_list_falls_back_to_the_original_statement(): void
    {
        DB::table('usenet_groups')->update(['active' => 0, 'backfill' => 0]);

        $sql = $this->capture(fn () => self::assertSame([], $this->rows()));

        self::assertStringContainsString('(g.active = 1 OR g.backfill = 1)', end($sql));
    }

    public function test_a_cache_failure_falls_back_to_the_original_statement(): void
    {
        config(['nntmux.distributed_lock_store' => 'no-such-store']);

        $expected = $this->normalize(DB::select($this->forSqlite(ReleasesRunner::GROUP_READINESS_SQL)));
        self::assertSame($expected, $this->normalize($this->rows()));
    }

    public function test_the_id_statement_replaces_the_group_filter_exactly_once(): void
    {
        $sql = ReleaseCandidateGroups::readinessSqlForGroupIds(3);

        self::assertStringContainsString('WHERE g.id IN (?, ?, ?)', $sql);
        self::assertStringNotContainsString('g.active = 1', $sql);
        self::assertSame(
            str_replace('WHERE (g.active = 1 OR g.backfill = 1)', 'WHERE g.id IN (?, ?, ?)', ReleasesRunner::GROUP_READINESS_SQL),
            $sql,
        );
    }

    #[DataProvider('envCases')]
    public function test_the_cache_seconds_env_parses_tolerantly(?string $env, int $expected): void
    {
        $env === null
            ? putenv('NNTMUX_RELEASES_CANDIDATE_GROUPS_CACHE_SECONDS')
            : putenv('NNTMUX_RELEASES_CANDIDATE_GROUPS_CACHE_SECONDS='.$env);
        try {
            $config = require base_path('config/nntmux.php');
        } finally {
            putenv('NNTMUX_RELEASES_CANDIDATE_GROUPS_CACHE_SECONDS');
        }

        self::assertSame($expected, $config['releases_candidate_groups_cache_seconds']);
    }

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function envCases(): array
    {
        return [
            'unset' => [null, 120],
            'blank' => ['', 120],
            'zero' => ['0', 0],
            'garbage' => ['soon', 120],
            'explicit' => ['300', 300],
            'clamped' => ['99999', 3600],
            'negative' => ['-5', 0],
        ];
    }

    /** @return list<object> */
    private function rows(): array
    {
        // sqlite has no MariaDB interval literal; translate it on the way in.
        return (new class extends ReleaseCandidateGroups
        {
            protected function select(string $sql, array $bindings = []): array
            {
                return DB::select(str_replace('(NOW() - INTERVAL 15 MINUTE)', "datetime('now', '-15 minutes')", $sql), $bindings);
            }
        })->readinessRows();
    }

    /**
     * @param  callable(): mixed  $fn
     * @return list<string>
     */
    private function capture(callable $fn): array
    {
        $sql = [];
        DB::listen(static function ($query) use (&$sql): void {
            if (str_contains($query->sql, 'FROM usenet_groups g')) {
                $sql[] = $query->sql;
            }
        });
        $fn();

        return $sql;
    }

    /**
     * @param  list<object>  $rows
     * @return list<array{id: int, name: string, actionable: int, ready: int}>
     */
    private function normalize(array $rows): array
    {
        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'actionable' => (int) $row->actionable,
            'ready' => (int) $row->ready,
        ], $rows);
    }

    private function forSqlite(string $sql): string
    {
        return str_replace('(NOW() - INTERVAL 15 MINUTE)', "datetime('now', '-15 minutes')", $sql);
    }

    private function seedFixture(): void
    {
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedTinyInteger('active');
            $table->unsignedTinyInteger('backfill');
        });
        Schema::create('collections', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('groups_id');
            $table->unsignedTinyInteger('filecheck');
            $table->dateTime('dateadded')->nullable();
        });
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.ready', 'active' => 1, 'backfill' => 0],
            ['id' => 2, 'name' => 'alt.stale', 'active' => 1, 'backfill' => 0],
            ['id' => 3, 'name' => 'alt.backfill-only', 'active' => 0, 'backfill' => 1],
            ['id' => 4, 'name' => 'alt.no-collections', 'active' => 1, 'backfill' => 0],
            ['id' => 5, 'name' => 'alt.disabled', 'active' => 0, 'backfill' => 0],
        ]);
        $stale = now()->subHours(6)->format('Y-m-d H:i:s');
        DB::table('collections')->insert([
            ['id' => 1, 'groups_id' => 1, 'filecheck' => 3, 'dateadded' => $stale],
            ['id' => 2, 'groups_id' => 2, 'filecheck' => 0, 'dateadded' => $stale],
            ['id' => 3, 'groups_id' => 3, 'filecheck' => 2, 'dateadded' => $stale],
            ['id' => 4, 'groups_id' => 5, 'filecheck' => 3, 'dateadded' => $stale],
        ]);
    }
}
