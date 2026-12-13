<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Releases\ReleasePump;
use App\Services\Runners\ReleasesRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReleasesRunnerInProcessTest extends TestCase
{
    #[DataProvider('modeValues')]
    public function test_runner_mode_defaults_to_in_process_unless_spawn_is_configured(mixed $configured, string $expected): void
    {
        config(['nntmux.releases_runner_mode' => $configured]);

        self::assertSame($expected, ReleasesRunner::releasesRunnerMode());
    }

    /** @return array<string, array{mixed, string}> */
    public static function modeValues(): array
    {
        return [
            'spawn' => ['spawn', 'spawn'],
            'inprocess' => ['inprocess', 'inprocess'],
            'unknown' => ['fork', 'inprocess'],
            'blank' => ['', 'inprocess'],
            'missing' => [null, 'inprocess'],
        ];
    }

    public function test_config_file_parses_the_env_switch_tolerantly(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../config/nntmux.php');

        self::assertStringContainsString(
            "'releases_runner_mode' => strtolower(trim((string) env('NNTMUX_RELEASES_RUNNER_MODE', ''))) === 'spawn' ? 'spawn' : 'inprocess',",
            $source,
        );
    }

    public function test_every_group_runs_in_process_and_one_failure_does_not_abort_the_pass(): void
    {
        config([
            'nntmux.distributed_release_pump_deadline_seconds' => 25,
            'nntmux.distributed_release_pump_batch_size' => 200,
            'nntmux.echocli' => false,
        ]);
        Log::spy();
        $telemetry = Mockery::mock(DistributedWorkerTelemetry::class);
        $telemetry->shouldReceive('recordItem')->once()->with('releases', 'release', 'created', 4)->andReturnTrue();
        $runner = $this->runner($telemetry, static function (string $groupId): array {
            if ($groupId === '20') {
                throw new \RuntimeException('stage blew up');
            }

            return ['created' => $groupId === '30' ? 4 : 0, 'budget_exhausted' => $groupId === '10'];
        });

        $output = $this->capture(fn () => $runner->runAll([
            ['id' => 10, 'name' => 'alt.ten'],
            ['id' => 20, 'name' => 'alt.twenty'],
            ['id' => 30, 'name' => 'alt.thirty'],
        ]));

        self::assertSame([['10', 25, 200], ['20', 25, 200], ['30', 25, 200]], $runner->calls);
        self::assertSame(3, $runner->pumpsMade, 'each group gets a fresh pump');
        self::assertStringContainsString('Release pass: created=0 budget_exhausted=yes', $output);
        self::assertStringContainsString('Release pass for group 20 failed: stage blew up', $output);
        self::assertStringContainsString('Release pass: created=4 budget_exhausted=no', $output);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'group 20 failed: stage blew up'));
    }

    public function test_a_transaction_left_open_by_a_failed_group_is_rolled_back_before_the_next_group(): void
    {
        config(['nntmux.echocli' => false]);
        $telemetry = Mockery::mock(DistributedWorkerTelemetry::class);
        $telemetry->shouldNotReceive('recordItem');
        $levels = [];
        $runner = $this->runner($telemetry, static function (string $groupId) use (&$levels): array {
            $levels[$groupId] = DB::transactionLevel();
            if ($groupId === '1') {
                DB::beginTransaction();
                DB::beginTransaction();
                throw new \RuntimeException('mid-transaction failure');
            }

            return ['created' => 0, 'budget_exhausted' => false];
        });

        $this->capture(fn () => $runner->runAll([
            ['id' => 1, 'name' => 'alt.one'],
            ['id' => 2, 'name' => 'alt.two'],
        ]));

        self::assertSame(['1' => 0, '2' => 0], $levels);
        self::assertSame(0, DB::transactionLevel());
    }

    /**
     * @param  \Closure(string): array{created:int, budget_exhausted:bool}  $behaviour
     */
    private function runner(DistributedWorkerTelemetry $telemetry, \Closure $behaviour): object
    {
        return new class($telemetry, $behaviour) extends ReleasesRunner
        {
            /** @var list<array{string, int, int}> */
            public array $calls = [];

            public int $pumpsMade = 0;

            public function __construct(
                private readonly DistributedWorkerTelemetry $telemetry,
                private readonly \Closure $behaviour,
            ) {
                parent::__construct();
            }

            /** @param array<int, array{id: int|string, name: string}> $groups */
            public function runAll(array $groups): void
            {
                $this->runReleasePassesInProcess($groups);
            }

            protected function makeReleasePump(): ReleasePump
            {
                $this->pumpsMade++;

                return new class($this, $this->behaviour) extends ReleasePump
                {
                    public function __construct(private readonly object $runner, private readonly \Closure $behaviour) {}

                    public function run(string $groupId, int $deadlineSeconds = 25, int $batchSize = 200): array
                    {
                        $this->runner->calls[] = [$groupId, $deadlineSeconds, $batchSize];

                        return ($this->behaviour)($groupId);
                    }
                };
            }

            protected function releaseTelemetry(): DistributedWorkerTelemetry
            {
                return $this->telemetry;
            }
        };
    }

    private function capture(\Closure $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
