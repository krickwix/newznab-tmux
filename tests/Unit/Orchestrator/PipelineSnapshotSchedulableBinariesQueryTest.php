<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\PipelineSnapshotRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * capture()'s `sb` term stopped walking binaries -> collections -> groups for
 * every pending binary and now derives the same three numbers from the cheap
 * complement plus ordered probes. The orchestrator gates backfill admission on
 * those numbers, so this runs the new term beside the join form it replaced
 * over the same fixture rows.
 *
 * Both statements are translated to sqlite with the same substitutions, so a
 * divergence here is a divergence in the set algebra, not in the dialect.
 */
final class PipelineSnapshotSchedulableBinariesQueryTest extends TestCase
{
    /**
     * The `sb` derived table in production before the rewrite. Do not "fix"
     * it: it is the reference the new term is measured against.
     */
    private const string LEGACY_SQL = '(SELECT COUNT(*) AS schedulable_binaries_backlog,
                    COALESCE(SUM(b.currentparts), 0) AS schedulable_parts_backlog,
                    COALESCE(TIMESTAMPDIFF(SECOND, MIN(c.dateadded), NOW()), 0) AS oldest_binary_age
                FROM binaries b INNER JOIN collections c ON c.id = b.collections_id INNER JOIN usenet_groups g ON g.id = c.groups_id
                WHERE b.partcheck = 0 AND c.filecheck IN (0, 1, 2, 15, 16) AND (g.active = 1 OR g.backfill = 1)) AS sb';

    public function test_the_complement_form_matches_the_join_form_on_count_parts_and_oldest_age(): void
    {
        $this->seedFixture();

        $legacy = $this->sbRow(self::LEGACY_SQL);
        foreach ([false, true] as $v2) {
            foreach (['walk', 'legacy'] as $mode) {
                $this->assertMatchesJoinForm($legacy, $this->sbRow($this->currentSql($mode, $v2)));
            }
        }
    }

    /**
     * @param  array<string, int>  $legacy
     * @param  array<string, int>  $current
     */
    private function assertMatchesJoinForm(array $legacy, array $current): void
    {
        self::assertSame(
            $legacy['schedulable_binaries_backlog'],
            $current['schedulable_binaries_backlog'],
        );
        self::assertSame(
            $legacy['schedulable_parts_backlog'],
            $current['schedulable_parts_backlog'],
        );
        // Both terms read the wall clock, a second apart at worst.
        self::assertEqualsWithDelta(
            $legacy['oldest_binary_age'],
            $current['oldest_binary_age'],
            2.0,
        );
    }

    public function test_the_fixture_exercises_every_exclusion_the_complement_has_to_subtract(): void
    {
        $this->seedFixture();

        // Guards the comparison above: if the fixture only held schedulable
        // rows, the complement would be trivially right. binaries_backlog
        // counts every pending binary including the orphaned one, because it
        // never carried a group filter; schedulable excludes it.
        self::assertSame([
            'schedulable_binaries_backlog' => 4,
            'schedulable_parts_backlog' => 46,
            'binaries_backlog' => 8,
        ], array_intersect_key(
            $this->sbRow($this->currentSql()),
            array_flip(['schedulable_binaries_backlog', 'schedulable_parts_backlog', 'binaries_backlog']),
        ));
    }

    public function test_walk_mode_is_one_pinned_walk_without_a_semi_join_or_partition_lattice(): void
    {
        $sql = $this->currentSql('walk');

        // The 2026-11-29 incident: a per-(group, filecheck) ordered probe
        // using EXISTS wedged the statement for 3,801 s with no captured
        // plan. The term is now one global walk of ix_collection_dateadded,
        // which keeps the linear bound of the single-pass MIN it replaced
        // (2.09 s on live) at 3.1 ms. A shape assertion because the forms
        // return identical values, so no value test can catch a regression
        // to either dangerous construct.
        $oba = substr($sql, (int) strpos($sql, 'AS xb'));

        self::assertStringContainsString(
            'FORCE INDEX (ix_collection_dateadded)',
            $oba,
            'The walk must be pinned to the dateadded index so the driving order cannot change.'
        );
        self::assertStringNotContainsString(
            'EXISTS',
            $oba,
            'EXISTS is planned as a materialized semi-join over every pending binary (1.81 s on live).'
        );
        self::assertStringNotContainsString(
            'UNION ALL SELECT 15',
            $oba,
            'The (group, stage) lattice the old probe iterated must stay gone.'
        );
        self::assertStringContainsString(
            'c.dateadded IS NOT NULL',
            $oba,
            'Ascending order puts NULLs first; MIN() used to skip them.'
        );
        self::assertStringContainsString('ORDER BY c.dateadded LIMIT 1', $oba);
    }

    public function test_legacy_mode_is_the_single_pass_join_not_a_per_partition_probe(): void
    {
        $sql = $this->currentSql('legacy');

        // The rollback target for the walk. The 2026-11-29 incident: the
        // ordered-probe form of this term wedged the statement for 3,801 s and
        // took the orchestrator's lease with it, mechanism unknown. Legacy
        // must stay the single-pass MIN over the join, linear in the pending
        // set, with neither the ordered probe nor its (group, stage) lattice.
        self::assertStringNotContainsString(
            'ORDER BY c.dateadded LIMIT 1',
            $sql,
            'The per-partition ordered probe is what wedged capture() on 2026-11-29.'
        );
        self::assertStringNotContainsString(
            'UNION ALL SELECT 15',
            $sql,
            'The (group, stage) lattice the probe iterated must be gone with it.'
        );
        self::assertStringNotContainsString('FORCE INDEX', substr($sql, (int) strpos($sql, 'AS xb')));
        self::assertStringContainsString(
            'COALESCE(TIMESTAMPDIFF(SECOND, MIN(c.dateadded), NOW()), 0) AS oldest_binary_age',
            $sql,
            'oldest_binary_age must stay the single-pass MIN over the join.'
        );
    }

    public function test_the_inactive_group_branch_pins_collections_to_the_stage0_index_in_both_modes(): void
    {
        // Unpinned, this branch flipped to a range + flat BNL plan on
        // ix_collections_filecheck_filesize_groups and was killed at the 20 s
        // statement timeout on ~9% of v319 cycles; every completed run used a
        // ref probe on ix_collections_release_stage0.
        foreach (['walk', 'legacy'] as $mode) {
            $sql = $this->currentSql($mode, v2: false);
            $branch = substr($sql, (int) strpos($sql, 'FROM usenet_groups g'));
            $branch = substr($branch, 0, (int) strpos($branch, 'UNION ALL'));

            self::assertStringContainsString(
                'INNER JOIN collections c FORCE INDEX (ix_collections_release_stage0) ON c.groups_id = g.id',
                $branch,
                $mode,
            );
            self::assertStringContainsString('WHERE g.active <> 1 AND g.backfill <> 1', $branch, $mode);
            self::assertSame(1, substr_count($sql, 'ix_collections_release_stage0'), $mode);
        }
    }

    public function test_v2_drives_the_inactive_group_branch_from_the_group_ids_that_hold_collections(): void
    {
        // v1 probed collections once for each of the ~111k inactive groups
        // and found nothing (202 ms). v2 starts from the distinct group ids
        // in collections, as the orphan branch does, keeping the stage0 pin.
        foreach (['walk', 'legacy'] as $mode) {
            $sql = $this->currentSql($mode, v2: true);
            $start = (int) strpos($sql, 'WHERE g.active <> 1 AND g.backfill <> 1');
            $branch = substr($sql, (int) strrpos(substr($sql, 0, $start), 'SELECT STRAIGHT_JOIN'));
            $branch = substr($branch, 0, (int) strpos($branch, 'UNION ALL'));

            self::assertStringContainsString('FROM (SELECT dg.groups_id FROM (SELECT DISTINCT groups_id FROM collections) dg', $branch, $mode);
            self::assertStringContainsString('INNER JOIN usenet_groups g ON g.id = dg.groups_id', $branch, $mode);
            self::assertStringContainsString(
                'INNER JOIN collections c FORCE INDEX (ix_collections_release_stage0) ON c.groups_id = ig.groups_id',
                $branch,
                $mode,
            );
            self::assertStringNotContainsString('FROM usenet_groups g', $sql, $mode);
            self::assertSame(1, substr_count($sql, 'ix_collections_release_stage0'), $mode);
        }
    }

    public function test_the_mode_switch_defaults_to_walk_and_only_an_exact_legacy_selects_legacy(): void
    {
        $walk = $this->currentSql('walk');
        $legacy = $this->currentSql('legacy');
        self::assertNotSame($walk, $legacy);

        self::assertSame($walk, PipelineSnapshotRepository::schedulableBinariesSql(''));
        self::assertSame($walk, PipelineSnapshotRepository::schedulableBinariesSql('legacyy'));
        self::assertSame($legacy, PipelineSnapshotRepository::schedulableBinariesSql(' LEGACY '));

        config(['nntmux.orchestrator.oldest_binary_age_mode' => 'legacy']);
        self::assertSame($legacy, PipelineSnapshotRepository::schedulableBinariesSql());
        config(['nntmux.orchestrator.oldest_binary_age_mode' => 'walk']);
        self::assertSame($walk, PipelineSnapshotRepository::schedulableBinariesSql());
    }

    public function test_a_collection_whose_group_row_is_gone_is_not_counted_as_schedulable(): void
    {
        $this->seedFixture();

        // Without the orphan branch of the complement this reads 5 and 946:
        // the row matches neither the filecheck exclusion nor the
        // inactive-group exclusion, so it survives the subtraction while the
        // join form it replaced dropped it.
        $row = $this->sbRow($this->currentSql());

        self::assertSame(4, $row['schedulable_binaries_backlog']);
        self::assertSame(46, $row['schedulable_parts_backlog']);
    }

    public function test_binaries_backlog_is_the_same_count_the_separate_scalar_subquery_used_to_issue(): void
    {
        $this->seedFixture();

        self::assertSame(
            (int) DB::scalar('SELECT COUNT(*) FROM binaries WHERE partcheck = 0'),
            $this->sbRow($this->currentSql())['binaries_backlog'],
        );
    }

    public function test_oldest_binary_age_ignores_collections_whose_binaries_are_all_checked(): void
    {
        $this->seedFixture();

        // Collection 1 is the oldest schedulable collection in the fixture but
        // every binary on it is checked, so it must not set the age. Collection
        // 2 is two hours old and still pending, and does.
        foreach (['walk', 'legacy'] as $mode) {
            self::assertEqualsWithDelta(7_200, $this->sbRow($this->currentSql($mode))['oldest_binary_age'], 5.0, $mode);
        }
    }

    private function currentSql(string $mode = 'walk', ?bool $v2 = null): string
    {
        return PipelineSnapshotRepository::schedulableBinariesSql($mode, $v2);
    }

    /** @return array<string, int> */
    private function sbRow(string $sb): array
    {
        $row = DB::selectOne('SELECT sb.* FROM '.$this->forSqlite($sb));
        self::assertNotNull($row);

        return array_map(static fn (mixed $value): int => (int) $value, (array) $row);
    }

    private function forSqlite(string $sql): string
    {
        return str_replace(
            [
                'STRAIGHT_JOIN ',
                'FORCE INDEX (ix_collection_dateadded)',
                'FORCE INDEX (ix_collections_release_stage0)',
                'TIMESTAMPDIFF(SECOND, (SELECT c.dateadded',
                'LIMIT 1), NOW())',
                'GREATEST(',
                'CAST(ab.pending AS SIGNED)',
                'CAST(xb.pending AS SIGNED)',
                'CAST(ab.parts AS SIGNED)',
                'CAST(xb.parts AS SIGNED)',
                'COALESCE(TIMESTAMPDIFF(SECOND, MIN(p.dateadded), NOW()), 0)',
                'COALESCE(TIMESTAMPDIFF(SECOND, MIN(c.dateadded), NOW()), 0)',
            ],
            [
                '',
                '',
                '',
                "strftime('%s', 'now') - strftime('%s', (SELECT c.dateadded",
                'LIMIT 1))',
                'MAX(',
                'ab.pending',
                'xb.pending',
                'ab.parts',
                'xb.parts',
                "COALESCE(strftime('%s', 'now') - strftime('%s', MIN(p.dateadded)), 0)",
                "COALESCE(strftime('%s', 'now') - strftime('%s', MIN(c.dateadded)), 0)",
            ],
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

        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.active', 'active' => 1, 'backfill' => 0],
            ['id' => 2, 'name' => 'alt.backfill', 'active' => 0, 'backfill' => 1],
            ['id' => 3, 'name' => 'alt.dormant', 'active' => 0, 'backfill' => 0],
        ]);

        $old = now()->subHours(9)->format('Y-m-d H:i:s');
        $mid = now()->subHours(2)->format('Y-m-d H:i:s');
        $new = now()->subMinutes(10)->format('Y-m-d H:i:s');

        DB::table('collections')->insert([
            // schedulable, but nothing pending on it -- must not set the age
            ['id' => 1, 'groups_id' => 1, 'filecheck' => 0, 'dateadded' => $old],
            // schedulable and pending: this is the oldest pending collection
            ['id' => 2, 'groups_id' => 1, 'filecheck' => 2, 'dateadded' => $mid],
            // schedulable and pending on a backfill-only group
            ['id' => 3, 'groups_id' => 2, 'filecheck' => 16, 'dateadded' => $new],
            // excluded by filecheck
            ['id' => 4, 'groups_id' => 1, 'filecheck' => 3, 'dateadded' => $old],
            ['id' => 5, 'groups_id' => 1, 'filecheck' => 5, 'dateadded' => $old],
            // excluded by group: schedulable filecheck, dormant group
            ['id' => 6, 'groups_id' => 3, 'filecheck' => 0, 'dateadded' => $old],
            // a NULL dateadded must not blank out its (group, filecheck) probe
            ['id' => 7, 'groups_id' => 1, 'filecheck' => 2, 'dateadded' => null],
            // orphaned: there is no foreign key on collections.groups_id, and
            // group 99 does not exist. The join form excluded it, so the
            // complement has to exclude it too or it counts as schedulable.
            ['id' => 8, 'groups_id' => 99, 'filecheck' => 0, 'dateadded' => $mid],
        ]);

        DB::table('binaries')->insert([
            ['id' => 1, 'collections_id' => 1, 'partcheck' => 1, 'currentparts' => 100],
            ['id' => 2, 'collections_id' => 2, 'partcheck' => 0, 'currentparts' => 11],
            ['id' => 3, 'collections_id' => 2, 'partcheck' => 0, 'currentparts' => 12],
            ['id' => 4, 'collections_id' => 3, 'partcheck' => 0, 'currentparts' => 13],
            ['id' => 5, 'collections_id' => 4, 'partcheck' => 0, 'currentparts' => 500],
            ['id' => 6, 'collections_id' => 5, 'partcheck' => 0, 'currentparts' => 600],
            ['id' => 7, 'collections_id' => 6, 'partcheck' => 0, 'currentparts' => 700],
            ['id' => 8, 'collections_id' => 7, 'partcheck' => 0, 'currentparts' => 10],
            ['id' => 9, 'collections_id' => 8, 'partcheck' => 0, 'currentparts' => 900],
        ]);
    }
}
