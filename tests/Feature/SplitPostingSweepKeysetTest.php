<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Diagnostics\SplitPostingIdentityRepairService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The keyset scan (NNTMUX_SPLIT_SWEEP_KEYSET) must hand the repair exactly what
 * the by-binary scan did: the same candidate set, the same cohorts, admitted in
 * the same order under --limit. The fixture interleaves binary ids against
 * collection ids so collection order and binary order disagree, and spans many
 * keyset pages.
 */
final class SplitPostingSweepKeysetTest extends TestCase
{
    private const GROUP_ID = 5079;

    private const OTHER_GROUP_ID = 5080;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge();
        DB::reconnect();

        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255), minfilestoformrelease INT NULL)');
        DB::statement('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value VARCHAR(255))');
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY, subject VARCHAR(255), fromname VARCHAR(255) DEFAULT \'\',
            date DATETIME NULL, groups_id INT, totalfiles INT DEFAULT 0,
            collectionhash VARCHAR(255) UNIQUE, dateadded DATETIME NULL, filecheck INT DEFAULT 0
        )');
        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY, name VARCHAR(1000), collections_id INT,
            filenumber INT DEFAULT 0, totalparts INT DEFAULT 0, UNIQUE(collections_id, filenumber)
        )');
        DB::statement('CREATE TABLE parts (
            binaries_id INT, messageid VARCHAR(255), number INT, partnumber INT, size INT,
            PRIMARY KEY (binaries_id, number)
        )');

        DB::table('usenet_groups')->insert([
            ['id' => self::GROUP_ID, 'name' => 'alt.binaries.test', 'minfilestoformrelease' => null],
            ['id' => self::OTHER_GROUP_ID, 'name' => 'alt.binaries.other', 'minfilestoformrelease' => null],
        ]);
        DB::table('settings')->insert(['name' => 'minfilestoformrelease', 'value' => '2']);
    }

    /** @return iterable<string, array{int, int, ?string, ?string}> */
    public static function scans(): iterable
    {
        foreach ([1, 2, 3, 5, 50] as $limit) {
            foreach ([1, 2, 7, 1000] as $pageSize) {
                yield "limit {$limit}, page {$pageSize}" => [$limit, $pageSize, null, null];
            }
        }
        yield 'before bound' => [3, 2, '2026-07-31 04:10:00', null];
        yield 'one posting' => [50, 3, null, 'Stem2.avi'];
    }

    #[DataProvider('scans')]
    public function test_keyset_scan_matches_the_by_binary_scan(int $limit, int $pageSize, ?string $before, ?string $posting): void
    {
        $this->seedInterleaved();

        $legacy = $this->candidates(new SplitPostingIdentityRepairService(false), $limit, $before, $posting);
        $keyset = $this->candidates(new SplitPostingIdentityRepairService(true, $pageSize), $limit, $before, $posting);

        $this->assertNotSame([], $legacy[0]);
        // Exact equality: cohort order, file order, binary order, counts and
        // the truncation flag.
        $this->assertSame($legacy, $keyset);
    }

    public function test_fixture_exercises_truncation_and_eviction(): void
    {
        $this->seedInterleaved();

        [$all, $scanned, $truncated] = $this->candidates(new SplitPostingIdentityRepairService(false), 50, null, null);
        $this->assertFalse($truncated);
        $this->assertGreaterThan(5, \count($all));
        // Hash-style subjects and collections without binaries are not scanned.
        $this->assertSame(16, $scanned);

        [$first] = $this->candidates(new SplitPostingIdentityRepairService(true, 2), 2, null, null);
        // The by-binary order admits the cohorts holding binaries 1 and 2,
        // which live in the LAST collections, so a collection-ordered scan
        // without the ceiling logic would admit different cohorts.
        $this->assertSame(['Stem5.avi', 'Stem1.avi'], array_column($first, 'posting'));
    }

    public function test_repair_summaries_match_on_both_paths(): void
    {
        $this->seedInterleaved();

        $legacy = (new SplitPostingIdentityRepairService(false))->repair(self::GROUP_ID, 3, null, false);
        $keyset = (new SplitPostingIdentityRepairService(true, 2))->repair(self::GROUP_ID, 3, null, false);
        unset($legacy['elapsed_seconds'], $keyset['elapsed_seconds']);

        $this->assertTrue($legacy['cohort_limit_reached']);
        $this->assertSame($legacy, $keyset);
    }

    public function test_env_off_runs_the_by_binary_join(): void
    {
        $this->seedInterleaved();

        config(['nntmux.split_sweep_keyset' => false]);
        $this->assertStringContainsString('join', $this->firstCandidateSql());

        config(['nntmux.split_sweep_keyset' => true]);
        $sql = $this->firstCandidateSql();
        $this->assertStringNotContainsString('join', $sql);
        $this->assertStringContainsString('from "collections" as "c"', $sql);
    }

    public function test_empty_group_on_both_paths(): void
    {
        foreach ([false, true] as $keyset) {
            $summary = (new SplitPostingIdentityRepairService($keyset, 2))->repair(self::GROUP_ID, 25, null, false);

            $this->assertSame(0, $summary['collections_scanned']);
            $this->assertSame(0, $summary['cohorts_found']);
            $this->assertFalse($summary['cohort_limit_reached']);
            $this->assertSame([], $summary['cohorts']);
        }
    }

    public function test_group_of_only_hash_style_collections_is_empty_on_both_paths(): void
    {
        $c = $this->collection('aaaa', 'deadbeefdeadbeefdeadbeefdeadbeef0 yEnc', '2026-07-31 04:00:00');
        $this->binary(900, $c, 'Hashy.avi.001');

        foreach ([false, true] as $keyset) {
            [$cohorts, $scanned, $truncated] = $this->candidates(new SplitPostingIdentityRepairService($keyset, 1), 25, null, null);
            $this->assertSame([[], 0, false], [$cohorts, $scanned, $truncated]);
        }
    }

    private function firstCandidateSql(): string
    {
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });
        app(SplitPostingIdentityRepairService::class)->repair(self::GROUP_ID, 25, null, false);

        foreach ($queries as $sql) {
            if (str_contains($sql, 'not like')) {
                return $sql;
            }
        }

        $this->fail('No candidate query ran.');
    }

    /** @return array{0: list<array<string, mixed>>, 1: int, 2: bool} */
    private function candidates(SplitPostingIdentityRepairService $service, int $limit, ?string $before, ?string $posting): array
    {
        $method = new ReflectionMethod($service, 'candidateCohorts');
        $result = $method->invoke($service, self::GROUP_ID, $limit, $before, $posting);

        // declared_parts (file => parts) and declared_file_counts (collection
        // => totalfiles) are only read by key and through max(), so their key
        // ORDER is not compared. Everything else, ordering included, is.
        foreach ($result[0] as &$cohort) {
            ksort($cohort['declared_parts'], SORT_STRING);
            ksort($cohort['declared_file_counts']);
        }
        unset($cohort);

        return $result;
    }

    /**
     * 16 collections in the group, cohorts spread over several of them, with
     * binary ids running mostly AGAINST collection ids. Plus rows the scan must
     * ignore: another group, filecheck != 0, a brace-token subject, a hash
     * subject, a collection without binaries, and a binary with no filename.
     */
    private function seedInterleaved(): void
    {
        $poster = 'poster <p@example.com>';
        $layout = [
            // [stem index, file suffixes, poster]
            [0, ['001', '002'], $poster],
            [1, ['001'], $poster],
            [0, ['003', 'vol000+01.par2'], $poster],
            [2, ['001', '002', '003'], $poster],
            [1, ['002'], 'other <o@example.com>'],
            [3, ['001'], $poster],
            [2, ['vol000+01.par2'], $poster],
            [3, ['002', '003'], $poster],
            [4, ['001'], $poster],
            [0, ['004'], $poster],
            [5, ['001', '002'], $poster],
            [4, ['002'], $poster],
            [1, ['003'], $poster],
            [5, ['vol000+02.par2'], $poster],
        ];

        $binaryCount = array_sum(array_map(static fn (array $l): int => \count($l[1]), $layout));
        $nextId = $binaryCount + 1;
        $minute = 0;

        foreach ($layout as $i => [$stem, $suffixes, $from]) {
            $subject = $stem === 3 ? "Stem{$stem} [1/9] - \"Stem{$stem}.avi\" yEnc" : "Stem{$stem} \" yEnc \"Stem{$stem}.avi\" yEnc";
            $c = $this->collection("c{$i}", $subject, sprintf('2026-07-31 04:%02d:00', $minute++), $from);
            foreach ($suffixes as $n => $suffix) {
                // Ids count DOWN as collections count up, with a twist every
                // third collection so neither order is a plain reversal.
                $id = $i % 3 === 0 ? $nextId - 1 - $n : $nextId - \count($suffixes) + $n;
                $this->binary($id, $c, "Stem{$stem}.avi.{$suffix}", $n + 1);
            }
            $nextId -= \count($suffixes);
        }

        // Noise the scan must not count or group.
        $this->binary(1001, $this->collection('other-group', 'Stem0 " yEnc "Stem0.avi" yEnc', '2026-07-31 05:00:00', $poster, self::OTHER_GROUP_ID), 'Stem0.avi.009');
        $this->binary(1002, $this->collection('checked', 'Stem0 " yEnc "Stem0.avi" yEnc', '2026-07-31 05:01:00', $poster, self::GROUP_ID, 1), 'Stem0.avi.010');
        $this->binary(1003, $this->collection('brace', '{abc} "Stem0.avi" {def} yEnc', '2026-07-31 05:02:00'), 'Stem0.avi.011');
        $this->binary(1004, $this->collection('hash', '0123456789abcdef0123456789abcdef yEnc', '2026-07-31 05:03:00'), 'Stem0.avi.012');
        $this->collection('empty', 'Stem9 " yEnc "Stem9.avi" yEnc', '2026-07-31 05:04:00');
        // Scanned (its collection counts) but joins no cohort.
        $this->binary(1005, $this->collection('nofile', 'nothing here', '2026-07-31 05:05:00'), 'no quotes at all', 1, 'no quotes at all');
        $this->binary(1006, $this->collection('nofile2', 'nothing here either', '2026-07-31 05:06:00'), 'x', 1, 'still no quotes');
    }

    private function collection(
        string $hash,
        string $subject,
        string $dateadded,
        string $fromName = 'poster <p@example.com>',
        int $groupId = self::GROUP_ID,
        int $filecheck = 0
    ): int {
        return (int) DB::table('collections')->insertGetId([
            'subject' => $subject,
            'fromname' => $fromName,
            'date' => $dateadded,
            'groups_id' => $groupId,
            'totalfiles' => 9,
            'collectionhash' => 'seed-'.$hash,
            'dateadded' => $dateadded,
            'filecheck' => $filecheck,
        ]);
    }

    private function binary(int $id, int $collectionId, string $file, int $fileNumber = 1, ?string $name = null): void
    {
        DB::table('binaries')->insert([
            'id' => $id,
            'name' => $name ?? 'poster post " yEnc "'.$file.'" yEnc',
            'collections_id' => $collectionId,
            'filenumber' => $fileNumber,
            'totalparts' => 10 + $id,
        ]);
    }
}
