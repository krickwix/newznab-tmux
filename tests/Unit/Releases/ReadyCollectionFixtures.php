<?php

declare(strict_types=1);

namespace Tests\Unit\Releases;

use App\Enums\CollectionFileCheckStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * In-memory sqlite fixtures for filterReadyCollectionIds / ReleaseShapeGate tests.
 */
trait ReadyCollectionFixtures
{
    private const int BONELESS = 111240;

    private const int OTHER = 5;

    private function bootReadyCollectionFixtures(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.release_shape_gate_groups' => ['alt.binaries.boneless'],
            'nntmux.release_poster_gate_groups' => ['alt.binaries.boneless'],
        ]);
        DB::purge();
        DB::reconnect();
        DB::connection()->getPdo()->sqliteCreateFunction(
            'REGEXP',
            static fn (string $pattern, ?string $value): int => preg_match('/'.str_replace('/', '\/', $pattern).'/', (string) $value) === 1 ? 1 : 0,
            2
        );
        Cache::store('array')->flush();

        $this->createTables();
        $this->seedSettings();
        DB::table('usenet_groups')->insert([
            ['id' => self::BONELESS, 'name' => 'alt.binaries.boneless', 'minsizetoformrelease' => 0, 'minfilestoformrelease' => 0],
            ['id' => self::OTHER, 'name' => 'alt.binaries.teevee', 'minsizetoformrelease' => 0, 'minfilestoformrelease' => 0],
        ]);
    }

    private function seedReadyCollection(int $id, int $groupId, string $fromname, string $subject, int $totalFiles, int $filesize): void
    {
        DB::table('collections')->insert([
            'id' => $id,
            'subject' => $subject,
            'fromname' => $fromname,
            'date' => now()->format('Y-m-d H:i:s'),
            'dateadded' => now()->format('Y-m-d H:i:s'),
            'added' => now()->format('Y-m-d H:i:s'),
            'xref' => 'alt.binaries.boneless:'.$id,
            'groups_id' => $groupId,
            'totalfiles' => $totalFiles,
            'filesize' => $filesize,
            'filecheck' => CollectionFileCheckStatus::Sized->value,
            'collectionhash' => 'collection-'.$id,
            'collection_regexes_id' => 0,
            'releases_id' => null,
            'noise' => '',
        ]);
        DB::table('binaries')->insert([
            'id' => 1000 + $id,
            'name' => $id.'.bin',
            'collections_id' => $id,
            'currentparts' => 1,
            'totalparts' => 1,
            'partcheck' => 1,
            'filenumber' => 1,
            'partsize' => $filesize,
        ]);
        DB::table('parts')->insert(['binaries_id' => 1000 + $id, 'messageid' => 'm'.$id.'@x', 'number' => 1, 'partnumber' => 1, 'size' => $filesize]);
    }

    private function seedSettings(): void
    {
        foreach ([
            'maxnzbsprocessed' => '1000',
            'delaytime' => '12',
            'crossposttime' => '2',
            'completionpercent' => '95',
            'collection_timeout' => '48',
            'maxsizetoformrelease' => '0',
            'minsizetoformrelease' => '0',
            'minfilestoformrelease' => '0',
            'releaseretentiondays' => '0',
            'deletepasswordedrelease' => '0',
            'miscotherretentionhours' => '0',
            'mischashedretentionhours' => '0',
            'partretentionhours' => '24',
            'last_run_time' => '',
        ] as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value]);
        }
    }

    private function createTables(): void
    {
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255) UNIQUE, minsizetoformrelease INTEGER NULL, minfilestoformrelease INTEGER NULL)');
        DB::statement('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT)');
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            subject VARCHAR(255),
            fromname VARCHAR(255),
            date DATETIME NULL,
            dateadded DATETIME NULL,
            added DATETIME NULL,
            xref TEXT,
            groups_id INTEGER,
            totalfiles INTEGER,
            filesize INTEGER,
            filecheck INTEGER,
            collectionhash VARCHAR(255),
            collection_regexes_id INTEGER,
            releases_id INTEGER NULL,
            noise VARCHAR(64)
        )');
        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255),
            collections_id INTEGER,
            currentparts INTEGER,
            totalparts INTEGER,
            partcheck INTEGER DEFAULT 0,
            filenumber INTEGER,
            partsize INTEGER
        )');
        DB::statement('CREATE TABLE parts (binaries_id INTEGER, messageid VARCHAR(255), number INTEGER, partnumber INTEGER, size INTEGER)');
    }
}
