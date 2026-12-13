<?php

namespace Tests\Unit\Services;

use App\Services\ReleaseRemoverService;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;
use Tests\TestCase;

class ReleaseRemoverGroupClauseCacheTest extends TestCase
{
    public function test_each_groupname_pattern_is_resolved_once_per_run(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        $pdo = DB::connection()->getPdo();
        $regexp = static fn (string $pattern, string $value): int => (int) (preg_match('~'.$pattern.'~i', $value) === 1);
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('regexp', $regexp, 2);
        } else {
            $pdo->sqliteCreateFunction('regexp', $regexp, 2);
        }
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255))');
        DB::table('usenet_groups')->insert([['id' => 3, 'name' => 'alt.binaries.teevee'], ['id' => 7, 'name' => 'alt.binaries.boneless'], ['id' => 9, 'name' => 'misc.test']]);

        $remover = (new \ReflectionClass(ReleaseRemoverService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($remover, 'groupIDsClauseCache'))->setValue($remover, []);
        $clause = new \ReflectionMethod($remover, 'getGroupIDsClause');

        $lookups = 0;
        DB::listen(static function ($query) use (&$lookups): void {
            if (str_contains($query->sql, 'FROM usenet_groups')) {
                $lookups++;
            }
        });

        self::assertSame(' AND r.groups_id IN (3,7) ', $clause->invoke($remover, 'alt\.binaries\..*'));
        self::assertSame(' AND r.groups_id IN (3,7) ', $clause->invoke($remover, 'alt\.binaries\..*'));
        self::assertNull($clause->invoke($remover, '^nope$'));
        self::assertNull($clause->invoke($remover, '^nope$'));
        self::assertSame('', $clause->invoke($remover, 'alt.binaries.*'));
        self::assertSame(2, $lookups);
    }
}
