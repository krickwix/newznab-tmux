<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Release;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Nzb\NzbBacklogCreationService;
use App\Services\Nzb\NzbService;
use App\Services\ReleaseProcessingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PDO;
use ReflectionMethod;
use Tests\TestCase;

final class NzbCreateBacklogCommandTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private string $databasePath;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'nntmux-nzb-backlog-test-');
        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        $pdo = new PDO('sqlite:'.$this->databasePath);
        $pdo->exec('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        $pdo->exec("INSERT INTO settings (name, value) VALUES
            ('categorizeforeign', '0'),
            ('catwebdl', '0'),
            ('innerfileblacklist', ''),
            ('showpasswordedrelease', '0')");

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'nntmux.echocli' => false,
        ]);
        DB::disconnect();
        DB::purge();
        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }
        touch($this->databasePath);
        DB::reconnect();

        $this->createTables();
        $this->seedSettings();
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        DB::purge();

        if (isset($this->databasePath) && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_command_processes_only_matching_group_partition_with_payload_and_limit(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');
        $this->seedRelease(4, groupId: 1, leftGuid: 'b');
        $this->seedRelease(5, groupId: 2, leftGuid: 'a');
        $this->seedRelease(6, groupId: 1, leftGuid: 'a', nzbStatus: NzbService::NZB_ADDED);
        $this->seedRelease(7, groupId: 1, leftGuid: 'a', withPayload: false);

        $writtenIds = [];
        $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 2,
            '--sleep' => 0,
        ])
            ->expectsOutputToContain('selected=2 scanned=2 scan_exhausted=no')
            ->assertSuccessful();

        $this->assertSame([1, 2], $writtenIds);
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 3)->value('nzbstatus'));
    }

    public function test_command_loop_drains_until_no_nzbs_are_created(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 2,
            '--loop' => true,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame([1, 2, 3], $writtenIds);
        $this->assertSame(0, DB::table('releases')->where('nzbstatus', NzbService::NZB_NONE)->count());
    }

    public function test_command_records_bounded_selector_and_nzb_item_telemetry(): void
    {
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->bindNzbWriter(static function (Release $release): bool {
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 1])->assertSuccessful();

        $snapshot = app(DistributedWorkerTelemetry::class)->snapshot(['nzb-backlog']);
        $items = $snapshot['workers']['nzb-backlog']['items']['nzb'];

        $this->assertSame(1, $items['scanned']);
        $this->assertSame(1, $items['selected']);
        $this->assertSame(1, $items['attempted']);
        $this->assertSame(1, $items['created']);
        $this->assertSame(0, $items['failed']);
        $this->assertSame(0, $items['marked_failed']);
        $this->assertSame(0, $items['scan_exhausted']);
        $this->assertGreaterThanOrEqual(0.0, $snapshot['nzb_selector_last_duration_seconds']);
    }

    public function test_command_marks_failed_releases_when_requested(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        $this->bindNzbWriter(static fn (): bool => false);

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--mark-failed' => true,
        ])->assertSuccessful();

        $this->assertSame(NzbService::NZB_FAILED, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_quarantines_a_stale_pending_release_without_a_collection_when_requested(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', withPayload: false);
        DB::table('releases')->where('id', 1)->update([
            'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
        ]);
        $this->bindNzbWriter(static function (): bool {
            self::fail('Terminal stale releases must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=1 quarantined_ids=1')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_FAILED, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
        $this->assertSame('1', (string) DB::table('settings')->where('name', 'nzb_quarantine_last_ids')->value('value'));
    }

    public function test_command_quarantines_a_stale_incomplete_release_from_a_disabled_source(): void
    {
        DB::table('usenet_groups')->where('id', 1)->update(['active' => 0, 'backfill' => 0]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 93, totalParts: 100);
        DB::table('releases')->where('id', 1)->update([
            'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
        ]);
        $this->bindNzbWriter(static function (): bool {
            self::fail('Incomplete terminal releases must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=1')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_FAILED, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_preserves_stale_incomplete_releases_from_enabled_sources(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 93, totalParts: 100);
        DB::table('releases')->where('id', 1)->update([
            'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
        ]);
        $this->bindNzbWriter(static function (): bool {
            self::fail('Incomplete releases must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=0')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_preserves_complete_payload_when_source_is_disabled(): void
    {
        DB::table('usenet_groups')->where('id', 1)->update(['active' => 0, 'backfill' => 0]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        DB::table('releases')->where('id', 1)->update([
            'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
        ]);
        $this->bindNzbWriter(static fn (): bool => false);

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=0 quarantined_ids=none')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_quarantine_is_bounded_and_reports_exact_ids(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a', withPayload: false);
            DB::table('releases')->where('id', $id)->update([
                'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
            ]);
        }
        $this->bindNzbWriter(static function (): bool {
            self::fail('Terminal stale releases must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 2,
            '--order' => 'desc',
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=2 quarantined_ids=3,2')
            ->assertSuccessful();

        $this->assertSame([2, 3], DB::table('releases')->where('nzbstatus', NzbService::NZB_FAILED)->orderBy('id')->pluck('id')->map('intval')->all());
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_skips_quarantine_after_the_orchestrator_lease_expires(): void
    {
        DB::table('settings')->where('name', 'orchestrator_lease_until')->update(['value' => (string) (time() - 1)]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', withPayload: false);
        DB::table('releases')->where('id', 1)->update([
            'adddate' => now()->subDays(8)->format('Y-m-d H:i:s'),
        ]);
        $this->bindNzbWriter(static function (): bool {
            self::fail('Terminal stale releases must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=0 quarantined_ids=none')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_preserves_recent_terminal_pending_releases(): void
    {
        DB::table('usenet_groups')->where('id', 1)->update(['active' => 0, 'backfill' => 0]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', withPayload: false);
        $this->bindNzbWriter(static function (): bool {
            self::fail('Terminal releases inside the age floor must not reach the NZB writer.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--limit' => 1,
            '--quarantine-terminal-stale' => true,
        ])
            ->expectsOutputToContain('quarantined=0')
            ->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_does_not_mark_failed_when_payload_disappears_before_failure_update(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        $this->bindNzbWriter(static function (): bool {
            DB::table('parts')->delete();

            return false;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--mark-failed' => true,
        ])->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_loop_continues_after_marking_failed_rows(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');

        $this->bindNzbWriter(static fn (): bool => false);

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 1,
            '--loop' => true,
            '--mark-failed' => true,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame(2, DB::table('releases')->where('nzbstatus', NzbService::NZB_FAILED)->count());
    }

    public function test_command_skips_incomplete_pending_releases_before_applying_limit(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 0, totalParts: 1);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 1,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame([2], $writtenIds);
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_honors_completion_percent_when_selecting_nzb_backlog(): void
    {
        DB::table('settings')->where('name', 'completionpercent')->update(['value' => '94']);

        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 94, totalParts: 100);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a', currentParts: 93, totalParts: 100);
        $this->seedRelease(3, groupId: 1, leftGuid: 'a', currentParts: 100, totalParts: 100);

        $writtenIds = [];
        $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 10,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame([1, 3], $writtenIds);
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 2)->value('nzbstatus'));
    }

    public function test_eligibility_anti_join_preserves_completion_and_multi_binary_semantics(): void
    {
        DB::table('settings')->where('name', 'completionpercent')->update(['value' => '94']);

        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 94, totalParts: 100);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a', currentParts: 93, totalParts: 100);
        $this->seedRelease(3, groupId: 1, leftGuid: 'a', currentParts: 1, totalParts: 0);
        $this->seedRelease(4, groupId: 1, leftGuid: 'a', currentParts: 94, totalParts: 100);
        $this->seedRelease(5, groupId: 1, leftGuid: 'a', currentParts: 100, totalParts: 100);
        $this->seedRelease(6, groupId: 1, leftGuid: 'a', withPayload: false);

        foreach ([
            ['id' => 401, 'collections_id' => 40, 'currentparts' => 95, 'totalparts' => 100],
            ['id' => 501, 'collections_id' => 50, 'currentparts' => 93, 'totalparts' => 100],
        ] as $binary) {
            DB::table('binaries')->insert($binary + ['name' => 'Sibling yEnc']);
            DB::table('parts')->insert([
                'binaries_id' => $binary['id'],
                'number' => 1,
                'messageid' => '<'.$binary['id'].'@example.com>',
                'partnumber' => 1,
                'size' => 100,
            ]);
        }
        DB::table('collections')->insert([
            'id' => 60,
            'subject' => 'Release 6',
            'fromname' => 'poster@example.com',
            'date' => now()->format('Y-m-d H:i:s'),
            'dateadded' => now()->format('Y-m-d H:i:s'),
            'added' => now()->format('Y-m-d H:i:s'),
            'xref' => 'alt.test:6',
            'groups_id' => 1,
            'totalfiles' => 0,
            'filesize' => 0,
            'filecheck' => 1,
            'collectionhash' => 'collection-6',
            'collection_regexes_id' => 0,
            'releases_id' => 6,
            'noise' => '',
        ]);

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $result = (new NzbBacklogCreationService($nzb))->create(limit: 10, scanCap: 6);

        $this->assertSame([1, 4], $writtenIds);
        $this->assertSame(6, $result['scanned']);
        $this->assertSame(2, $result['selected']);
        $this->assertSame(2, $result['attempted']);
        $this->assertSame(2, $result['created']);
    }

    public function test_command_selection_requires_parts_table_payload(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', withParts: false);

        $this->bindNzbWriter(static function (): bool {
            self::fail('NZB writer should not be called without parts payload.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 1,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_command_skips_release_when_any_collection_binary_has_no_parts(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        DB::table('binaries')->insert([
            'id' => 101,
            'name' => 'Release 1 sibling yEnc',
            'collections_id' => 10,
            'currentparts' => 1,
            'totalparts' => 1,
        ]);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'a',
            '--limit' => 1,
            '--sleep' => 0,
        ])->assertSuccessful();

        $this->assertSame([2], $writtenIds);
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_pending_id_scan_does_not_join_or_subquery_payload_tables(): void
    {
        /** @var NzbService&MockInterface $nzb */
        $nzb = Mockery::mock(NzbService::class);
        $service = new NzbBacklogCreationService($nzb);
        $method = new ReflectionMethod($service, 'pendingIdQuery');
        $method->setAccessible(true);

        $query = $method->invoke($service);
        $sql = strtolower($query->toSql());

        $this->assertStringContainsString('indexed by ix_releases_nzbstatus_id', $sql);
        $this->assertStringContainsString('where "nzbstatus" = ?', $sql);
        $this->assertStringNotContainsString('collections', $sql);
        $this->assertStringNotContainsString('binaries', $sql);
        $this->assertStringNotContainsString('parts', $sql);
        $this->assertStringNotContainsString('select count', $sql);
        $this->assertStringNotContainsString('exists (', $sql);
    }

    public function test_eligibility_query_is_bounded_to_one_explicit_id_chunk(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        /** @var NzbService&MockInterface $nzb */
        $nzb = Mockery::mock(NzbService::class);
        $service = new NzbBacklogCreationService($nzb);
        $method = new ReflectionMethod($service, 'eligibleReleasesByIds');
        $method->setAccessible(true);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $releases = $method->invoke($service, [1], 100);

        $this->assertCount(1, $releases);
        $this->assertInstanceOf(Release::class, $releases->first());
        $eligibilityQueries = collect($queries)->filter(
            static fn (string $sql): bool => str_contains($sql, 'from "releases"')
                && str_contains($sql, 'collections')
        )->values();
        $this->assertCount(2, $eligibilityQueries);
        $eligibilitySql = $eligibilityQueries->first();
        $payloadSql = $eligibilityQueries->last();
        $this->assertIsString($eligibilitySql);
        $this->assertIsString($payloadSql);
        $this->assertStringContainsString('"releases"."id" in (?)', $eligibilitySql);
        $this->assertStringContainsString('(select 1 from "collections"', $eligibilitySql);
        $this->assertStringContainsString('limit 1) is not null', $eligibilitySql);
        $this->assertStringContainsString('limit 1) is null', $eligibilitySql);
        $this->assertStringNotContainsString('inner join "parts"', $eligibilitySql);
        $this->assertStringNotContainsString('not exists (select 1 from "collections"', $eligibilitySql);
        $this->assertStringNotContainsString('(select count(*) from "collections"', $eligibilitySql);
        $this->assertStringContainsString('not exists (select 1 from "parts"', $payloadSql);
        $this->assertStringContainsString('limit 1) is null', $payloadSql);
    }

    public function test_sparse_eligibility_scan_uses_bounded_chunks_instead_of_one_query_per_id(): void
    {
        foreach (range(1, 100) as $id) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a', withPayload: false);
        }
        $this->seedRelease(101, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $eligibilityQueries = [];
        DB::listen(static function ($query) use (&$eligibilityQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "releases"') && str_contains($sql, 'collections')) {
                $eligibilityQueries[] = $sql;
            }
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 1, scanCap: 101);

        $this->assertSame([101], $writtenIds);
        $this->assertSame(101, $result['scanned']);
        $this->assertCount(3, $eligibilityQueries);
        $this->assertStringContainsString('"releases"."id" in (', $eligibilityQueries[0]);
        $this->assertStringContainsString('"releases"."id" in (?)', $eligibilityQueries[1]);
    }

    public function test_candidate_scan_cap_limits_the_number_of_pending_ids_considered(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 3, scanCap: 2);

        $this->assertSame([1, 2], $writtenIds);
        $this->assertSame(2, $result['selected']);
        $this->assertSame(2, $result['attempted']);
        $this->assertSame(2, $result['scanned']);
        $this->assertTrue($result['scan_exhausted']);
        $this->assertIsFloat($result['selection_duration_seconds']);
        $this->assertGreaterThanOrEqual(0.0, $result['selection_duration_seconds']);
    }

    public function test_scan_is_not_exhausted_when_pending_rows_exactly_equal_cap(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 3, scanCap: 2);

        $this->assertSame([1, 2], $writtenIds);
        $this->assertSame(2, $result['scanned']);
        $this->assertFalse($result['scan_exhausted']);
    }

    public function test_configured_scan_cap_reduces_default_window_and_reports_exhaustion(): void
    {
        config(['nntmux.distributed_nzb_scan_cap' => 2]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 3);

        $this->assertSame([1, 2], $writtenIds);
        $this->assertSame(2, $result['scanned']);
        $this->assertTrue($result['scan_exhausted']);
    }

    public function test_default_scan_uses_full_configured_cap_to_reach_later_eligible_release(): void
    {
        config(['nntmux.distributed_nzb_scan_cap' => 5000]);
        foreach (range(1, 100) as $id) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a', withPayload: false);
        }
        $this->seedRelease(101, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 1);

        $this->assertSame([101], $writtenIds);
        $this->assertSame(101, $result['scanned']);
        $this->assertFalse($result['scan_exhausted']);
    }

    public function test_ineligible_pending_id_does_not_starve_later_eligible_id_within_scan_cap(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', currentParts: 0, totalParts: 1);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(limit: 1, scanCap: 2);

        $this->assertSame([2], $writtenIds);
        $this->assertSame(1, $result['selected']);
        $this->assertSame(2, $result['scanned']);
        $this->assertFalse($result['scan_exhausted']);

        $firstReleaseQuery = collect($queries)->first(
            static fn (string $sql): bool => str_contains($sql, 'from "releases"')
        );
        $this->assertIsString($firstReleaseQuery);
        $this->assertStringNotContainsString('collections', $firstReleaseQuery);
        $this->assertStringNotContainsString('binaries', $firstReleaseQuery);
        $this->assertStringNotContainsString('parts', $firstReleaseQuery);
    }

    public function test_candidate_count_is_exact_within_the_bounded_scan_window(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a', currentParts: 0, totalParts: 1);
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $result = $service->create(
            limit: 1,
            order: 'desc',
            countCandidates: true,
            scanCap: 3
        );

        $this->assertSame([3], $writtenIds);
        $this->assertSame(2, $result['candidate_total']);
        $this->assertSame(1, $result['selected']);
        $this->assertSame(1, $result['attempted']);
    }

    public function test_selected_release_keeps_category_tree_eager_loaded(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        $nzb = $this->bindNzbWriter(static function (Release $release): bool {
            self::assertTrue($release->relationLoaded('category'));
            self::assertTrue($release->category->relationLoaded('parent'));

            return true;
        });

        $service = new NzbBacklogCreationService($nzb);
        $service->create(limit: 1, scanCap: 1);
    }

    public function test_exact_candidate_count_is_bounded_and_read_only(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a', withParts: false);
        /** @var NzbService&MockInterface $nzb */
        $nzb = Mockery::mock(NzbService::class);
        $nzb->shouldNotReceive('writeNzbForReleaseId');

        $count = (new NzbBacklogCreationService($nzb))->eligibleCandidateCount(2);

        $this->assertSame(1, $count);
        $this->assertSame(2, DB::table('releases')->where('nzbstatus', NzbService::NZB_NONE)->count());
    }

    public function test_has_eligible_candidate_stops_at_the_first_chunk_with_a_hit(): void
    {
        for ($id = 1; $id <= 250; $id++) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a');
        }
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));

        [$has, $queries] = $this->releaseQueries(static fn (): bool => $service->hasEligibleCandidate());
        [$count, $countQueries] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateCount());

        $this->assertTrue($has);
        $this->assertSame(250, $count);
        // pluck + one chunk's counter-complete pre-filter + one EXISTS.
        $this->assertCount(3, $queries);
        $this->assertCount(1, array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'exists(')));
        // The count walks all three chunks.
        $this->assertGreaterThanOrEqual(1 + 3 * 2, count($countQueries));
    }

    public function test_has_eligible_candidate_scans_every_chunk_when_nothing_is_eligible(): void
    {
        for ($id = 1; $id <= 250; $id++) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a', withParts: false);
        }
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));

        [$has, $queries] = $this->releaseQueries(static fn (): bool => $service->hasEligibleCandidate());

        $this->assertFalse($has);
        $this->assertSame(0, $service->eligibleCandidateCount());
        // pluck + three chunks of (counter-complete pre-filter + EXISTS).
        $this->assertCount(1 + 3 * 2, $queries);
        $this->assertCount(3, array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'exists(')));
    }

    public function test_eligible_signal_with_early_exit_off_counts_exactly_every_call_without_the_cache(): void
    {
        config(['nntmux.orchestrator.eligible_early_exit' => false, 'nntmux.orchestrator.state_store' => 'array']);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));

        [$first, $queries] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateSignal());
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $second = $service->eligibleCandidateSignal();

        $this->assertSame(1, $first);
        $this->assertSame(2, $second);
        $this->assertSame([], array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'exists(')));
        $this->assertNull(Cache::store('array')->get('nntmux:orchestrator:eligible-nzbs:10000'));
    }

    public function test_eligible_signal_caches_the_exact_count_for_the_ttl_and_follows_the_boolean(): void
    {
        // Positive marker off: the #122 behaviour, a probe on every call.
        config([
            'nntmux.orchestrator.eligible_early_exit' => true,
            'nntmux.orchestrator.eligible_count_ttl_seconds' => 120,
            'nntmux.orchestrator.eligible_positive_ttl_seconds' => 0,
            'nntmux.orchestrator.state_store' => 'array',
        ]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));

        $this->assertSame(2, $service->eligibleCandidateSignal());

        // Within the TTL the exact count is not recomputed.
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');
        $this->travel(119)->seconds();
        $this->assertSame(2, $service->eligibleCandidateSignal());

        // After it, the count is refreshed.
        $this->travel(2)->seconds();
        $this->assertSame(3, $service->eligibleCandidateSignal());

        // Nothing eligible: 0 at once, whatever the cache held.
        DB::table('releases')->update(['nzbstatus' => NzbService::NZB_ADDED]);
        $this->assertSame(0, $service->eligibleCandidateSignal());

        // Eligible again within the TTL: the cached 0 does not hide it.
        $this->seedRelease(4, groupId: 1, leftGuid: 'a');
        $this->assertSame(1, $service->eligibleCandidateSignal());
    }

    public function test_eligible_signal_answers_a_backed_cached_positive_without_any_query(): void
    {
        $this->configureCacheFirstSignal();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));

        $this->assertSame(2, $service->eligibleCandidateSignal());

        $this->travel(59)->seconds();
        [$signal, $queries] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateSignal());

        $this->assertSame(2, $signal);
        $this->assertSame([], $queries);
    }

    public function test_eligible_signal_reprobes_once_the_positive_marker_expires(): void
    {
        $this->configureCacheFirstSignal();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));
        $this->assertSame(1, $service->eligibleCandidateSignal());

        // Drained while the count is still cached: trusted for the marker's
        // 60 s, then the probe sees it.
        DB::table('releases')->update(['nzbstatus' => NzbService::NZB_ADDED]);
        $this->travel(30)->seconds();
        $this->assertSame(1, $service->eligibleCandidateSignal());
        $this->travel(31)->seconds();
        [$signal, $queries] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateSignal());

        $this->assertSame(0, $signal);
        $this->assertNotSame([], $queries);
        $this->assertSame(0, Cache::store('array')->get('nntmux:orchestrator:eligible-nzbs:10000'));
    }

    public function test_eligible_signal_reprobes_a_cached_zero_every_call(): void
    {
        $this->configureCacheFirstSignal();
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));
        $this->assertSame(0, $service->eligibleCandidateSignal());

        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        $this->assertSame(1, $service->eligibleCandidateSignal());
    }

    public function test_eligible_signal_probe_on_a_cached_positive_keeps_the_count_and_skips_the_recount(): void
    {
        $this->configureCacheFirstSignal();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));
        $this->assertSame(2, $service->eligibleCandidateSignal());

        $this->seedRelease(3, groupId: 1, leftGuid: 'a');
        $this->travel(61)->seconds();
        [$signal, $queries] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateSignal());

        // Marker expired, count still cached: one probe, no recount.
        $this->assertSame(2, $signal);
        $this->assertCount(3, $queries);
        // The probe re-armed the marker.
        [, $again] = $this->releaseQueries(static fn (): int => $service->eligibleCandidateSignal());
        $this->assertSame([], $again);
    }

    public function test_an_underfilled_lane_pass_drops_the_positive_marker_so_the_next_signal_reprobes(): void
    {
        $this->configureCacheFirstSignal();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $nzb = $this->bindNzbWriter(static fn (Release $release): bool => true);
        $service = new NzbBacklogCreationService($nzb);
        $this->assertSame(1, $service->eligibleCandidateSignal());

        $result = $service->create(limit: 5);
        DB::table('releases')->update(['nzbstatus' => NzbService::NZB_ADDED]);

        $this->assertSame(1, $result['selected']);
        $this->assertNull(Cache::store('array')->get('nntmux:orchestrator:eligible-nzbs-positive:10000'));
        $this->assertSame(0, $service->eligibleCandidateSignal());
    }

    public function test_a_full_lane_pass_keeps_the_positive_marker(): void
    {
        $this->configureCacheFirstSignal();
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $nzb = $this->bindNzbWriter(static fn (Release $release): bool => true);
        $service = new NzbBacklogCreationService($nzb);
        $this->assertSame(2, $service->eligibleCandidateSignal());

        $result = $service->create(limit: 1);

        $this->assertSame(1, $result['selected']);
        $this->assertSame(1, Cache::store('array')->get('nntmux:orchestrator:eligible-nzbs-positive:10000'));
    }

    public function test_the_positive_ttl_is_capped_at_the_count_ttl(): void
    {
        $this->configureCacheFirstSignal();
        config([
            'nntmux.orchestrator.eligible_count_ttl_seconds' => 20,
            'nntmux.orchestrator.eligible_positive_ttl_seconds' => 600,
        ]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $service = new NzbBacklogCreationService(Mockery::mock(NzbService::class));
        $this->assertSame(1, $service->eligibleCandidateSignal());

        DB::table('releases')->update(['nzbstatus' => NzbService::NZB_ADDED]);
        $this->travel(21)->seconds();

        $this->assertSame(0, $service->eligibleCandidateSignal());
    }

    private function configureCacheFirstSignal(): void
    {
        Cache::store('array')->flush();
        config([
            'nntmux.orchestrator.eligible_early_exit' => true,
            'nntmux.orchestrator.eligible_count_ttl_seconds' => 120,
            'nntmux.orchestrator.eligible_positive_ttl_seconds' => 60,
            'nntmux.orchestrator.state_store' => 'array',
        ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return array{0: T, 1: list<string>} the result and the SQL of every query on releases
     */
    private function releaseQueries(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $callback();
        DB::disableQueryLog();
        $all = array_map(static fn (array $q): string => $q['query'], DB::getQueryLog());
        DB::flushQueryLog();

        return [$result, array_values(array_filter($all, static fn (string $sql): bool => str_contains($sql, '"releases"')))];
    }

    public function test_group_partition_switches_to_the_partition_covering_index(): void
    {
        /** @var NzbService&MockInterface $nzb */
        $nzb = Mockery::mock(NzbService::class);
        $service = new NzbBacklogCreationService($nzb);
        $baseMethod = new ReflectionMethod($service, 'pendingIdQuery');
        $baseMethod->setAccessible(true);
        $groupMethod = new ReflectionMethod($service, 'applyGroupFilter');
        $groupMethod->setAccessible(true);

        $query = $baseMethod->invoke($service);
        $groupMethod->invoke($service, $query, [1]);

        $this->assertStringContainsString(
            'indexed by ix_releases_nzb_backlog_partition',
            $query->toSql()
        );
    }

    public function test_command_does_not_count_the_full_eligible_backlog_before_a_bounded_pass(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->bindNzbWriter(static function (Release $release): bool {
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 1])->assertSuccessful();

        $this->assertFalse(collect($queries)->contains(
            static fn (string $sql): bool => str_contains($sql, 'count(*) as "aggregate"')
        ));
    }

    public function test_command_rejects_invalid_leftguid_partition(): void
    {
        $this->bindNzbWriter(static function (): bool {
            self::fail('NZB writer should not be called for invalid partitions.');
        });

        $this->artisan('nntmux:nzb-create-backlog', [
            '--groups' => 'alt.binaries.boneless',
            '--leftguid' => 'z',
        ])->assertExitCode(1);
    }

    public function test_release_processing_service_uses_bounded_nzb_backlog_selection(): void
    {
        DB::table('settings')->where('name', 'maxnzbsprocessed')->update(['value' => '2']);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        $this->seedRelease(2, groupId: 1, leftGuid: 'b');
        $this->seedRelease(3, groupId: 1, leftGuid: 'c');

        $writtenIds = [];
        $nzb = $this->bindNzbWriter(static function (Release $release) use (&$writtenIds): bool {
            $writtenIds[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        $service = new ReleaseProcessingService(nzb: $nzb);
        $service->setEchoCLI(false);

        $this->assertSame(2, $service->createNZBs(1));
        $this->assertSame([1, 2], $writtenIds);
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 3)->value('nzbstatus'));
    }

    public function test_release_processing_service_can_skip_inline_nzb_backlog_work(): void
    {
        config(['nntmux.inline_nzb_creation' => false]);
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');

        $nzb = $this->bindNzbWriter(static function (): bool {
            self::fail('Inline NZB creation must stay off the release-formation lane.');
        });

        $service = new ReleaseProcessingService(nzb: $nzb);
        $service->setEchoCLI(false);

        $this->assertSame(0, $service->createNZBsIfEnabled(1));
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_main_release_creation_loop_honors_inline_nzb_disable_flag(): void
    {
        $method = new ReflectionMethod(ReleaseProcessingService::class, 'runReleaseCreationLoop');
        $sourceLines = file($method->getFileName());

        $this->assertIsArray($sourceLines);
        $source = implode('', array_slice(
            $sourceLines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        $this->assertStringContainsString('$this->createNZBsIfEnabled(', $source);
        $this->assertStringNotContainsString('$this->createNZBs($normalizedGroupId)', $source);
    }

    public function test_stuck_collection_cleanup_preserves_payload_for_release_waiting_on_nzb(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a');
        DB::table('collections')->where('releases_id', 1)->update([
            'added' => now()->subHours(72)->format('Y-m-d H:i:s'),
        ]);

        $service = new ReleaseProcessingService;
        $service->setEchoCLI(false);

        $method = new ReflectionMethod($service, 'deleteStuckCollectionBatch');
        $method->setAccessible(true);
        $deleted = $method->invoke($service, 1, now());

        $this->assertSame(0, $deleted);
        $this->assertSame(1, DB::table('parts')->count());
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(NzbService::NZB_NONE, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_real_releases_take_batch_slots_before_newer_tiny_ones(): void
    {
        $this->seedMixedBacklog();
        $writtenIds = $this->recordWrittenIds();

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 3, '--order' => 'desc', '--sleep' => 0])
            ->expectsOutputToContain('selected=3 scanned=3 scan_exhausted=no')
            ->assertSuccessful();

        // 3 is multi-part, 2 is a single part of 1 MiB: both real, newest
        // first. 6 is the newest tiny release and takes the slot left over.
        $this->assertSame([3, 2, 6], $writtenIds->ids);
    }

    public function test_real_first_keeps_ascending_order_inside_each_class(): void
    {
        $this->seedMixedBacklog();
        $writtenIds = $this->recordWrittenIds();

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 3, '--order' => 'asc', '--sleep' => 0])
            ->assertSuccessful();

        $this->assertSame([2, 3, 1], $writtenIds->ids);
    }

    public function test_real_first_switched_off_restores_plain_id_order(): void
    {
        config(['nntmux.nzb_priority_real_first' => false]);
        $this->seedMixedBacklog();
        $writtenIds = $this->recordWrittenIds();

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 3, '--order' => 'desc', '--sleep' => 0])
            ->assertSuccessful();

        $this->assertSame([6, 5, 4], $writtenIds->ids);
    }

    public function test_tiny_releases_still_get_nzbs_once_no_real_release_is_pending(): void
    {
        $this->seedMixedBacklog();
        $writtenIds = $this->recordWrittenIds();

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 2, '--order' => 'desc', '--loop' => true, '--sleep' => 0])
            ->assertSuccessful();

        $this->assertSame([3, 2, 6, 5, 4, 1], $writtenIds->ids);
        $this->assertSame(0, DB::table('releases')->where('nzbstatus', NzbService::NZB_NONE)->count());
    }

    public function test_ineligible_real_release_does_not_hold_back_tiny_ones(): void
    {
        $this->seedRelease(1, groupId: 1, leftGuid: 'a', withParts: false);
        $this->markReal(1, totalPart: 40, size: 4_000_000_000);
        $this->seedRelease(2, groupId: 1, leftGuid: 'a');
        $this->seedRelease(3, groupId: 1, leftGuid: 'a');
        $writtenIds = $this->recordWrittenIds();

        $this->artisan('nntmux:nzb-create-backlog', ['--limit' => 2, '--order' => 'desc', '--sleep' => 0])
            ->expectsOutputToContain('selected=2 scanned=3 scan_exhausted=no')
            ->assertSuccessful();

        $this->assertSame([3, 2], $writtenIds->ids);
    }

    /**
     * IDs 1, 4, 5, 6 are tiny (one part, 100 bytes); 2 is one part of
     * exactly 1 MiB and 3 has 12 parts, so both are real.
     */
    private function seedMixedBacklog(): void
    {
        foreach (range(1, 6) as $id) {
            $this->seedRelease($id, groupId: 1, leftGuid: 'a');
        }
        $this->markReal(2, totalPart: 1, size: 1048576);
        $this->markReal(3, totalPart: 12, size: 900);
    }

    private function markReal(int $id, int $totalPart, int $size): void
    {
        DB::table('releases')->where('id', $id)->update(['totalpart' => $totalPart, 'size' => $size]);
    }

    private function recordWrittenIds(): object
    {
        $written = new class
        {
            /** @var list<int> */
            public array $ids = [];
        };
        $this->bindNzbWriter(static function (Release $release) use ($written): bool {
            $written->ids[] = (int) $release->id;
            DB::table('releases')->where('id', $release->id)->update(['nzbstatus' => NzbService::NZB_ADDED]);

            return true;
        });

        return $written;
    }

    /**
     * @param  callable(Release): bool  $callback
     */
    private function bindNzbWriter(callable $callback): NzbService
    {
        /** @var NzbService&MockInterface $nzb */
        $nzb = Mockery::mock(NzbService::class);
        // @phpstan-ignore-next-line Mockery fluent expectations expose zeroOrMoreTimes() dynamically.
        $nzb->shouldReceive('writeNzbForReleaseId')->zeroOrMoreTimes()->andReturnUsing($callback);
        $this->app->instance(NzbService::class, $nzb);

        return $nzb;
    }

    private function seedRelease(
        int $id,
        int $groupId,
        string $leftGuid,
        int $nzbStatus = NzbService::NZB_NONE,
        bool $withPayload = true,
        bool $withParts = true,
        int $currentParts = 1,
        int $totalParts = 1
    ): void {
        DB::table('releases')->insert([
            'id' => $id,
            'name' => 'Release '.$id,
            'searchname' => 'Release '.$id,
            'totalpart' => 1,
            'groups_id' => $groupId,
            'adddate' => now()->format('Y-m-d H:i:s'),
            'guid' => str_repeat($leftGuid, 32).str_pad((string) $id, 4, '0', STR_PAD_LEFT),
            'leftguid' => $leftGuid,
            'postdate' => now()->format('Y-m-d H:i:s'),
            'fromname' => 'poster@example.com',
            'size' => 100,
            'passwordstatus' => 0,
            'haspreview' => -1,
            'categories_id' => 1,
            'nfostatus' => -1,
            'nzbstatus' => $nzbStatus,
            'isrenamed' => 1,
            'iscategorized' => 1,
            'predb_id' => 0,
            'source' => null,
        ]);

        if (! $withPayload) {
            return;
        }

        DB::table('collections')->insert([
            'id' => $id * 10,
            'subject' => 'Release '.$id,
            'fromname' => 'poster@example.com',
            'date' => now()->format('Y-m-d H:i:s'),
            'dateadded' => now()->format('Y-m-d H:i:s'),
            'added' => now()->format('Y-m-d H:i:s'),
            'xref' => 'alt.test:'.$id,
            'groups_id' => $groupId,
            'totalfiles' => 1,
            'filesize' => 100,
            'filecheck' => 1,
            'collectionhash' => 'collection-'.$id,
            'collection_regexes_id' => 0,
            'releases_id' => $id,
            'noise' => '',
        ]);
        DB::table('binaries')->insert([
            'id' => $id * 100,
            'name' => 'Release '.$id.' yEnc',
            'collections_id' => $id * 10,
            'currentparts' => $currentParts,
            'totalparts' => $totalParts,
        ]);
        if (! $withParts) {
            return;
        }

        DB::table('parts')->insert([
            'binaries_id' => $id * 100,
            'number' => $id,
            'messageid' => '<'.$id.'@example.com>',
            'partnumber' => 1,
            'size' => 100,
        ]);
    }

    private function seedSettings(): void
    {
        foreach ([
            'maxnzbsprocessed' => '1000',
            'delaytime' => '2',
            'crossposttime' => '2',
            'completionpercent' => '0',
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
            'orchestrator_mode' => 'active',
            'orchestrator_lease_until' => (string) (time() + 600),
        ] as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value]);
        }
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function createTables(): void
    {
        DB::statement('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT)');
        DB::statement('CREATE TABLE usenet_groups (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255),
            active INTEGER NOT NULL DEFAULT 1,
            backfill INTEGER NOT NULL DEFAULT 1
        )');
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title VARCHAR(255), parent_categories_id INTEGER NULL)');
        DB::statement('CREATE TABLE releases (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255),
            searchname VARCHAR(255),
            totalpart INTEGER,
            groups_id INTEGER,
            adddate DATETIME NULL,
            guid VARCHAR(64),
            leftguid VARCHAR(1),
            postdate DATETIME NULL,
            fromname VARCHAR(255),
            size INTEGER,
            passwordstatus INTEGER,
            haspreview INTEGER,
            categories_id INTEGER,
            nfostatus INTEGER,
            nzbstatus INTEGER,
            isrenamed INTEGER,
            iscategorized INTEGER,
            predb_id INTEGER,
            source VARCHAR(255) NULL
        )');
        DB::statement('CREATE INDEX ix_releases_nzb_backlog_partition ON releases (nzbstatus, groups_id, leftguid, id)');
        DB::statement('CREATE INDEX ix_releases_nzbstatus_id ON releases (nzbstatus, id)');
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
            totalparts INTEGER
        )');
        DB::statement('CREATE TABLE parts (
            binaries_id INTEGER,
            number INTEGER,
            messageid VARCHAR(255),
            partnumber INTEGER,
            size INTEGER
        )');

        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.boneless', 'active' => 1, 'backfill' => 1],
            ['id' => 2, 'name' => 'a.b.boneless', 'active' => 1, 'backfill' => 1],
        ]);
        DB::table('categories')->insert(['id' => 1, 'title' => 'Misc', 'parent_categories_id' => null]);
    }
}
