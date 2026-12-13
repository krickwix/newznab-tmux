<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drop parts.ix_parts_number (added by 2026_05_05_123242_add_cbp_query_indexes).
 *
 * Its only hot caller was BinariesService::postdateOrNull()'s unscoped
 * `parts.number = ?` probe, which has been removed. On prod p_s showed 0 reads
 * in 3.6 days while every part insert and cascade delete (~90M a day each)
 * maintained it: 2.9 GB, about a fifth of the table's bytes.
 *
 * On MariaDB, dropping a secondary index is an in-place, metadata-only change
 * (LOCK=NONE). It still needs a short exclusive metadata lock on `parts`, so
 * the session lock_wait_timeout is lowered: if a long transaction holds the
 * table, the migration fails within 10 s instead of queueing every ingest query
 * behind it, and can simply be re-run.
 *
 * Idempotent in both directions: each step checks whether the index exists.
 */
return new class extends Migration
{
    private const TABLE = 'parts';

    private const INDEX = 'ix_parts_number';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! $this->indexExists()) {
            return;
        }

        if ($this->isMysqlFamily()) {
            DB::statement('SET SESSION lock_wait_timeout = 10');
            DB::statement('ALTER TABLE `parts` DROP INDEX `ix_parts_number`, ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->indexExists()) {
            return;
        }

        if ($this->isMysqlFamily()) {
            // Online rebuild of a secondary index over the whole table
            // (minutes on ~100M rows); concurrent DML keeps running.
            DB::statement('ALTER TABLE `parts` ADD INDEX `ix_parts_number` (`number`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index('number', self::INDEX);
        });
    }

    private function isMysqlFamily(): bool
    {
        return \in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function indexExists(): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?",
                [self::TABLE, self::INDEX]
            ) !== [];
        }

        return DB::select('SHOW INDEX FROM `parts` WHERE Key_name = ?', [self::INDEX]) !== [];
    }
};
