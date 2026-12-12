<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DropDuplicateCollectionsDateaddedIndexMigrationTest extends TestCase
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

        DB::statement('CREATE TABLE collections (id INTEGER PRIMARY KEY, dateadded DATETIME, groups_id INTEGER)');
    }

    public function test_drops_only_the_duplicate_and_is_idempotent_and_reversible(): void
    {
        DB::statement('CREATE INDEX ix_collection_dateadded ON collections (dateadded)');
        DB::statement('CREATE INDEX collections_dateadded_idx ON collections (dateadded)');

        $this->apply('up');

        self::assertSame(['ix_collection_dateadded'], $this->indexes());

        $this->apply('up');
        self::assertSame(['ix_collection_dateadded'], $this->indexes());

        $this->apply('down');
        self::assertSame(['collections_dateadded_idx', 'ix_collection_dateadded'], $this->indexes());

        $this->apply('down');
        self::assertSame(['collections_dateadded_idx', 'ix_collection_dateadded'], $this->indexes());
    }

    public function test_keeps_the_index_when_the_keeper_is_missing_or_different(): void
    {
        DB::statement('CREATE INDEX collections_dateadded_idx ON collections (dateadded)');

        $this->apply('up');
        self::assertSame(['collections_dateadded_idx'], $this->indexes(), 'Never drop the last dateadded index.');

        DB::statement('CREATE INDEX ix_collection_dateadded ON collections (dateadded, groups_id)');

        $this->apply('up');
        self::assertSame(['collections_dateadded_idx', 'ix_collection_dateadded'], $this->indexes(), 'Not a duplicate: different columns.');
    }

    private function apply(string $direction): void
    {
        $migration = require base_path('database/migrations/2026_12_13_120000_drop_duplicate_collections_dateadded_index.php');
        self::assertInstanceOf(Migration::class, $migration);

        $step = [$migration, $direction];
        self::assertIsCallable($step);
        $step();
    }

    /**
     * @return list<string>
     */
    private function indexes(): array
    {
        $rows = DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'collections' AND sql IS NOT NULL ORDER BY name");

        return array_map(static fn (object $row): string => (string) $row->name, $rows);
    }
}
