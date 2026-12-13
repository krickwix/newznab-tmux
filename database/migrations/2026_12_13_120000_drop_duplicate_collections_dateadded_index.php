<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * collections carries two identical secondary indexes on (dateadded):
 * ix_collection_dateadded (schema dump) and collections_dateadded_idx (added
 * by 2025_08_14_000001). The table sees ~22M inserts and ~22M deletes a day,
 * so the duplicate is a second B-tree maintained on every write for nothing;
 * the planner just picks either one.
 *
 * ix_collection_dateadded is the one kept: the oldest-binary-age snapshot
 * rewrite (audit F2) names it in FORCE INDEX. The duplicate is dropped only
 * when the keeper exists and both are exactly (dateadded), so a schema that
 * differs from live is left alone.
 *
 * releases.ix_releases_adddate_only is NOT touched: ix_releases_adddate is
 * (adddate, categories_id), so the "_only" index is a prefix, not a duplicate.
 */
return new class extends Migration
{
    private const TABLE = 'collections';

    private const DUPLICATE = 'collections_dateadded_idx';

    private const KEEP = 'ix_collection_dateadded';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)
            || $this->indexColumns(self::DUPLICATE) !== ['dateadded']
            || $this->indexColumns(self::KEEP) !== ['dateadded']
        ) {
            return;
        }

        if ($this->isMysql()) {
            // Dropping a secondary index is an in-place metadata change in InnoDB.
            DB::statement('ALTER TABLE `'.self::TABLE.'` DROP INDEX `'.self::DUPLICATE.'`, ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropIndex(self::DUPLICATE);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->indexColumns(self::DUPLICATE) !== []) {
            return;
        }

        if ($this->isMysql()) {
            DB::statement('ALTER TABLE `'.self::TABLE.'` ADD INDEX `'.self::DUPLICATE.'` (`dateadded`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(['dateadded'], self::DUPLICATE);
        });
    }

    private function isMysql(): bool
    {
        return \in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Columns of the named index in key order, or [] when it does not exist.
     *
     * @return list<string>
     */
    private function indexColumns(string $index): array
    {
        if (DB::getDriverName() === 'sqlite') {
            $exists = DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?",
                [self::TABLE, $index],
            ) !== [];

            if (! $exists) {
                return [];
            }

            $rows = DB::select('PRAGMA index_info("'.str_replace('"', '""', $index).'")');
            usort($rows, static fn (object $a, object $b): int => $a->seqno <=> $b->seqno);

            return array_map(static fn (object $row): string => (string) $row->name, $rows);
        }

        $rows = DB::select('SHOW INDEX FROM `'.self::TABLE.'` WHERE Key_name = ?', [$index]);
        usort($rows, static fn (object $a, object $b): int => (int) $a->Seq_in_index <=> (int) $b->Seq_in_index);

        return array_map(static fn (object $row): string => (string) $row->Column_name, $rows);
    }
};
