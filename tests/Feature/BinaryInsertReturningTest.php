<?php

namespace Tests\Feature;

use App\Services\Binaries\BinaryHandler;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * On MariaDB the bulk binaries INSERT ... ON DUPLICATE KEY UPDATE returns
 * each row's id (RETURNING), so the post-insert file-number SELECT is not
 * issued; NNTMUX_BINARIES_INSERT_RETURNING=false restores it. Resolution,
 * the overflow guard and getInsertedIds() must not change.
 *
 * Needs a disposable MariaDB 10.5+ (the default suite is SQLite-only), e.g.
 *   docker run -d --rm -e MARIADB_ROOT_PASSWORD=t -e MARIADB_DATABASE=t mariadb:11.8
 *   NNTMUX_TEST_MARIADB_HOST=<ip> vendor/bin/phpunit --filter BinaryInsertReturningTest
 * The test drops and recreates `binaries` in that database.
 */
class BinaryInsertReturningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $host = (string) getenv('NNTMUX_TEST_MARIADB_HOST');
        if ($host === '') {
            $this->markTestSkipped('NNTMUX_TEST_MARIADB_HOST is not set.');
        }

        config([
            'database.connections.it_mariadb' => [
                'driver' => 'mysql',
                'host' => $host,
                'port' => (int) (getenv('NNTMUX_TEST_MARIADB_PORT') ?: 3306),
                'database' => getenv('NNTMUX_TEST_MARIADB_DATABASE') ?: 't',
                'username' => getenv('NNTMUX_TEST_MARIADB_USERNAME') ?: 'root',
                'password' => getenv('NNTMUX_TEST_MARIADB_PASSWORD') ?: 't',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'options' => [PDO::ATTR_EMULATE_PREPARES => true],
            ],
            'database.default' => 'it_mariadb',
            'nntmux.binaries_insert_returning' => true,
        ]);
        DB::purge('it_mariadb');

        DB::statement('DROP TABLE IF EXISTS binaries');
        DB::statement('CREATE TABLE binaries (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            binaryhash blob NOT NULL,
            name varchar(1000) NOT NULL DEFAULT \'\',
            collections_id int unsigned NOT NULL DEFAULT 0,
            filenumber int unsigned NOT NULL DEFAULT 0,
            totalparts int unsigned NOT NULL DEFAULT 0,
            currentparts int unsigned NOT NULL DEFAULT 0,
            partsize bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY ux_collection_id_filenumber (collections_id, filenumber),
            KEY ix_binaries_collection_hash (collections_id, binaryhash(16))
        ) ENGINE=InnoDB');
    }

    protected function tearDown(): void
    {
        if ((string) getenv('NNTMUX_TEST_MARIADB_HOST') !== '') {
            DB::statement('DROP TABLE IF EXISTS binaries');
            DB::purge('it_mariadb');
        }

        parent::tearDown();
    }

    public function test_new_rows_resolve_without_the_post_insert_file_number_select(): void
    {
        foreach ([true, false] as $emulated) {
            $this->usePrepares($emulated);
            DB::table('binaries')->delete();
            $records = $this->records(5);

            $counts = $this->lookupCounts($records, $resolved, $handler);

            // Pre-insert file-number lookup only; RETURNING replaces the second.
            $this->assertSame(['hash' => 1, 'file' => 1], $counts);
            $this->assertSame(5, DB::table('binaries')->count());
            foreach ($records as $index => $record) {
                $this->assertSame(
                    (int) DB::table('binaries')->where('collections_id', $record['collection_id'])->value('id'),
                    $resolved[$index]
                );
            }
            $inserted = $handler->getInsertedIds();
            sort($inserted);
            $this->assertSame(array_values($resolved), $inserted);
        }
    }

    public function test_rollback_switch_restores_the_post_insert_select_with_the_same_result(): void
    {
        $results = [];
        foreach ([true, false] as $returning) {
            config(['nntmux.binaries_insert_returning' => $returning]);
            DB::statement('TRUNCATE TABLE binaries');
            $counts = $this->lookupCounts($this->records(5), $resolved, $handler);
            $results[] = [$resolved, $handler->getInsertedIds()];

            $this->assertSame(['hash' => 1, 'file' => $returning ? 1 : 2], $counts);
        }

        $this->assertSame($results[0], $results[1]);
    }

    public function test_row_another_worker_committed_after_the_prefetch_is_returned_with_its_counters(): void
    {
        foreach ([true, false] as $returning) {
            config(['nntmux.binaries_insert_returning' => $returning]);
            DB::statement('TRUNCATE TABLE binaries');

            // Another worker commits (collection 7, file 1) under its own hash
            // after both prefetches and before the INSERT. Its counter is far
            // past the overflow limit, so the guard must see it.
            $injected = false;
            DB::listen(static function ($event) use (&$injected): void {
                if ($injected || ! str_starts_with($event->sql, 'SELECT') || ! str_contains($event->sql, 'filenumber IN')) {
                    return;
                }

                $injected = true;
                DB::table('binaries')->insert([
                    'id' => 500, 'binaryhash' => 'other-worker', 'name' => 'Raced.File',
                    'collections_id' => 7, 'totalparts' => 2, 'currentparts' => 5000, 'filenumber' => 1, 'partsize' => 100,
                ]);
            });

            $handler = new BinaryHandler;
            $resolved = $handler->getOrCreateBinaries([
                0 => $this->record(7, 1, 'Raced.File', 1, 71),
                1 => $this->record(8, 1, 'Calm.File', 1, 81),
            ], 1);

            $this->assertTrue($injected);
            $this->assertSame(500, $resolved[0]);
            $this->assertSame([0 => true], $handler->getOverflowSkippedIndexes());
            $this->assertSame([500], $handler->getOverflowedBinaryIds());
            $this->assertGreaterThan(500, $resolved[1]);
            // Same as the SELECT path: a row first seen after the prefetch
            // is reported as inserted by this batch.
            $inserted = $handler->getInsertedIds();
            sort($inserted);
            $this->assertSame([500, $resolved[1]], $inserted);
            $this->assertSame(2, DB::table('binaries')->count());
        }
    }

    public function test_two_new_files_sharing_a_file_number_resolve_to_one_binary(): void
    {
        $handler = new BinaryHandler;
        $resolved = $handler->getOrCreateBinaries([
            0 => $this->record(9, 3, 'First.Name', 1, 91),
            1 => $this->record(9, 3, 'Second.Name', 1, 92),
        ], 1);

        $id = (int) DB::table('binaries')->value('id');
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame([0 => $id, 1 => $id], $resolved);
        $this->assertSame([$id], $handler->getInsertedIds());
    }

    public function test_insert_chunks_at_the_statement_value_cap_return_every_row(): void
    {
        $records = $this->records(501);

        $counts = $this->lookupCounts($records, $resolved);

        $this->assertSame(['hash' => 2, 'file' => 2], $counts);
        $this->assertCount(501, array_unique($resolved));
        $this->assertSame(501, DB::table('binaries')->count());
    }

    private function usePrepares(bool $emulated): void
    {
        config(['database.connections.it_mariadb.options' => [PDO::ATTR_EMULATE_PREPARES => $emulated]]);
        DB::purge('it_mariadb');
    }

    /**
     * @param  array<int, array{header: array<string, mixed>, collection_id: int, file_number: int}>  $records
     * @param  array<int, int>|null  $resolved
     * @return array{hash: int, file: int}
     */
    private function lookupCounts(array $records, ?array &$resolved = null, ?BinaryHandler &$handler = null): array
    {
        $counts = ['hash' => 0, 'file' => 0];
        DB::listen(static function ($event) use (&$counts): void {
            if (! str_starts_with($event->sql, 'SELECT') || ! str_contains($event->sql, 'FROM binaries')) {
                return;
            }
            if (str_contains($event->sql, 'binaryhash IN')) {
                $counts['hash']++;
            } elseif (str_contains($event->sql, 'filenumber IN')) {
                $counts['file']++;
            }
        });

        $handler = new BinaryHandler;
        $resolved = $handler->getOrCreateBinaries($records, 1);
        $this->assertCount(\count($records), $resolved);

        return $counts;
    }

    /** @return array<int, array{header: array<string, mixed>, collection_id: int, file_number: int}> */
    private function records(int $collections, int $firstCollectionId = 1): array
    {
        $records = [];
        for ($i = 0; $i < $collections; $i++) {
            $collectionId = $firstCollectionId + $i;
            $records[$i] = $this->record($collectionId, 1, 'File.'.$collectionId, 1, 10_000 + $collectionId);
        }

        return $records;
    }

    /** @return array{header: array<string, mixed>, collection_id: int, file_number: int} */
    private function record(int $collectionId, int $fileNumber, string $subject, int $part, int $number): array
    {
        return [
            'header' => [
                'Number' => $number,
                'Subject' => $subject.' ('.$part.'/2)',
                'From' => 'poster@example.com',
                'Bytes' => 100,
                'matches' => [0 => $subject.' ('.$part.'/2)', 1 => $subject, 2 => $part, 3 => 2],
            ],
            'collection_id' => $collectionId,
            'file_number' => $fileNumber,
        ];
    }
}
