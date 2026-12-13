<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReindexReleaseJob;
use App\Services\Distributed\DistributedJobCatalog;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use App\Services\Metrics\MetricsRenderCache;
use App\Services\Metrics\NntmuxPrometheusMetrics;
use App\Services\Metrics\SlowGaugeCache;
use App\Services\Metrics\SplitCollectionTelemetry;
use App\Services\Search\Drivers\ManticoreSearchDriver;
use App\Services\Search\Support\SearchIndexBreaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Manticoresearch\Client;
use Manticoresearch\Exceptions\ConnectionException;
use Manticoresearch\Exceptions\ResponseException;
use Manticoresearch\Request;
use Manticoresearch\Response;
use Manticoresearch\Table;
use Mockery;
use Mockery\MockInterface;
use ReflectionClass;
use Tests\TestCase;

/**
 * releases_rt went NOT SERVING after an upgrade and every release write then
 * failed with "table 'releases_rt' absent", slept 100 ms, retried, and queued
 * up to three ReindexReleaseJobs: ~331 failed jobs/min for weeks. A permanent
 * schema error must trip a shared breaker instead; a timeout must not.
 */
class ManticoreMissingTableBreakerTest extends TestCase
{
    private const string TABLE = 'releases_rt';

    private const array RELEASE = ['id' => 4242, 'name' => 'a', 'searchname' => 'a', 'fromname' => 'p', 'categories_id' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        config(['search.breaker.enabled' => true, 'search.breaker.ttl_seconds' => 300]);
    }

    private function absent(): ResponseException
    {
        return new ResponseException(new Request, new Response(['error' => ['type' => 'action_request_validation_exception', 'reason' => "table '".self::TABLE."' absent"]]));
    }

    /**
     * @return array{0: ManticoreSearchDriver, 1: MockInterface&Table}
     */
    private function driver(): array
    {
        $driver = new ManticoreSearchDriver(['host' => '127.0.0.1', 'port' => 9308, 'indexes' => ['releases' => self::TABLE]]);
        $table = Mockery::mock(Table::class);
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('table')->with(self::TABLE)->andReturn($table);
        $driver->manticoreSearch = $client;

        return [$driver, $table];
    }

    private function breaker(): SearchIndexBreaker
    {
        return new SearchIndexBreaker;
    }

    public function test_absent_table_trips_without_sleep_retry_or_reindex_job(): void
    {
        [$driver, $table] = $this->driver();
        $table->shouldReceive('replaceDocument')->once()->andThrow($this->absent());

        $started = microtime(true);
        $driver->insertRelease(self::RELEASE);

        self::assertLessThan(0.09, microtime(true) - $started, 'no 100 ms retry sleep on a permanent error');
        Queue::assertNothingPushed();
        self::assertTrue($this->breaker()->snapshot(self::TABLE)['tripped']);
    }

    public function test_connection_timeout_does_not_trip_and_keeps_the_retry_path(): void
    {
        [$driver, $table] = $this->driver();
        // ConnectionException is not retried in-process (pre-existing); the job is the retry.
        $table->shouldReceive('replaceDocument')->once()->andThrow(new ConnectionException('Operation timed out after 5001 milliseconds'));

        $driver->insertRelease(self::RELEASE);

        Queue::assertPushed(ReindexReleaseJob::class, 1);
        self::assertFalse($this->breaker()->snapshot(self::TABLE)['tripped']);
    }

    public function test_writes_are_skipped_and_counted_while_tripped(): void
    {
        [$driver, $table] = $this->driver();
        $table->shouldReceive('replaceDocument')->once()->andThrow($this->absent());
        $table->shouldNotReceive('deleteDocument');
        $table->shouldNotReceive('describe');

        $driver->insertRelease(self::RELEASE);
        $driver->insertRelease(self::RELEASE);
        $driver->updateRelease(4242);
        $driver->deleteRelease(4242);

        Queue::assertNothingPushed();
        self::assertSame(3, $this->breaker()->snapshot(self::TABLE)['skipped']);
    }

    public function test_reprobe_after_ttl_closes_the_breaker_and_logs_the_repopulate_once(): void
    {
        [$driver, $table] = $this->driver();
        $table->shouldReceive('replaceDocument')->once()->andThrow($this->absent());
        $driver->insertRelease(self::RELEASE);

        $this->travel(301)->seconds();
        Log::spy();
        $table->shouldReceive('describe')->once()->andReturn(['data' => [['Field' => 'id']]]);
        $table->shouldReceive('replaceDocument')->twice()->andReturn(['result' => 'ok']);

        $driver->insertRelease(self::RELEASE);
        $driver->insertRelease(self::RELEASE);

        self::assertFalse($this->breaker()->snapshot(self::TABLE)['tripped']);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'served again')
                && $context['run'] === SearchIndexBreaker::REPOPULATE_COMMAND,
        );
    }

    public function test_reprobe_on_a_still_missing_table_stays_open_for_another_ttl(): void
    {
        [$driver, $table] = $this->driver();
        $table->shouldReceive('replaceDocument')->once()->andThrow($this->absent());
        $driver->insertRelease(self::RELEASE);

        $this->travel(301)->seconds();
        $table->shouldReceive('describe')->once()->andThrow($this->absent());

        $driver->insertRelease(self::RELEASE);
        $driver->insertRelease(self::RELEASE);

        self::assertTrue($this->breaker()->snapshot(self::TABLE)['tripped']);
        self::assertSame(2, $this->breaker()->snapshot(self::TABLE)['skipped']);
    }

    public function test_disabled_breaker_keeps_the_old_behaviour(): void
    {
        config(['search.breaker.enabled' => false]);
        [$driver, $table] = $this->driver();
        $table->shouldReceive('replaceDocument')->twice()->andThrow($this->absent());

        $driver->insertRelease(self::RELEASE);

        Queue::assertPushed(ReindexReleaseJob::class, 1);
        self::assertFalse($this->breaker()->snapshot(self::TABLE)['tripped']);
    }

    public function test_permanent_error_classifier(): void
    {
        self::assertTrue(SearchIndexBreaker::isPermanentSchemaError($this->absent()));
        self::assertTrue(SearchIndexBreaker::isPermanentSchemaError(new \RuntimeException("unknown table 'releases_rt' in delete request")));
        self::assertTrue(SearchIndexBreaker::isPermanentSchemaError(new \RuntimeException('unknown local table(s) releases_rt')));
        self::assertFalse(SearchIndexBreaker::isPermanentSchemaError(new ConnectionException('Connection refused')));
        self::assertFalse(SearchIndexBreaker::isPermanentSchemaError(new \RuntimeException('Operation timed out')));
    }

    public function test_exporter_reports_availability_and_skip_counter(): void
    {
        config(['search.default' => 'manticore']);
        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
            new SplitCollectionTelemetry,
            new MetricsRenderCache,
            new SlowGaugeCache,
            new IngestJunkFilterTelemetry,
            $this->breaker(),
        );
        $method = (new ReflectionClass($metrics))->getMethod('searchIndexMetrics');

        $healthy = implode("\n", $method->invoke($metrics));
        self::assertStringContainsString('nntmux_search_index_available{table="releases_rt"} 1', $healthy);

        $this->breaker()->trip(self::TABLE, $this->absent());
        $this->breaker()->recordSkipped(self::TABLE);
        $this->breaker()->recordSkipped(self::TABLE);
        Cache::increment('search:index:failures:releases');

        $tripped = implode("\n", $method->invoke($metrics));
        self::assertStringContainsString('nntmux_search_index_available{table="releases_rt"} 0', $tripped);
        self::assertStringContainsString('nntmux_search_index_reindex_total{table="releases_rt",outcome="skipped"} 2', $tripped);
        self::assertStringContainsString('nntmux_search_index_reindex_total{table="releases_rt",outcome="failed"} 1', $tripped);
    }
}
