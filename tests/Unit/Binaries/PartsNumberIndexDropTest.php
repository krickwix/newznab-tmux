<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\BinariesService;
use App\Services\NNTP\NNTPService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class PartsNumberIndexDropTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        DB::statement('CREATE TABLE parts (binaries_id INTEGER NOT NULL, number INTEGER NOT NULL, PRIMARY KEY (binaries_id, number))');
    }

    public function test_postdate_never_probes_parts_by_article_number(): void
    {
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getXOVER')->once()->with('1000')->andReturn([
            ['Number' => 1000, 'Date' => 'Tue, 11 Dec 2018 16:48:06 +0000'],
        ]);

        $service = new BinariesService(new BinariesConfig(echoCli: false), nntp: $nntp);

        self::assertSame(1544546886, $service->postdateOrNull(1000, ['first' => 1000, 'last' => 2000]));
        self::assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'parts'))));
    }

    public function test_migration_drops_and_restores_the_index_idempotently(): void
    {
        DB::statement('CREATE INDEX ix_parts_number ON parts (number)');
        $migration = require database_path('migrations/2026_12_13_220000_drop_parts_number_index.php');

        $migration->up();
        self::assertFalse($this->indexExists());
        $migration->up();
        self::assertFalse($this->indexExists());

        $migration->down();
        self::assertTrue($this->indexExists());
        $migration->down();
        self::assertTrue($this->indexExists());
    }

    private function indexExists(): bool
    {
        return DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'ix_parts_number'") !== [];
    }
}
