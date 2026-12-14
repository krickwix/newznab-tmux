<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\PipelineSnapshotRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Snapshot v2 (it10) rewrites two terms of capture()'s pipeline statement:
 * the inactive-group branch of the binaries complement now drives from the
 * distinct group ids in collections, and collections_backlog is folded into
 * the `sc` pass. Every gate reads these numbers, so this runs the whole v1
 * and v2 statements over one fixture with active, backfill-only, dormant,
 * empty and missing groups and requires every column to match.
 *
 * Both statements go through the same sqlite substitutions, so a divergence
 * here is in the set algebra, not the dialect.
 */
final class PipelineSnapshotV2QueryTest extends TestCase
{
    private const array AGE_COLUMNS = ['oldest_binary_age', 'oldest_collection_age', 'oldest_release_age', 'oldest_nzb_age'];

    public function test_v2_returns_the_same_row_as_v1_in_both_oldest_binary_age_modes(): void
    {
        $this->seedFixture();

        foreach (['walk', 'legacy'] as $mode) {
            $v1 = $this->pipelineRow(false, $mode);
            $v2 = $this->pipelineRow(true, $mode);

            $this->assertSameRow($v1, $v2, $mode);
        }
    }

    public function test_v2_matches_v1_with_paused_groups_bound(): void
    {
        $this->seedFixture();

        $clause = ' AND LOWER(g.name) NOT IN (?)';
        $v1 = $this->pipelineRow(false, 'walk', $clause, ['alt.lagging']);
        $v2 = $this->pipelineRow(true, 'walk', $clause, ['alt.lagging']);

        $this->assertSameRow($v1, $v2, 'paused');
        self::assertSame(1, $v2['current_groups']);
    }

    public function test_v2_matches_v1_when_no_collection_belongs_to_an_inactive_group(): void
    {
        $this->seedFixture();
        DB::table('collections')->whereIn('groups_id', [3, 99])->delete();

        $this->assertSameRow($this->pipelineRow(false, 'walk'), $this->pipelineRow(true, 'walk'), 'no inactive');
    }

    public function test_the_fixture_exercises_every_term_the_rewrite_touches(): void
    {
        $this->seedFixture();

        // Guards the comparison: collections_backlog counts schedulable rows
        // of every group (1, 2, 6, 7, 8, 10 and 11), while
        // schedulable_collections_backlog keeps only active and backfill
        // groups (1, 2, 6, 7). ready_collections drops the dormant (9) and
        // orphaned (12) filecheck = 3 rows. The dormant group's pending
        // binaries are what the inactive branch has to subtract.
        $row = $this->pipelineRow(true, 'walk');

        self::assertSame(7, $row['collections_backlog']);
        self::assertSame(4, $row['schedulable_collections_backlog']);
        self::assertSame(1, $row['ready_collections']);
        self::assertSame(11, $row['binaries_backlog']);
        self::assertSame(4, $row['schedulable_binaries_backlog']);
        self::assertSame(46, $row['schedulable_parts_backlog']);
        self::assertSame(3, $row['release_total']);
        self::assertSame(2, $row['nzbs_backlog']);
        self::assertSame(0, $row['current_groups']);
        self::assertEqualsWithDelta(3 * 3600, $row['oldest_collection_age'], 5.0);
        self::assertEqualsWithDelta(4 * 3600, $row['oldest_release_age'], 5.0);
    }

    public function test_the_switch_defaults_to_v2_and_false_restores_v1(): void
    {
        $lag = 100;
        $v1 = PipelineSnapshotRepository::pipelineSql('', $lag, false);
        $v2 = PipelineSnapshotRepository::pipelineSql('', $lag, true);
        self::assertNotSame($v1, $v2);

        config(['nntmux.orchestrator.snapshot_v2' => true]);
        self::assertTrue(PipelineSnapshotRepository::snapshotV2());
        self::assertSame($v2, PipelineSnapshotRepository::pipelineSql('', $lag));

        config(['nntmux.orchestrator.snapshot_v2' => false]);
        self::assertSame($v1, PipelineSnapshotRepository::pipelineSql('', $lag));

        // v2 has no second scan of collections for collections_backlog.
        self::assertStringContainsString('(SELECT COUNT(*) FROM collections WHERE', $v1);
        self::assertStringNotContainsString('(SELECT COUNT(*) FROM collections WHERE', $v2);
        self::assertStringContainsString('sc.collections_backlog', $v2);
    }

    /**
     * it13: capture() takes the ordinary oldest collection age from
     * sc.oldest_collection_age when no body-recovery criteria are set. The
     * fixture's oldest schedulable rows sit in a dormant group (20 h) and a
     * missing group (30 h); both must stay out, as in the standalone query.
     */
    public function test_sc_oldest_collection_age_equals_the_standalone_query(): void
    {
        $this->seedFixture();

        $standalone = (int) DB::scalar($this->forSqlite(PipelineSnapshotRepository::OLDEST_ORDINARY_COLLECTION_AGE_SQL));
        self::assertEqualsWithDelta(3 * 3600, $standalone, 5.0);
        foreach ([false, true] as $v2) {
            foreach (['walk', 'legacy'] as $mode) {
                $row = $this->pipelineRow($v2, $mode);
                self::assertEqualsWithDelta($standalone, $row['oldest_collection_age'], 2.0, ($v2 ? 'v2 ' : 'v1 ').$mode);
            }
        }
    }

    public function test_sc_oldest_collection_age_tracks_the_standalone_query_as_rows_move(): void
    {
        $this->seedFixture();
        $at = static fn (int $hours): string => now()->subHours($hours)->format('Y-m-d H:i:s');

        $cases = [
            // an older schedulable row in a backfill-only group now leads
            'backfill group' => fn () => DB::table('collections')->where('id', 6)->update(['dateadded' => $at(7)]),
            // filecheck 3 and 5 rows never count, however old
            'not schedulable' => fn () => DB::table('collections')->whereIn('id', [3, 4])->update(['dateadded' => $at(50)]),
            // the leading row leaves the schedulable set
            'leader done' => fn () => DB::table('collections')->where('id', 6)->update(['filecheck' => 3]),
            // nothing schedulable left in active or backfill groups: both 0
            'empty' => fn () => DB::table('collections')->whereIn('groups_id', [1, 2, 6])->delete(),
        ];
        foreach ($cases as $label => $mutate) {
            $mutate();
            $standalone = (int) DB::scalar($this->forSqlite(PipelineSnapshotRepository::OLDEST_ORDINARY_COLLECTION_AGE_SQL));
            foreach ([false, true] as $v2) {
                self::assertEqualsWithDelta(
                    $standalone,
                    $this->pipelineRow($v2, 'walk')['oldest_collection_age'],
                    2.0,
                    $label.($v2 ? ' v2' : ' v1'),
                );
            }
        }
        self::assertSame(0, $standalone);
    }

    public function test_the_oldest_collection_age_reuse_switch_defaults_on(): void
    {
        self::assertTrue(PipelineSnapshotRepository::reuseOldestCollectionAge());

        config(['nntmux.orchestrator.reuse_oldest_collection_age' => false]);
        self::assertFalse(PipelineSnapshotRepository::reuseOldestCollectionAge());
    }

    /**
     * @param  array<string, int>  $v1
     * @param  array<string, int>  $v2
     */
    private function assertSameRow(array $v1, array $v2, string $label): void
    {
        self::assertSame(array_keys($v1), array_keys($v2), $label);
        foreach ($v1 as $column => $value) {
            if (in_array($column, self::AGE_COLUMNS, true)) {
                // Both statements read the wall clock, a second apart at worst.
                self::assertEqualsWithDelta($value, $v2[$column], 2.0, $label.' '.$column);

                continue;
            }
            self::assertSame($value, $v2[$column], $label.' '.$column);
        }
    }

    /**
     * @param  list<string>  $bindings
     * @return array<string, int>
     */
    private function pipelineRow(bool $v2, string $mode, string $pausedClause = '', array $bindings = []): array
    {
        $sql = PipelineSnapshotRepository::pipelineSql($pausedClause, 100, $v2, $mode);
        $row = DB::selectOne($this->forSqlite($sql), $bindings);
        self::assertNotNull($row);

        return array_map(static fn (mixed $value): int => (int) $value, (array) $row);
    }

    private function forSqlite(string $sql): string
    {
        $sql = str_replace(['STRAIGHT_JOIN ', 'GREATEST(', ' AS SIGNED)'], ['', 'MAX(', ' AS INTEGER)'], $sql);
        $sql = (string) preg_replace('/FORCE INDEX \([a-z0-9_]+\)\s/', '', $sql);

        // TIMESTAMPDIFF(SECOND, <expr>, NOW()) with balanced parentheses in <expr>.
        return (string) preg_replace(
            '/TIMESTAMPDIFF\(SECOND, ((?:[^(),]++|(\((?:[^()]++|(?2))*\)))+), NOW\(\)\)/',
            "(strftime('%s', 'now') - strftime('%s', $1))",
            $sql,
        );
    }

    private function seedFixture(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedTinyInteger('active');
            $table->unsignedTinyInteger('backfill');
            $table->unsignedBigInteger('last_record');
        });
        Schema::create('short_groups', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->unsignedBigInteger('last_record');
        });
        Schema::create('collections', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('groups_id');
            $table->unsignedTinyInteger('filecheck');
            $table->dateTime('dateadded')->nullable();
        });
        Schema::create('binaries', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('collections_id');
            $table->unsignedTinyInteger('partcheck');
            $table->unsignedInteger('currentparts');
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedTinyInteger('nzbstatus');
            $table->dateTime('adddate')->nullable();
        });

        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.active', 'active' => 1, 'backfill' => 0, 'last_record' => 1000],
            ['id' => 2, 'name' => 'alt.backfill', 'active' => 0, 'backfill' => 1, 'last_record' => 1000],
            ['id' => 3, 'name' => 'alt.dormant', 'active' => 0, 'backfill' => 0, 'last_record' => 1000],
            // dormant and holding nothing: what v1 probed ~111k times
            ['id' => 4, 'name' => 'alt.empty.one', 'active' => 0, 'backfill' => 0, 'last_record' => 0],
            ['id' => 5, 'name' => 'alt.empty.two', 'active' => 0, 'backfill' => 0, 'last_record' => 0],
            // active and 500 behind its short_groups row: current_groups false
            ['id' => 6, 'name' => 'alt.lagging', 'active' => 1, 'backfill' => 0, 'last_record' => 500],
        ]);
        DB::table('short_groups')->insert([
            ['name' => 'alt.active', 'last_record' => 1050],
            ['name' => 'alt.lagging', 'last_record' => 1000],
        ]);

        $at = static fn (int $hours): string => now()->subHours($hours)->format('Y-m-d H:i:s');

        DB::table('collections')->insert([
            ['id' => 1, 'groups_id' => 1, 'filecheck' => 0, 'dateadded' => $at(3)],
            ['id' => 2, 'groups_id' => 1, 'filecheck' => 2, 'dateadded' => $at(2)],
            ['id' => 3, 'groups_id' => 1, 'filecheck' => 3, 'dateadded' => $at(4)],
            ['id' => 4, 'groups_id' => 1, 'filecheck' => 5, 'dateadded' => $at(9)],
            ['id' => 6, 'groups_id' => 2, 'filecheck' => 16, 'dateadded' => $at(1)],
            ['id' => 7, 'groups_id' => 6, 'filecheck' => 15, 'dateadded' => null],
            // dormant group: in collections_backlog, nowhere else
            ['id' => 8, 'groups_id' => 3, 'filecheck' => 0, 'dateadded' => $at(20)],
            ['id' => 9, 'groups_id' => 3, 'filecheck' => 3, 'dateadded' => $at(21)],
            ['id' => 10, 'groups_id' => 3, 'filecheck' => 1, 'dateadded' => $at(22)],
            // group 99 does not exist (no foreign key on groups_id)
            ['id' => 11, 'groups_id' => 99, 'filecheck' => 0, 'dateadded' => $at(30)],
            ['id' => 12, 'groups_id' => 99, 'filecheck' => 3, 'dateadded' => $at(31)],
        ]);

        DB::table('binaries')->insert([
            ['id' => 1, 'collections_id' => 1, 'partcheck' => 1, 'currentparts' => 100],
            ['id' => 2, 'collections_id' => 2, 'partcheck' => 0, 'currentparts' => 11],
            ['id' => 3, 'collections_id' => 2, 'partcheck' => 0, 'currentparts' => 12],
            ['id' => 4, 'collections_id' => 6, 'partcheck' => 0, 'currentparts' => 13],
            ['id' => 5, 'collections_id' => 7, 'partcheck' => 0, 'currentparts' => 10],
            ['id' => 6, 'collections_id' => 3, 'partcheck' => 0, 'currentparts' => 300],
            ['id' => 7, 'collections_id' => 4, 'partcheck' => 0, 'currentparts' => 400],
            ['id' => 8, 'collections_id' => 8, 'partcheck' => 0, 'currentparts' => 800],
            ['id' => 9, 'collections_id' => 8, 'partcheck' => 0, 'currentparts' => 801],
            ['id' => 10, 'collections_id' => 10, 'partcheck' => 0, 'currentparts' => 1000],
            ['id' => 11, 'collections_id' => 11, 'partcheck' => 0, 'currentparts' => 1100],
            ['id' => 12, 'collections_id' => 9, 'partcheck' => 0, 'currentparts' => 900],
        ]);

        DB::table('releases')->insert([
            ['id' => 1, 'nzbstatus' => 0, 'adddate' => $at(5)],
            ['id' => 2, 'nzbstatus' => 0, 'adddate' => $at(6)],
            ['id' => 3, 'nzbstatus' => 1, 'adddate' => $at(7)],
        ]);
    }
}
