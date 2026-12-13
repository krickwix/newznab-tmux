<?php

declare(strict_types=1);

namespace Tests\Unit\Runners;

use App\Services\AdditionalProcessing\AdditionalProcessingOrchestrator;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class PostProcessGuidMultiBucketTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Resolving the artisan kernel builds every command; some constructors
        // read settings, so give them an empty table.
        DB::statement('CREATE TABLE IF NOT EXISTS settings (name VARCHAR(255) PRIMARY KEY, value TEXT NULL)');
    }

    public function test_single_char_runs_one_bucket(): void
    {
        $orchestrator = Mockery::mock(AdditionalProcessingOrchestrator::class);
        $orchestrator->shouldReceive('start')->once()->with('', 'a');
        $orchestrator->shouldReceive('finish')->once();
        $this->app->instance(AdditionalProcessingOrchestrator::class, $orchestrator);

        $this->artisan('postprocess:guid', ['type' => 'additional', 'guid' => 'a'])->assertExitCode(0);
    }

    public function test_char_list_runs_buckets_serially_in_one_process(): void
    {
        $seen = [];
        $orchestrator = Mockery::mock(AdditionalProcessingOrchestrator::class);
        $orchestrator->shouldReceive('start')->times(3)->andReturnUsing(function (string $group, string $char) use (&$seen): void {
            $seen[] = $char;
        });
        $orchestrator->shouldReceive('finish')->times(3);
        $this->app->instance(AdditionalProcessingOrchestrator::class, $orchestrator);

        $this->artisan('postprocess:guid', ['type' => 'additional', 'guid' => '0,3,a'])->assertExitCode(0);

        $this->assertSame(['0', '3', 'a'], $seen);
    }

    public function test_a_failing_bucket_does_not_stop_the_rest_but_fails_the_run(): void
    {
        $seen = [];
        $orchestrator = Mockery::mock(AdditionalProcessingOrchestrator::class);
        $orchestrator->shouldReceive('start')->times(2)->andReturnUsing(function (string $group, string $char) use (&$seen): void {
            $seen[] = $char;
            if ($char === '0') {
                throw new \RuntimeException('boom');
            }
        });
        $orchestrator->shouldReceive('finish')->times(2);
        $this->app->instance(AdditionalProcessingOrchestrator::class, $orchestrator);

        $this->artisan('postprocess:guid', ['type' => 'additional', 'guid' => '0,1'])->assertExitCode(1);

        $this->assertSame(['0', '1'], $seen);
    }

    public function test_invalid_char_in_list_is_rejected_before_any_work(): void
    {
        $orchestrator = Mockery::mock(AdditionalProcessingOrchestrator::class);
        $orchestrator->shouldNotReceive('start');
        $this->app->instance(AdditionalProcessingOrchestrator::class, $orchestrator);

        $this->artisan('postprocess:guid', ['type' => 'additional', 'guid' => '0,z'])
            ->expectsOutput('GUID character must be a-f or 0-9.')
            ->assertExitCode(1);
    }
}
