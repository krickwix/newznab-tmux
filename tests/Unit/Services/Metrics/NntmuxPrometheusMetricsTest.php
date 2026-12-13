<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Metrics;

use App\Models\Category;
use App\Services\Binaries\HeaderParser;
use App\Services\BlacklistService;
use App\Services\Distributed\DistributedJobCatalog;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use App\Services\Metrics\MetricsRenderCache;
use App\Services\Metrics\NntmuxPrometheusMetrics;
use App\Services\Metrics\SplitCollectionTelemetry;
use App\Services\Orchestrator\ControlState;
use App\Services\Orchestrator\WorkerControlStateStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Mockery\MockInterface;
use PDO;
use ReflectionClass;
use Tests\TestCase;

class NntmuxPrometheusMetricsTest extends TestCase
{
    private string $databasePath;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        // Per process: see the note in ImdbScraperTestCase. A fixed path makes
        // concurrent phpunit runs tear down each other's database.
        $this->databasePath = sys_get_temp_dir().'/nntmux-prometheus-metrics-test-'.getmypid().'.sqlite';

        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath);
        $pdo->exec('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        $pdo->exec("INSERT INTO settings (name, value) VALUES
            ('categorizeforeign', '0'),
            ('catwebdl', '0'),
            ('title', 'NNTmux Test'),
            ('home_link', '/')");

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../../../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();

        DB::statement('CREATE TABLE releases (
            id INTEGER PRIMARY KEY,
            adddate DATETIME NOT NULL,
            ishashed INTEGER DEFAULT 0,
            isrenamed INTEGER DEFAULT 0,
            categories_id INTEGER NOT NULL,
            nzbstatus INTEGER NOT NULL DEFAULT 0
        )');

        DB::statement('CREATE TABLE categories (
            id INTEGER PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            root_categories_id INTEGER NULL
        )');

        DB::statement('CREATE TABLE root_categories (
            id INTEGER PRIMARY KEY,
            title VARCHAR(255) NOT NULL
        )');

        DB::table('root_categories')->insert([
            ['id' => Category::OTHER_ROOT, 'title' => 'Other'],
            ['id' => Category::MOVIE_ROOT, 'title' => 'Movies'],
        ]);

        DB::table('categories')->insert([
            ['id' => Category::OTHER_HASHED, 'title' => 'Hashed', 'root_categories_id' => Category::OTHER_ROOT],
            ['id' => Category::MOVIE_HD, 'title' => 'HD', 'root_categories_id' => Category::MOVIE_ROOT],
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value);
        }

        if (isset($this->databasePath) && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }
    }

    private function setEnvironmentValue(string $key, string|false $value): void
    {
        if ($value === false) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    public function test_the_three_collection_views_come_from_one_aggregate_and_keep_their_own_scopes(): void
    {
        $this->seedCollections();
        $metrics = new NntmuxPrometheusMetrics;

        $formation = implode("\n", $this->invoke($metrics, 'collectionFormationMetrics'));
        $lifecycle = implode("\n", $this->invoke($metrics, 'pipelineLifecycleMetrics'));
        $nzb = implode("\n", $this->invoke($metrics, 'nzbBacklogMetrics'));

        // Per-group series: active and backfill groups only, ordered by name.
        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.active",filecheck="0"} 2', $formation);
        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.active",filecheck="4"} 1', $formation);
        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.backfill",filecheck="0"} 1', $formation);
        $this->assertStringNotContainsString('group="alt.dormant"', $formation);

        // The lifecycle roll-up never carried a group filter and still does
        // not, so the dormant group's collections are counted here while being
        // absent from the labelled series above.
        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="0",state="new",lifecycle="backlog"} 7', $lifecycle);
        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="4",state="inserted",lifecycle="nzb_pending"} 1', $lifecycle);
        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="3",state="ready_for_release",lifecycle="ready"} 0', $lifecycle);

        // Same bucket, read from the same aggregate rather than its own COUNT.
        $this->assertStringContainsString('nntmux_nzb_inserted_collections_count 1', $nzb);
    }

    public function test_the_shared_collection_aggregate_runs_once_for_all_three_views(): void
    {
        $this->seedCollections();
        $metrics = new NntmuxPrometheusMetrics;

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->invoke($metrics, 'collectionFormationMetrics');
        $this->invoke($metrics, 'pipelineLifecycleMetrics');
        $this->invoke($metrics, 'nzbBacklogMetrics');

        $aggregates = array_values(array_filter(
            $statements,
            static fn (string $sql): bool => str_contains($sql, 'groups_id, filecheck, count(*)')
                || str_contains($sql, 'groups_id, filecheck, COUNT(*)'),
        ));

        self::assertCount(1, $aggregates, 'The collections aggregate should be computed once per render pass.');
        // And the views it feeds must no longer issue their own passes.
        foreach ($statements as $sql) {
            self::assertStringNotContainsString('inner join "usenet_groups"', $sql);
        }
    }

    public function test_the_per_group_series_is_empty_without_the_groups_table(): void
    {
        $this->seedCollections();
        DB::statement('DROP TABLE usenet_groups');
        $metrics = new NntmuxPrometheusMetrics;

        $formation = implode("\n", $this->invoke($metrics, 'collectionFormationMetrics'));

        self::assertStringNotContainsString('nntmux_collections_filecheck_total{', $formation);
    }

    public function test_a_cached_exposition_is_served_without_touching_the_database(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.metrics_render_cache_seconds' => 60,
        ]);
        Cache::store('array')->flush();

        (new MetricsRenderCache)->write("nntmux_demo 1\nnntmux_metric_scrape_success 1\n", microtime(true) - 12.0);

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $body = (new NntmuxPrometheusMetrics)->render();

        self::assertSame([], $statements, 'A cache hit must not re-run the exposition queries.');
        self::assertStringContainsString('nntmux_demo 1', $body);
        // Served age is published live, so a reused body cannot pass for a
        // fresh one on a dashboard.
        self::assertMatchesRegularExpression('/nntmux_metric_cache_age_seconds 1[12](\.\d+)?\n/', $body);
    }

    public function test_a_failed_render_is_never_cached(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.metrics_render_cache_seconds' => 60,
        ]);
        Cache::store('array')->flush();

        // No collections/usenet_groups tables and a dropped releases table, so
        // the render raises inside its own try/catch and reports failure.
        DB::statement('DROP TABLE releases');
        $body = (new NntmuxPrometheusMetrics)->render();

        self::assertStringContainsString('nntmux_metric_cache_age_seconds 0', $body);
        self::assertNull(
            (new MetricsRenderCache)->read(),
            'Caching a failed render would hold one transient error in front of every scrape for the window.'
        );
    }

    public function test_caching_is_off_when_the_window_is_zero(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.metrics_render_cache_seconds' => 0,
        ]);
        Cache::store('array')->flush();

        $cache = new MetricsRenderCache;
        $cache->write("nntmux_demo 1\n", microtime(true));

        self::assertSame(0, $cache->ttl());
        self::assertNull($cache->read());
    }

    /**
     * @return list<string>
     */
    private function invoke(NntmuxPrometheusMetrics $metrics, string $method): array
    {
        $reflected = (new ReflectionClass($metrics))->getMethod($method);
        $reflected->setAccessible(true);

        /** @var list<string> $lines */
        $lines = $reflected->invoke($metrics);

        return $lines;
    }

    private function seedCollections(): void
    {
        DB::statement('CREATE TABLE usenet_groups (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            active INTEGER NOT NULL DEFAULT 0,
            backfill INTEGER NOT NULL DEFAULT 0,
            first_record INTEGER NOT NULL DEFAULT 0,
            first_record_postdate DATETIME NULL
        )');
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER NOT NULL,
            filecheck INTEGER NOT NULL DEFAULT 0,
            totalfiles INTEGER NOT NULL DEFAULT 0,
            collection_regexes_id INTEGER NULL
        )');

        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.active', 'active' => 1, 'backfill' => 0],
            ['id' => 2, 'name' => 'alt.backfill', 'active' => 0, 'backfill' => 1],
            ['id' => 3, 'name' => 'alt.dormant', 'active' => 0, 'backfill' => 0],
        ]);

        $rows = [];
        $id = 1;
        // alt.active: two pending, one inserted
        $rows[] = ['id' => $id++, 'groups_id' => 1, 'filecheck' => 0, 'totalfiles' => 3, 'collection_regexes_id' => 10];
        $rows[] = ['id' => $id++, 'groups_id' => 1, 'filecheck' => 0, 'totalfiles' => 1, 'collection_regexes_id' => 10];
        $rows[] = ['id' => $id++, 'groups_id' => 1, 'filecheck' => 4, 'totalfiles' => 3, 'collection_regexes_id' => 10];
        // alt.backfill: one pending
        $rows[] = ['id' => $id++, 'groups_id' => 2, 'filecheck' => 0, 'totalfiles' => 4, 'collection_regexes_id' => 11];
        // alt.dormant holds four pending collections it should not be labelled
        // for, but which the unfiltered roll-up still counts.
        for ($i = 0; $i < 4; $i++) {
            $rows[] = ['id' => $id++, 'groups_id' => 3, 'filecheck' => 0, 'totalfiles' => 2, 'collection_regexes_id' => 12];
        }

        DB::table('collections')->insert($rows);
    }

    public function test_release_metrics_expose_category_based_hashed_backlog(): void
    {
        DB::table('releases')->insert([
            ['id' => 1, 'adddate' => now(), 'ishashed' => 0, 'isrenamed' => 0, 'categories_id' => Category::OTHER_HASHED],
            ['id' => 2, 'adddate' => now(), 'ishashed' => 0, 'isrenamed' => 0, 'categories_id' => Category::OTHER_HASHED],
            ['id' => 3, 'adddate' => now(), 'ishashed' => 1, 'isrenamed' => 0, 'categories_id' => Category::MOVIE_HD],
            ['id' => 4, 'adddate' => now(), 'ishashed' => 0, 'isrenamed' => 1, 'categories_id' => Category::MOVIE_HD],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('releaseMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed"} 1', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed_category"} 2', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed_effective"} 3', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="renamed"} 1', $output);
    }

    public function test_release_metrics_work_after_legacy_ishashed_column_is_removed(): void
    {
        DB::statement('ALTER TABLE releases DROP COLUMN ishashed');

        DB::table('releases')->insert([
            ['id' => 1, 'adddate' => now(), 'isrenamed' => 0, 'categories_id' => Category::OTHER_HASHED],
            ['id' => 2, 'adddate' => now(), 'isrenamed' => 1, 'categories_id' => Category::MOVIE_HD],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('releaseMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed"} 0', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed_category"} 1', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="hashed_effective"} 1', $output);
        $this->assertStringContainsString('nntmux_releases_state_total{state="renamed"} 1', $output);
    }

    public function test_imdb_lookup_metrics_expose_reason_and_fallback_counters(): void
    {
        config([
            'cache.prefix' => 'nntmux-cache-',
            'cache.stores.redis.connection' => 'cache',
            'database.redis.options.prefix' => 'nntmux_database_',
        ]);

        /** @var MockInterface $connection */
        $connection = Mockery::mock();
        Redis::shouldReceive('keys')->never();
        Redis::shouldReceive('connection')
            ->with('cache')
            ->andReturn($connection);
        $connection->shouldReceive('scan')
            // @phpstan-ignore-next-line Mockery fluent expectations expose once() dynamically.
            ->once()
            ->with('0', ['match' => 'nntmux_database_nntmux-cache-metrics:imdb_lookup*', 'count' => 1000])
            ->andReturn(['12', [
                'nntmux_database_nntmux-cache-metrics:imdb_lookup:outcome:failed:reason:waf_block:fallback:fallback_min_interval_active:source:none',
            ]]);
        $connection->shouldReceive('scan')
            // @phpstan-ignore-next-line Mockery fluent expectations expose once() dynamically.
            ->once()
            ->with('12', ['match' => 'nntmux_database_nntmux-cache-metrics:imdb_lookup*', 'count' => 1000])
            ->andReturn(['0', [
                'nntmux_database_nntmux-cache-metrics:imdb_lookup:outcome:success:reason:none:fallback:none:source:imdbapi_dev',
            ]]);
        $connection->shouldReceive('get')
            // @phpstan-ignore-next-line Mockery fluent expectations expose with() dynamically.
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function (string $key): int {
                return str_contains($key, 'success') ? 3 : 7;
            });

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('imdbLookupMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_imdb_lookup_total{outcome="failed",reason="waf_block",fallback_reason="fallback_min_interval_active",source="none"} 7', $output);
        $this->assertStringContainsString('nntmux_imdb_lookup_total{outcome="success",reason="none",fallback_reason="none",source="imdbapi_dev"} 3', $output);
    }

    public function test_lock_metrics_scan_lock_connection_without_keys(): void
    {
        config([
            'cache.prefix' => 'nntmux-cache-',
            'cache.stores.redis.lock_connection' => 'default',
            'database.redis.options.prefix' => 'nntmux_database_',
        ]);

        /** @var MockInterface $connection */
        $connection = Mockery::mock();
        Redis::shouldReceive('keys')->never();
        Redis::shouldReceive('connection')
            ->with('default')
            ->andReturn($connection);
        $connection->shouldReceive('scan')
            // @phpstan-ignore-next-line Mockery fluent expectations expose once() dynamically.
            ->once()
            ->with('0', ['match' => 'nntmux_database_nntmux-cache-nntmux:distributed-worker:*', 'count' => 1000])
            ->andReturn(['0', [
                'nntmux_database_nntmux-cache-nntmux:distributed-worker:releases',
            ]]);
        $connection->shouldReceive('ttl')
            // @phpstan-ignore-next-line Mockery fluent expectations expose with() dynamically.
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function (string $key): int {
                return str_ends_with($key, 'releases') ? 42 : -2;
            });

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('lockMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_worker_lock_ttl_seconds{worker="releases",prefix="nntmux-cache-"} 42', $output);
    }

    public function test_external_metadata_metrics_expose_srrdb_crc_rows_and_backlog(): void
    {
        DB::statement('CREATE TABLE predb (
            id INTEGER PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            source VARCHAR(255) NOT NULL
        )');

        DB::statement('CREATE TABLE predb_crcs (
            id INTEGER PRIMARY KEY,
            predb_id INTEGER NOT NULL,
            crchash VARCHAR(8) NOT NULL,
            filesize INTEGER NOT NULL
        )');

        DB::table('predb')->insert([
            ['id' => 1, 'title' => 'Matched.Release-GRP', 'source' => 'srrdb'],
            ['id' => 2, 'title' => 'Missing.Crc-GRP', 'source' => 'srrdb'],
            ['id' => 3, 'title' => 'Other.Source-GRP', 'source' => 'xrel'],
        ]);
        DB::table('predb_crcs')->insert([
            ['id' => 1, 'predb_id' => 1, 'crchash' => 'AABBCCDD', 'filesize' => 15000000],
            ['id' => 2, 'predb_id' => 1, 'crchash' => 'EEFF0011', 'filesize' => 15000000],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('externalMetadataMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="crc_rows"} 2', $output);
        $this->assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="predb_without_crc"} 1', $output);
    }

    public function test_srrdb_counters_are_memoised_independently_of_the_render_cache(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.metrics_slow_gauge_cache_seconds' => 900,
        ]);
        Cache::store('array')->flush();
        $this->createSrrdbTables();

        $first = $this->externalMetadataOutput();
        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="crc_rows"} 2', $first);
        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="predb_without_crc"} 1', $first);

        // New rows land, but within the window neither count is re-queried.
        DB::table('predb_crcs')->insert(['id' => 3, 'predb_id' => 2, 'crchash' => '01234567', 'filesize' => 1]);

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $second = $this->externalMetadataOutput();

        self::assertSame([], array_values(array_filter(
            $statements,
            static fn (string $sql): bool => str_contains(strtolower($sql), 'count('),
        )), 'A memo hit must not re-run the predb_crcs counts.');
        self::assertSame($first, $second, 'Metric names, labels and values are unchanged on a memo hit.');
    }

    public function test_srrdb_counters_are_recomputed_every_render_when_the_memo_is_off(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.metrics_slow_gauge_cache_seconds' => 0,
        ]);
        Cache::store('array')->flush();
        $this->createSrrdbTables();

        $this->externalMetadataOutput();
        DB::table('predb_crcs')->insert(['id' => 3, 'predb_id' => 2, 'crchash' => '01234567', 'filesize' => 1]);
        $output = $this->externalMetadataOutput();

        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="crc_rows"} 3', $output);
        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="predb_without_crc"} 0', $output);
    }

    public function test_srrdb_counters_fail_open_when_the_memo_store_is_unavailable(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'missing-slow-gauge-store',
            'nntmux.metrics_slow_gauge_cache_seconds' => 900,
        ]);
        $this->createSrrdbTables();

        $output = $this->externalMetadataOutput();

        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="crc_rows"} 2', $output);
        self::assertStringContainsString('nntmux_external_metadata_total{source="srrdb",state="predb_without_crc"} 1', $output);
    }

    private function createSrrdbTables(): void
    {
        DB::statement('CREATE TABLE predb (id INTEGER PRIMARY KEY, title VARCHAR(255) NOT NULL, source VARCHAR(255) NOT NULL)');
        DB::statement('CREATE TABLE predb_crcs (id INTEGER PRIMARY KEY, predb_id INTEGER NOT NULL, crchash VARCHAR(8) NOT NULL, filesize INTEGER NOT NULL)');
        DB::table('predb')->insert([
            ['id' => 1, 'title' => 'Matched.Release-GRP', 'source' => 'srrdb'],
            ['id' => 2, 'title' => 'Missing.Crc-GRP', 'source' => 'srrdb'],
            ['id' => 3, 'title' => 'Other.Source-GRP', 'source' => 'xrel'],
        ]);
        DB::table('predb_crcs')->insert([
            ['id' => 1, 'predb_id' => 1, 'crchash' => 'AABBCCDD', 'filesize' => 15000000],
            ['id' => 2, 'predb_id' => 1, 'crchash' => 'EEFF0011', 'filesize' => 15000000],
        ]);
    }

    private function externalMetadataOutput(): string
    {
        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('externalMetadataMetrics');

        return implode("\n", $method->invoke($metrics));
    }

    public function test_collection_formation_metrics_expose_filecheck_and_pending_multifile_backlogs(): void
    {
        DB::statement('CREATE TABLE usenet_groups (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            active INTEGER DEFAULT 0,
            backfill INTEGER DEFAULT 0
        )');

        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER NOT NULL,
            totalfiles INTEGER NOT NULL,
            filecheck INTEGER NOT NULL,
            collection_regexes_id INTEGER NOT NULL
        )');

        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY,
            collections_id INTEGER NOT NULL
        )');

        DB::table('usenet_groups')->insert([
            ['id' => 5, 'name' => 'alt.binaries.blu-ray', 'active' => 1, 'backfill' => 1],
            ['id' => 6, 'name' => 'alt.binaries.lossless', 'active' => 1, 'backfill' => 1],
            ['id' => 7, 'name' => 'alt.binaries.inactive', 'active' => 0, 'backfill' => 0],
        ]);

        DB::table('collections')->insert([
            ['id' => 101, 'groups_id' => 5, 'totalfiles' => 55, 'filecheck' => 0, 'collection_regexes_id' => 88],
            ['id' => 102, 'groups_id' => 5, 'totalfiles' => 55, 'filecheck' => 0, 'collection_regexes_id' => 88],
            ['id' => 103, 'groups_id' => 5, 'totalfiles' => 55, 'filecheck' => 4, 'collection_regexes_id' => 88],
            ['id' => 201, 'groups_id' => 6, 'totalfiles' => 1, 'filecheck' => 0, 'collection_regexes_id' => -10],
            ['id' => 301, 'groups_id' => 7, 'totalfiles' => 10, 'filecheck' => 0, 'collection_regexes_id' => 88],
        ]);

        DB::table('binaries')->insert([
            ['id' => 1, 'collections_id' => 101],
            ['id' => 2, 'collections_id' => 102],
            ['id' => 3, 'collections_id' => 103],
            ['id' => 4, 'collections_id' => 103],
            ['id' => 5, 'collections_id' => 201],
            ['id' => 6, 'collections_id' => 301],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $reflection = new ReflectionClass($metrics);

        $this->assertTrue($reflection->hasMethod('collectionFormationMetrics'));

        $method = $reflection->getMethod('collectionFormationMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.binaries.blu-ray",filecheck="0"} 2', $output);
        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.binaries.blu-ray",filecheck="4"} 1', $output);
        $this->assertStringContainsString('nntmux_collections_filecheck_total{group="alt.binaries.lossless",filecheck="0"} 1', $output);
        $this->assertStringContainsString('nntmux_collections_pending_multifile_total{group="alt.binaries.blu-ray",collection_regexes_id="88"} 2', $output);
        $this->assertStringNotContainsString('alt.binaries.inactive', $output);
    }

    public function test_group_metrics_include_backfill_only_sources_without_counting_them_as_active(): void
    {
        DB::statement('CREATE TABLE usenet_groups (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            active INTEGER DEFAULT 0,
            backfill INTEGER DEFAULT 0,
            first_record INTEGER DEFAULT 0,
            first_record_postdate DATETIME NULL
        )');
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.active', 'active' => 1, 'backfill' => 1, 'first_record' => 100, 'first_record_postdate' => '2026-07-01 00:00:00'],
            ['id' => 2, 'name' => 'alt.backfill-only', 'active' => 0, 'backfill' => 1, 'first_record' => 200, 'first_record_postdate' => '2026-07-02 00:00:00'],
            ['id' => 3, 'name' => 'alt.disabled', 'active' => 0, 'backfill' => 0, 'first_record' => 300, 'first_record_postdate' => '2026-07-03 00:00:00'],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('groupMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_groups_total{state="active"} 1', $output);
        $this->assertStringContainsString('nntmux_groups_total{state="active_backfill"} 1', $output);
        $this->assertStringContainsString('nntmux_groups_total{state="backfill"} 2', $output);
        $this->assertStringContainsString('nntmux_group_first_record{group="alt.backfill-only"} 200', $output);
        $this->assertStringNotContainsString('alt.disabled', $output);
    }

    public function test_collection_lifecycle_metrics_are_aggregate_and_zero_safe(): void
    {
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER NOT NULL,
            totalfiles INTEGER NOT NULL,
            filecheck INTEGER NOT NULL,
            collection_regexes_id INTEGER NOT NULL
        )');

        DB::table('collections')->insert([
            ['id' => 1, 'groups_id' => 1, 'totalfiles' => 1, 'filecheck' => 0, 'collection_regexes_id' => 1],
            ['id' => 2, 'groups_id' => 1, 'totalfiles' => 1, 'filecheck' => 0, 'collection_regexes_id' => 1],
            ['id' => 3, 'groups_id' => 1, 'totalfiles' => 1, 'filecheck' => 4, 'collection_regexes_id' => 1],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('pipelineLifecycleMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="0",state="new",lifecycle="backlog"} 2', $output);
        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="3",state="ready_for_release",lifecycle="ready"} 0', $output);
        $this->assertStringContainsString('nntmux_collections_filecheck_lifecycle_count{filecheck="4",state="inserted",lifecycle="nzb_pending"} 1', $output);
    }

    public function test_nzb_metrics_use_direct_status_and_inserted_proxy_counts(): void
    {
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER NOT NULL,
            totalfiles INTEGER NOT NULL,
            filecheck INTEGER NOT NULL,
            collection_regexes_id INTEGER NOT NULL
        )');

        DB::table('releases')->insert([
            ['id' => 1, 'adddate' => now(), 'categories_id' => Category::MOVIE_HD, 'nzbstatus' => 0],
            ['id' => 2, 'adddate' => now(), 'categories_id' => Category::MOVIE_HD, 'nzbstatus' => 0],
            ['id' => 3, 'adddate' => now(), 'categories_id' => Category::MOVIE_HD, 'nzbstatus' => -1],
            ['id' => 4, 'adddate' => now(), 'categories_id' => Category::MOVIE_HD, 'nzbstatus' => 1],
        ]);
        DB::table('collections')->insert([
            ['id' => 1, 'groups_id' => 1, 'totalfiles' => 1, 'filecheck' => 4, 'collection_regexes_id' => 1],
            ['id' => 2, 'groups_id' => 1, 'totalfiles' => 1, 'filecheck' => 3, 'collection_regexes_id' => 1],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('nzbBacklogMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_nzb_releases_count{state="pending"} 2', $output);
        $this->assertStringContainsString('nntmux_nzb_releases_count{state="failed"} 1', $output);
        $this->assertStringContainsString('nntmux_nzb_releases_count{state="added"} 1', $output);
        $this->assertStringContainsString('nntmux_nzb_inserted_collections_count 1', $output);
    }

    public function test_worker_metrics_are_zero_safe_and_expose_selector_age_and_config(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.inline_nzb_creation' => false,
            'nntmux.distributed_nzb_limit' => 1,
            'nntmux.distributed_nzb_sleep' => 60,
            'nntmux.build_version' => '20260710-v8',
            'app.env' => 'testing',
        ]);
        Cache::store('array')->flush();

        $telemetry = new DistributedWorkerTelemetry;
        $telemetry->startRun('nzb-backlog', 1_000.0);
        $telemetry->recordItem('nzb-backlog', 'nzb', 'created', 3);
        $telemetry->recordSelectorDuration(0.125);

        $metrics = new NntmuxPrometheusMetrics($telemetry, new DistributedJobCatalog);
        $method = (new ReflectionClass($metrics))->getMethod('workerTelemetryMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics, 1_025.0));

        $this->assertStringContainsString('nntmux_worker_telemetry_available 1', $output);
        $this->assertStringContainsString('nntmux_worker_runs_total{worker="releases",outcome="success"} 0', $output);
        $this->assertStringContainsString('nntmux_worker_items_total{worker="nzb-backlog",item="nzb",result="created"} 3', $output);
        $this->assertStringNotContainsString('nntmux_worker_items_total{worker="releases",item="nzb"', $output);
        $this->assertStringContainsString('nntmux_worker_in_progress{worker="nzb-backlog"} 1', $output);
        $this->assertStringContainsString('nntmux_worker_in_progress_age_seconds{worker="nzb-backlog"} 25', $output);
        $this->assertStringContainsString('nntmux_worker_last_started_timestamp_seconds{worker="nzb-backlog"} 1000', $output);
        $this->assertStringContainsString('nntmux_worker_last_completed_timestamp_seconds{worker="nzb-backlog"} 0', $output);
        $this->assertStringContainsString('nntmux_nzb_selector_in_progress_age_seconds 25', $output);
        $this->assertStringContainsString('nntmux_nzb_selector_last_duration_seconds 0.125', $output);
        $this->assertStringNotContainsString('nntmux_worker_last_success_timestamp_seconds{worker="per-group"}', $output);
        $this->assertStringContainsString('nntmux_worker_in_progress_stale{worker="nzb-backlog"} 0', $output);
    }

    public function test_worker_metrics_suppress_in_progress_markers_older_than_the_maximum_lock(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.distributed_lock_seconds' => 900,
            'nntmux.distributed_long_lock_seconds' => 3600,
        ]);
        Cache::store('array')->flush();
        $telemetry = new DistributedWorkerTelemetry;
        $telemetry->startRun('irc', 1_000.0);

        $metrics = new NntmuxPrometheusMetrics($telemetry, new DistributedJobCatalog);
        $method = (new ReflectionClass($metrics))->getMethod('workerTelemetryMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics, 5_000.0));

        self::assertStringContainsString('nntmux_worker_in_progress{worker="irc"} 0', $output);
        self::assertStringContainsString('nntmux_worker_in_progress_age_seconds{worker="irc"} 0', $output);
        self::assertStringContainsString('nntmux_worker_in_progress_stale{worker="irc"} 1', $output);
    }

    public function test_worker_metrics_omit_redis_derived_samples_when_telemetry_is_unavailable(): void
    {
        config(['nntmux.distributed_lock_store' => 'missing-worker-telemetry-store']);

        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
        );
        $method = (new ReflectionClass($metrics))->getMethod('workerTelemetryMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics, 1_025.0));

        $this->assertStringContainsString('nntmux_worker_telemetry_available 0', $output);
        $this->assertStringNotContainsString('nntmux_worker_runs_total{', $output);
        $this->assertStringNotContainsString('nntmux_worker_items_total{', $output);
        $this->assertStringNotContainsString('nntmux_worker_last_success_timestamp_seconds{', $output);
        $this->assertDoesNotMatchRegularExpression('/^nntmux_nzb_selector_last_duration_seconds /m', $output);
    }

    public function test_split_collection_metrics_are_zero_safe_and_fixed_cardinality(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.split_collection_reconcile_groups' => [
                'alt.binaries.hdtv.tv-episodes',
                'alt.binaries.movies.dvd',
            ],
        ]);
        Cache::store('array')->flush();
        $telemetry = new SplitCollectionTelemetry;
        $telemetry->record([
            'alt.binaries.hdtv.tv-episodes' => ['dynamic_eligible_shadow' => 3],
        ]);

        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
            $telemetry,
        );
        $method = (new ReflectionClass($metrics))->getMethod('splitCollectionTelemetryMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        self::assertStringContainsString('nntmux_split_collection_pair_xref_telemetry_available 1', $output);
        self::assertStringContainsString(
            'nntmux_split_collection_pair_xref_decisions_total{group="alt.binaries.hdtv.tv-episodes",result="dynamic_eligible_shadow"} 3',
            $output,
        );
        self::assertStringContainsString(
            'nntmux_split_collection_pair_xref_decisions_total{group="alt.binaries.movies.dvd",result="dynamic_accept"} 0',
            $output,
        );
        self::assertStringNotContainsString('collection_id=', $output);
    }

    public function test_junk_filter_counter_is_zero_safe_and_bounded_to_the_enforce_allowlist(): void
    {
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.ingest_junk_filter_enforce_groups' => ['alt.binaries.boneless'],
        ]);
        Cache::store('array')->flush();
        $telemetry = new IngestJunkFilterTelemetry;
        $telemetry->record('alt.binaries.boneless', 'enforce', 9000);
        $telemetry->record('other', 'shadow', 12);
        $telemetry->record('alt.binaries.boneless', 'shadow', 700, 'sha1_subject');
        $telemetry->record('alt.binaries.boneless', 'shadow', 300, 'rotating_slot');
        $telemetry->record('alt.binaries.boneless', 'shadow', 5, 'made_up_rule');

        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
            new SplitCollectionTelemetry,
            junkFilterTelemetry: $telemetry,
        );
        $method = (new ReflectionClass($metrics))->getMethod('junkFilterTelemetryMetrics');
        $output = implode("\n", $method->invoke($metrics));

        self::assertStringContainsString('nntmux_ingest_junk_filter_telemetry_available 1', $output);
        // poster_slot carries the pre-rule counts unchanged.
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="alt.binaries.boneless",mode="enforce",rule="poster_slot"} 9000', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="alt.binaries.boneless",mode="shadow",rule="poster_slot"} 0', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="other",mode="shadow",rule="poster_slot"} 12', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="alt.binaries.boneless",mode="shadow",rule="sha1_subject"} 700', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="alt.binaries.boneless",mode="shadow",rule="rotating_slot"} 300', $output);
        self::assertStringNotContainsString('made_up_rule', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="other",mode="shadow",rule="invalid_poster_bigset"} 0', $output);
        // 4 rules x (allowlist + other) x 2 modes.
        self::assertSame(16, substr_count($output, "\nnntmux_ingest_junk_filtered_total{"));
    }

    /**
     * Prod v326 (2026-12-13 07:21 UTC): ENFORCE_GROUPS=boneless,aviation was
     * set on nntmux-worker-binaries only. The worker recorded 87,680
     * invalid_poster_bigset shadow articles under the aviation key, but the
     * nntmux-metrics pod (allowlist = boneless) never read it, so the series
     * did not exist. The exporter must also export groups the writers
     * registered.
     */
    public function test_junk_filter_exports_groups_the_writer_allowlisted_when_the_exporter_env_lacks_them(): void
    {
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
        IngestJunkFilterTelemetry::resetRegistrationMemo();

        // Writer side (binaries worker env).
        $headers = [];
        for ($i = 0; $i < 40; $i++) {
            $token = substr(strtr(base64_encode(random_bytes(24)), '+/=', 'aBc'), 0, 28);
            $headers[] = [
                'Number' => (string) (355881700 + $i),
                'Subject' => $token.' yEnc ('.random_int(1, 7490).'/7490)',
                'From' => 'd194def82cd49752 <8ec2149a80dd8e977ad7f824860c1a30@invalid.invalid>',
                'Date' => 'Sun, 13 Dec 2026 07:16:23 +0000',
                'Message-ID' => '<'.$i.'@example>',
                'Bytes' => 740315,
            ];
        }
        $blacklist = new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return false;
            }
        };
        $parser = new HeaderParser($blacklist, null, 'enforce', 5, ['alt.binaries.boneless', 'a.b.multimedia.aviation'], new IngestJunkFilterTelemetry, 'enforce', null, 'shadow');
        $result = $parser->parse($headers, 'a.b.multimedia.aviation');
        self::assertSame(['invalid_poster_bigset' => 40], $result['junkFilteredByRule']);

        // Exporter side (nntmux-metrics env: allowlist unset => boneless).
        config(['nntmux.ingest_junk_filter_enforce_groups' => ['alt.binaries.boneless']]);
        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
            new SplitCollectionTelemetry,
            junkFilterTelemetry: new IngestJunkFilterTelemetry,
        );
        $method = (new ReflectionClass($metrics))->getMethod('junkFilterTelemetryMetrics');
        $output = implode("\n", $method->invoke($metrics));

        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="a.b.multimedia.aviation",mode="shadow",rule="invalid_poster_bigset"} 40', $output);
        self::assertStringContainsString('nntmux_ingest_junk_filtered_total{group="alt.binaries.boneless",mode="shadow",rule="invalid_poster_bigset"} 0', $output);
        // 4 rules x (boneless + aviation + other) x 2 modes.
        self::assertSame(24, substr_count($output, "\nnntmux_ingest_junk_filtered_total{"));
    }

    public function test_junk_filter_group_registry_is_bounded_and_never_holds_other(): void
    {
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
        IngestJunkFilterTelemetry::resetRegistrationMemo();
        $telemetry = new IngestJunkFilterTelemetry;

        $telemetry->record('other', 'shadow', 3);
        for ($i = 0; $i < IngestJunkFilterTelemetry::MAX_LABELLED_GROUPS + 5; $i++) {
            $telemetry->record(\sprintf('alt.binaries.g%02d', $i), 'shadow', 1);
        }
        $telemetry->record('Alt.Binaries.G00', 'shadow', 1);
        Cache::store('array')->forever('metrics:ingest_junk_filter:groups', array_merge(
            Cache::store('array')->get('metrics:ingest_junk_filter:groups'),
            ['other', 'bad group!', 42],
        ));

        $groups = $telemetry->registeredGroups();
        self::assertCount(IngestJunkFilterTelemetry::MAX_LABELLED_GROUPS, $groups);
        self::assertNotContains('other', $groups);
        self::assertNotContains('bad group!', $groups);
        self::assertContains('alt.binaries.g00', $groups);
        self::assertNotContains(\sprintf('alt.binaries.g%02d', IngestJunkFilterTelemetry::MAX_LABELLED_GROUPS), $groups);
    }

    public function test_build_and_nzb_worker_config_are_exported_without_dynamic_labels(): void
    {
        config([
            'app.env' => 'production',
            'nntmux.build_version' => '20260710-v8',
            'nntmux.inline_nzb_creation' => false,
            'nntmux.distributed_nzb_limit' => 2,
            'nntmux.distributed_nzb_sleep' => 45,
            'nntmux.distributed_nzb_scan_cap' => 5000,
            'nntmux.distributed_nzb_lock_seconds' => 7200,
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('buildConfigMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_build_info{version="20260710-v8",environment="production"} 1', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_config_info{inline_creation="disabled"} 1', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_batch_limit 2', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_batch_limit_cap 0', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_sleep_seconds 45', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_scan_cap 5000', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_lock_seconds 7200', $output);
    }

    /**
     * The batch-limit gauge reported the configured default, which is not what
     * the lane runs: an orchestrator lease replaces it with
     * orchestrator_nzb_limit clamped to 5..20. It now reports the capped
     * ceiling, and the cap gauge says whether that number is a ceiling at all.
     * Cap gauge below the batch limit is the "a lease can raise this" signal.
     */
    public function test_config_metrics_report_the_capped_nzb_batch_ceiling(): void
    {
        config([
            'nntmux.distributed_nzb_limit' => 20,
            'nntmux.distributed_nzb_limit_max' => 1,
        ]);
        $method = (new ReflectionClass($metrics = new NntmuxPrometheusMetrics))->getMethod('buildConfigMetrics');
        $method->setAccessible(true);

        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_nzb_worker_batch_limit 1', $output);
        $this->assertStringContainsString('nntmux_nzb_worker_batch_limit_cap 1', $output);
    }

    public function test_orchestrator_metrics_export_the_zero_write_shadow_snapshot(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.high_watermarks.parts' => 1_000,
        ]);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::table('settings')->insert([
            ['name' => 'orchestrator_bf_qty', 'value' => '200000'],
            ['name' => 'orchestrator_cf_permit', 'value' => '0'],
            ['name' => 'orchestrator_cf_claimed', 'value' => '17'],
            ['name' => 'orchestrator_cf_completed', 'value' => '16'],
            ['name' => 'orchestrator_cf_failed', 'value' => '0'],
            ['name' => 'orchestrator_cf_issued_at', 'value' => (string) (time() - 100)],
            ['name' => 'orchestrator_cf_blocks', 'value' => 'alt.one:1-10000,alt.two:1-10000'],
            ['name' => 'orchestrator_cf_halt', 'value' => '0'],
            ['name' => 'orchestrator_cf_group', 'value' => 'alt.test'],
        ]);
        Cache::store('array')->flush();
        Cache::store('array')->forever(WorkerControlStateStore::DECISION_KEY, [
            'mode' => 'shadow',
            'profile' => 'balanced',
            'observed_at' => time() - 10,
            'backfill_permitted' => true,
            'eligible_nzbs' => 0,
            'qualified_supply' => ['starved' => true, 'release_yield_per_minute' => 0.25],
            'schedulable_backlogs' => ['parts' => 8, 'binaries' => 9, 'collections' => 10, 'releases' => 4, 'nzbs' => 0],
            'body_recovery_queue' => 17,
            'collection_backlogs' => ['total' => 70, 'ordinary' => 30, 'body_recovery_sources' => 40],
            'database_contention' => [
                'row_lock_waits' => 1868,
                'row_lock_delta' => 2,
                'instant_rate_per_minute' => 2.6,
                'window_rate_per_minute' => 1.5,
                'admission_blocked' => false,
                'hard_breach_at' => 0,
                'current_wait_started_at' => 0,
                'admission_safe' => true,
            ],
            'backlogs' => ['parts' => 100, 'binaries' => 20, 'collections' => 30, 'collections_total' => 70, 'recovery_sources' => 40, 'releases' => 4, 'nzbs' => 50],
            'rates_per_minute' => ['parts' => 1.5, 'collections_total' => -2.0, 'recovery_sources' => -2.0],
            'ewma_per_minute' => ['parts' => 0.5, 'collections_total' => -1.0, 'recovery_sources' => -1.0],
            'oldest_age_seconds' => ['binaries' => 11, 'collections' => 12, 'recovery_sources' => 15, 'releases' => 13, 'nzbs' => 14],
            'backfill_target' => ['group' => 'alt.test', 'cursor' => 12345, 'quantity' => 200000],
        ]);
        $store = new WorkerControlStateStore;
        $store->recordBackfillYield('alt.test', 10_000, 5, time());
        $store->storeState(new ControlState(ineffectiveBackfillPermitsByTarget: ['alt.test' => 1]));

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_orchestrator_mode_info{mode="shadow"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_profile_info{profile="balanced"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_backlog{stage="parts"} 100', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_rate_per_minute{stage="parts",estimator="ewma"} 0.5', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_projected_runway_minutes{stage="parts"} 1800', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_oldest_age_seconds{stage="nzbs"} 14', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_policy_permitted 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_body_recovery_queue 17', $output);
        $this->assertStringContainsString('nntmux_orchestrator_qualified_supply_starved 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_release_yield_per_minute 0.25', $output);
        $this->assertStringContainsString('nntmux_orchestrator_release_yield_known 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_schedulable_backlog{stage="parts"} 8', $output);
        $this->assertStringContainsString('nntmux_orchestrator_collection_backlog{scope="total"} 70', $output);
        $this->assertStringContainsString('nntmux_orchestrator_collection_backlog{scope="ordinary"} 30', $output);
        $this->assertStringContainsString('nntmux_orchestrator_collection_backlog{scope="body_recovery_sources"} 40', $output);
        $this->assertStringContainsString('nntmux_orchestrator_database_row_lock_waits 1868', $output);
        $this->assertStringContainsString('nntmux_orchestrator_database_row_lock_delta 2', $output);
        $this->assertStringContainsString('nntmux_orchestrator_database_row_lock_instant_rate_per_minute 2.6', $output);
        $this->assertStringContainsString('nntmux_orchestrator_database_row_lock_window_rate_per_minute 1.5', $output);
        $this->assertStringContainsString('nntmux_orchestrator_database_admission_safe 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_backlog{stage="collections_total"} 70', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_backlog{stage="recovery_sources"} 40', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_rate_per_minute{stage="recovery_sources",estimator="instant"} -2', $output);
        $this->assertStringContainsString('nntmux_orchestrator_stage_oldest_age_seconds{stage="recovery_sources"} 15', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_permit_quantity 200000', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_target_info{group="alt.test"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_planned_quantity{group="alt.test"} 200000', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_yield_nzbs_per_10k{group="alt.test"} 5', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_yield_attempts{group="alt.test"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_target_ineffective_permits{group="alt.test"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_backfill_target_locked{group="alt.test"} 0', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_permit 0', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_claim_in_progress 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_claim_age_seconds 100', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_quarantined_windows 2', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_halted 0', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_target_info{group="alt.test"} 1', $output);
    }

    public function test_an_unmeasurable_release_yield_stays_exported_as_zero_but_flagged_unknown(): void
    {
        // The yield gauge must never vanish: alerts read it, and an absent series
        // would silently stop evaluating them. Export 0 and flag it instead.
        config(['nntmux.orchestrator.state_store' => 'array']);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        Cache::store('array')->flush();
        Cache::store('array')->forever(WorkerControlStateStore::DECISION_KEY, [
            'mode' => 'shadow',
            'profile' => 'balanced',
            'observed_at' => time() - 10,
            'qualified_supply' => ['starved' => true, 'release_yield_per_minute' => null],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_orchestrator_release_yield_per_minute 0', $output);
        $this->assertStringContainsString('nntmux_orchestrator_release_yield_known 0', $output);
    }

    public function test_persisted_fail_safe_overrides_a_stale_redis_decision(): void
    {
        config(['nntmux.orchestrator.state_store' => 'array']);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::table('settings')->insert([
            ['name' => 'orchestrator_mode', 'value' => 'failsafe'],
            ['name' => 'orchestrator_profile', 'value' => 'fail_safe'],
        ]);
        Cache::store('array')->flush();
        Cache::store('array')->forever(WorkerControlStateStore::DECISION_KEY, [
            'mode' => 'active',
            'profile' => 'balanced',
            'observed_at' => time() - 20,
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_orchestrator_mode_info{mode="failsafe"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_profile_info{profile="fail_safe"} 1', $output);
    }

    public function test_expired_cached_decision_does_not_publish_current_pipeline_gauges(): void
    {
        config([
            'nntmux.orchestrator.state_store' => 'array',
            'nntmux.orchestrator.snapshot_max_age_seconds' => 180,
        ]);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::table('settings')->insert([
            ['name' => 'orchestrator_mode', 'value' => 'active'],
            ['name' => 'orchestrator_profile', 'value' => 'drain'],
        ]);
        Cache::store('array')->flush();
        Cache::store('array')->forever(WorkerControlStateStore::DECISION_KEY, [
            'mode' => 'active',
            'profile' => 'balanced',
            'observed_at' => time() - 181,
            'eligible_nzbs' => 42,
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        self::assertStringContainsString('nntmux_orchestrator_profile_info{profile="drain"} 1', $output);
        self::assertStringContainsString('nntmux_orchestrator_snapshot_fresh 0', $output);
        self::assertStringNotContainsString('nntmux_orchestrator_eligible_nzbs', $output);
    }

    public function test_orchestrator_metrics_export_shadow_refresh_ledger_state(): void
    {
        config([
            'nntmux.orchestrator.current_forward_refresh_enabled' => true,
            'nntmux.orchestrator.current_forward_ledger_issuance_enabled' => true,
        ]);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::statement('CREATE TABLE current_forward_sources (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            last_audited_at DATETIME NULL
        )');
        DB::statement('CREATE TABLE current_forward_windows (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL
        )');
        DB::statement('CREATE TABLE current_forward_window_verifications (
            id INTEGER PRIMARY KEY,
            window_id INTEGER NOT NULL
        )');
        DB::table('current_forward_sources')->insert([
            ['id' => 1, 'state' => 'READY', 'last_audited_at' => now()->subSeconds(30)],
            ['id' => 2, 'state' => 'PROBATION', 'last_audited_at' => null],
        ]);
        DB::table('current_forward_windows')->insert([
            [
                'id' => 1,
                'state' => 'AUDITED',
                'created_at' => now()->subSeconds(30),
            ],
            [
                'id' => 2,
                'state' => 'QUARANTINED',
                'created_at' => now()->subSeconds(60),
            ],
        ]);
        DB::table('current_forward_window_verifications')->insert([
            'id' => 1,
            'window_id' => 1,
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_enabled 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_ledger_issuance_enabled 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_schema_ready 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_sources{state="ready"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_sources{state="probation"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_windows{state="audited"} 1', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_windows{state="quarantined"} 1', $output);
        $this->assertMatchesRegularExpression(
            '/nntmux_orchestrator_current_forward_last_quarantined_timestamp_seconds [1-9][0-9]{9}/',
            $output,
        );
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_unresolved_age_seconds 0', $output);
        $this->assertStringContainsString('nntmux_orchestrator_current_forward_refresh_verifications 1', $output);
    }

    public function test_continuation_root_uses_deadline_metric_without_aging_generic_settlement_alert(): void
    {
        config(['nntmux.orchestrator.current_forward_continuation_enabled' => true]);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::statement('CREATE TABLE current_forward_sources (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            last_audited_at DATETIME NULL
        )');
        DB::statement('CREATE TABLE current_forward_windows (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            chain_root_id INTEGER NULL,
            offered_at DATETIME NULL,
            claimed_at DATETIME NULL,
            ingested_at DATETIME NULL,
            attribution_started_at DATETIME NULL,
            continuation_deadline_at DATETIME NULL,
            updated_at DATETIME NOT NULL
        )');
        DB::table('current_forward_sources')->insert([
            'id' => 1,
            'state' => 'READY',
            'last_audited_at' => now(),
        ]);
        DB::table('current_forward_windows')->insert([
            'id' => 1,
            'state' => 'CONTINUATION_PENDING',
            'chain_root_id' => 1,
            'attribution_started_at' => now()->subMinutes(40),
            'continuation_deadline_at' => now()->addMinutes(80),
            'updated_at' => now()->subMinutes(40),
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString(
            'nntmux_orchestrator_current_forward_refresh_windows{state="continuation_pending"} 1',
            $output,
        );
        $this->assertStringContainsString(
            'nntmux_orchestrator_current_forward_refresh_unresolved_age_seconds 0',
            $output,
        );
        $this->assertMatchesRegularExpression(
            '/nntmux_orchestrator_current_forward_continuation_deadline_remaining_seconds 4[78][0-9]{2}/',
            $output,
        );
    }

    public function test_active_continuation_child_still_ages_generic_settlement_alert(): void
    {
        config(['nntmux.orchestrator.current_forward_continuation_enabled' => true]);
        DB::statement('CREATE TABLE settings (name VARCHAR PRIMARY KEY, value TEXT NULL)');
        DB::statement('CREATE TABLE current_forward_sources (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            last_audited_at DATETIME NULL
        )');
        DB::statement('CREATE TABLE current_forward_windows (
            id INTEGER PRIMARY KEY,
            state VARCHAR(32) NOT NULL,
            chain_root_id INTEGER NULL,
            offered_at DATETIME NULL,
            claimed_at DATETIME NULL,
            ingested_at DATETIME NULL,
            attribution_started_at DATETIME NULL,
            continuation_deadline_at DATETIME NULL,
            updated_at DATETIME NOT NULL
        )');
        DB::table('current_forward_sources')->insert([
            'id' => 1,
            'state' => 'READY',
            'last_audited_at' => now(),
        ]);
        DB::table('current_forward_windows')->insert([
            [
                'id' => 1,
                'state' => 'CONTINUATION_PENDING',
                'chain_root_id' => 1,
                'attribution_started_at' => now()->subMinutes(40),
                'continuation_deadline_at' => now()->addMinutes(80),
                'updated_at' => now()->subMinutes(40),
            ],
            [
                'id' => 2,
                'state' => 'ATTRIBUTING',
                'chain_root_id' => 1,
                'attribution_started_at' => now()->subMinutes(31),
                'continuation_deadline_at' => now()->addMinutes(80),
                'updated_at' => now()->subMinutes(31),
            ],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('orchestratorMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertMatchesRegularExpression(
            '/nntmux_orchestrator_current_forward_refresh_unresolved_age_seconds 18[5-7][0-9]/',
            $output,
        );
    }

    public function test_body_recovery_claim_metrics_split_ready_claimed_expired_and_exhausted_rows(): void
    {
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR NOT NULL)');
        DB::statement('CREATE TABLE missed_parts (
            id INTEGER PRIMARY KEY,
            groups_id INTEGER NOT NULL,
            attempts INTEGER NOT NULL,
            recovery_kind VARCHAR(32) NULL,
            claim_token VARCHAR(64) NULL,
            claim_expires_at DATETIME NULL
        )');
        DB::table('usenet_groups')->insert(['id' => 5, 'name' => 'alt.binaries.lossless']);
        DB::table('missed_parts')->insert([
            ['id' => 1, 'groups_id' => 5, 'attempts' => 0, 'recovery_kind' => 'body_preamble', 'claim_token' => null, 'claim_expires_at' => null],
            ['id' => 2, 'groups_id' => 5, 'attempts' => 1, 'recovery_kind' => 'body_preamble', 'claim_token' => 'active', 'claim_expires_at' => now()->addMinute()],
            ['id' => 3, 'groups_id' => 5, 'attempts' => 2, 'recovery_kind' => 'body_preamble', 'claim_token' => 'expired', 'claim_expires_at' => now()->subMinute()],
            ['id' => 4, 'groups_id' => 5, 'attempts' => 3, 'recovery_kind' => 'body_preamble', 'claim_token' => null, 'claim_expires_at' => null],
            ['id' => 5, 'groups_id' => 5, 'attempts' => 1, 'recovery_kind' => 'body_preamble', 'claim_token' => null, 'claim_expires_at' => now()->addMinute()],
        ]);

        $metrics = new NntmuxPrometheusMetrics;
        $method = (new ReflectionClass($metrics))->getMethod('bodyRecoveryClaimMetrics');
        $method->setAccessible(true);
        $output = implode("\n", $method->invoke($metrics));

        $this->assertStringContainsString('nntmux_body_recovery_rows{group="alt.binaries.lossless",state="ready"} 1', $output);
        $this->assertStringContainsString('nntmux_body_recovery_rows{group="alt.binaries.lossless",state="cooling"} 1', $output);
        $this->assertStringContainsString('nntmux_body_recovery_rows{group="alt.binaries.lossless",state="claimed"} 1', $output);
        $this->assertStringContainsString('nntmux_body_recovery_rows{group="alt.binaries.lossless",state="expired"} 1', $output);
        $this->assertStringContainsString('nntmux_body_recovery_rows{group="alt.binaries.lossless",state="exhausted"} 1', $output);
    }
}
