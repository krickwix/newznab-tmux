<?php

namespace Tests\Unit\Services;

use App\Enums\BlacklistConstants;
use App\Services\BlacklistService;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;
use Tests\TestCase;

/**
 * The per-group blacklist lookup must use the caller's exact group name:
 * one indexed usenet_groups row, the rules whose groupname pattern matches
 * that name, each rule once.
 */
class BlacklistServiceGroupLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();

        $pdo = DB::connection()->getPdo();
        // `a REGEXP b` in SQLite calls regexp(b, a); MariaDB matches case-insensitively here.
        $regexp = static fn (?string $pattern, ?string $value): int => $pattern === null || $value === null
            ? 0
            : (int) (preg_match('~'.str_replace('~', '\~', $pattern).'~i', $value) === 1);
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('regexp', $regexp, 2);
        } else {
            $pdo->sqliteCreateFunction('regexp', $regexp, 2);
        }

        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255) UNIQUE)');
        DB::statement('CREATE TABLE binaryblacklist (id INTEGER PRIMARY KEY, groupname VARCHAR(255), regex VARCHAR(2000), msgcol INT DEFAULT 1, optype INT DEFAULT 1, status INT DEFAULT 1, description VARCHAR(1000), last_activity DATE)');

        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.teevee'],
            ['id' => 2, 'name' => 'alt.binaries.teevee.x'],
            ['id' => 3, 'name' => 'alt.binaries.teevee.hd'],
            ['id' => 4, 'name' => 'alt.binaries.boneless'],
        ]);
        DB::table('binaryblacklist')->insert([
            ['id' => 1, 'groupname' => 'alt\.binaries\..*', 'regex' => 'Passworded', 'optype' => BlacklistConstants::OPTYPE_BLACKLIST, 'status' => 1],
            ['id' => 2, 'groupname' => '^alt\.binaries\.teevee$', 'regex' => '^\[KoreanTV\]', 'optype' => BlacklistConstants::OPTYPE_BLACKLIST, 'status' => 1],
            ['id' => 3, 'groupname' => '^alt\.binaries\.teevee\.x$', 'regex' => 'only-on-x', 'optype' => BlacklistConstants::OPTYPE_BLACKLIST, 'status' => 1],
            ['id' => 4, 'groupname' => '^alt\.binaries\.boneless$', 'regex' => 'keepme', 'optype' => BlacklistConstants::OPTYPE_WHITELIST, 'status' => 1],
            ['id' => 5, 'groupname' => 'alt\.binaries\..*', 'regex' => 'disabled', 'optype' => BlacklistConstants::OPTYPE_BLACKLIST, 'status' => 0],
        ]);
    }

    public function test_group_lookup_returns_each_matching_rule_once_for_the_exact_group(): void
    {
        $rows = (new BlacklistService)->getBlacklist(true, BlacklistConstants::OPTYPE_BLACKLIST, 'alt.binaries.teevee', true);

        // Before: rule 1 came back once per teevee* group (3x) and rule 3
        // (teevee.x only) leaked into teevee through the REGEXP on the name.
        $ids = array_map(static fn (object $r): int => (int) $r->id, $rows);
        sort($ids);
        self::assertSame([1, 2], $ids);
        self::assertSame([1, 1], array_map(static fn (object $r): int => (int) $r->group_id, $rows));
    }

    public function test_unknown_group_gets_no_rules(): void
    {
        self::assertSame([], (new BlacklistService)->getBlacklist(true, BlacklistConstants::OPTYPE_BLACKLIST, 'alt.binaries.nope', true));
    }

    public function test_is_blacklisted_applies_only_the_rules_of_the_scanned_group(): void
    {
        $service = new BlacklistService;

        self::assertTrue($service->isBlackListed(['Subject' => '[KoreanTV] Show 01'], 'alt.binaries.teevee'));
        self::assertFalse($service->isBlackListed(['Subject' => 'show only-on-x'], 'alt.binaries.teevee'));
        self::assertTrue($service->isBlackListed(['Subject' => 'show only-on-x'], 'alt.binaries.teevee.x'));
        self::assertFalse($service->isBlackListed(['Subject' => 'disabled rule'], 'alt.binaries.teevee'));

        // Whitelist present: anything not whitelisted is blacklisted.
        self::assertFalse($service->isBlackListed(['Subject' => 'keepme 01'], 'alt.binaries.boneless'));
        self::assertTrue($service->isBlackListed(['Subject' => 'other'], 'alt.binaries.boneless'));
    }

    public function test_admin_listing_without_a_group_still_lists_every_rule(): void
    {
        $rows = (new BlacklistService)->getBlacklist(false);

        $ids = array_values(array_unique(array_map(static fn (object $r): int => (int) $r->id, $rows)));
        sort($ids);
        self::assertSame([1, 2, 3, 4, 5], $ids);
    }
}
