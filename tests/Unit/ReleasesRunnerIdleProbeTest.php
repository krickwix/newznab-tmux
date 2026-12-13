<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Releases\ReleasePump;
use App\Services\Runners\ReleasesRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The in-process releases lane skips a group whose pump provably has nothing
 * to do right now, and still runs the full pump for it at least every
 * releases_idle_full_pass_seconds so the time-driven stages (stage 6 forced
 * completion, stuck/retention cleanup, the scan-window cursors) keep moving.
 */
final class ReleasesRunnerIdleProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.distributed_release_pump_deadline_seconds' => 25,
            'nntmux.distributed_release_pump_batch_size' => 200,
            'nntmux.releases_idle_probe' => true,
            'nntmux.releases_idle_full_pass_seconds' => 60,
            'nntmux.echocli' => false,
        ]);
        Cache::store('array')->flush();
    }

    public function test_an_idle_group_is_skipped_until_its_full_pass_interval_has_passed(): void
    {
        $runner = $this->runner(pending: []);
        $groups = [['id' => 10, 'name' => 'alt.idle']];

        $this->capture(fn () => $runner->pass($groups));
        self::assertSame([['10', 25, 200]], $runner->calls, 'no marker yet: the first pass runs in full');

        $runner->now += 20;
        $output = $this->capture(fn () => $runner->pass($groups));
        self::assertCount(1, $runner->calls, 'idle and inside the interval: skipped');
        self::assertStringContainsString('Release idle probe: skipped=1 ran=0 groups=10', $output);

        $runner->now += 39;
        $this->capture(fn () => $runner->pass($groups));
        self::assertCount(1, $runner->calls, '59 s after the idle pass: still skipped');

        // The time-driven stages are not starved: the full pass comes back.
        $runner->now += 1;
        $this->capture(fn () => $runner->pass($groups));
        self::assertSame([['10', 25, 200], ['10', 25, 200]], $runner->calls);
    }

    public function test_a_group_with_pending_work_runs_the_unchanged_pump_on_every_pass(): void
    {
        $runner = $this->runner(pending: [10]);
        $groups = [['id' => 10, 'name' => 'alt.ready'], ['id' => 20, 'name' => 'alt.idle']];

        $this->capture(fn () => $runner->pass($groups));
        $runner->now += 10;
        $this->capture(fn () => $runner->pass($groups));
        $runner->now += 10;
        $this->capture(fn () => $runner->pass($groups));

        self::assertSame(
            [['10', 25, 200], ['20', 25, 200], ['10', 25, 200], ['10', 25, 200]],
            $runner->calls,
            'the ready group runs each pass with the same deadline and batch; the idle one only once',
        );
        self::assertSame([[10, 20], [10, 20], [10, 20]], $runner->probed, 'every selected group is probed');
    }

    #[DataProvider('busyOutcomes')]
    public function test_a_pass_that_created_ran_out_of_time_or_failed_is_followed_by_a_full_pass(\Closure $outcome): void
    {
        Log::spy();
        $runner = $this->runner(pending: [], behaviour: $outcome);
        $groups = [['id' => 10, 'name' => 'alt.busy']];

        $this->capture(fn () => $runner->pass($groups));
        $runner->now += 10;
        $this->capture(fn () => $runner->pass($groups));

        self::assertCount(2, $runner->calls);
    }

    /** @return array<string, array{\Closure}> */
    public static function busyOutcomes(): array
    {
        return [
            'created' => [static fn (): array => ['created' => 3, 'budget_exhausted' => false]],
            'budget exhausted' => [static fn (): array => ['created' => 0, 'budget_exhausted' => true]],
            'failed' => [static fn (): array => throw new \RuntimeException('stage blew up')],
        ];
    }

    public function test_a_productive_pass_clears_an_earlier_idle_marker(): void
    {
        $created = 0;
        $runner = $this->runner(pending: [], behaviour: static function () use (&$created): array {
            return ['created' => $created, 'budget_exhausted' => false];
        });
        $groups = [['id' => 10, 'name' => 'alt.g']];

        $this->capture(fn () => $runner->pass($groups)); // idle -> marker
        $runner->pending = [10];
        $created = 2;
        $runner->now += 5;
        $this->capture(fn () => $runner->pass($groups)); // probe hit -> runs, productive -> marker cleared
        $runner->pending = [];
        $created = 0;
        $runner->now += 5;
        $this->capture(fn () => $runner->pass($groups)); // no marker -> runs in full

        self::assertCount(3, $runner->calls);
    }

    public function test_switch_off_runs_every_group_on_every_pass_without_probing(): void
    {
        config(['nntmux.releases_idle_probe' => false]);
        $runner = $this->runner(pending: []);
        $groups = [['id' => 10, 'name' => 'alt.a'], ['id' => 20, 'name' => 'alt.b']];

        foreach (range(1, 3) as $ignored) {
            $output = $this->capture(fn () => $runner->pass($groups));
            $runner->now += 5;
            self::assertStringNotContainsString('Release idle probe', $output);
        }

        self::assertCount(6, $runner->calls);
        self::assertSame([], $runner->probed);
        self::assertNull(Cache::store('array')->get('nntmux:releases:idle-full-pass:10'), 'no marker is written when off');
    }

    public function test_a_zero_interval_also_disables_the_probe(): void
    {
        config(['nntmux.releases_idle_full_pass_seconds' => 0]);

        self::assertFalse(ReleasesRunner::idleProbeEnabled());
    }

    public function test_a_probe_failure_runs_every_group(): void
    {
        Log::spy();
        $runner = $this->runner(pending: []);
        $groups = [['id' => 10, 'name' => 'alt.a']];
        $this->capture(fn () => $runner->pass($groups));
        $runner->probeFails = true;
        $runner->now += 5;

        $this->capture(fn () => $runner->pass($groups));

        self::assertCount(2, $runner->calls);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'Release idle probe failed'));
    }

    public function test_the_probe_query_finds_exactly_the_groups_with_collections_the_pump_acts_on(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        Schema::create('usenet_groups', static function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
        });
        Schema::create('collections', static function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('groups_id');
            $table->unsignedTinyInteger('filecheck');
        });
        $filechecks = [1 => 0, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 15, 7 => 16, 8 => 5];
        foreach ($filechecks as $groupId => $filecheck) {
            DB::table('usenet_groups')->insert(['id' => $groupId, 'name' => 'alt.g'.$groupId]);
            DB::table('collections')->insert(['id' => $groupId, 'groups_id' => $groupId, 'filecheck' => $filecheck]);
        }
        DB::table('collections')->insert(['id' => 99, 'groups_id' => 1, 'filecheck' => 3]);

        $probe = new class extends ReleasesRunner
        {
            /**
             * @param  list<int>  $ids
             * @return list<int>
             */
            public function probe(array $ids): array
            {
                return $this->groupsWithPendingWork($ids);
            }
        };

        $found = $probe->probe([2, 3, 4, 5, 6, 7, 8]);
        sort($found);
        self::assertSame([3, 4, 6, 7], $found, 'filecheck 2, 3, 15, 16 are pending work; 1, 4, 5 are not');
        self::assertSame([1], $probe->probe([1]), 'one ready collection among idle ones is enough');
    }

    #[DataProvider('switchValues')]
    public function test_the_switch_parses_tolerantly(?string $env, bool $expected): void
    {
        $env === null ? putenv('NNTMUX_RELEASES_IDLE_PROBE') : putenv('NNTMUX_RELEASES_IDLE_PROBE='.$env);
        try {
            $config = require __DIR__.'/../../config/nntmux.php';
        } finally {
            putenv('NNTMUX_RELEASES_IDLE_PROBE');
        }

        self::assertSame($expected, $config['releases_idle_probe']);
        self::assertSame(60, $config['releases_idle_full_pass_seconds']);
    }

    /** @return array<string, array{?string, bool}> */
    public static function switchValues(): array
    {
        return [
            'unset' => [null, true],
            'blank' => ['', true],
            'true' => ['true', true],
            'false' => ['false', false],
            'zero' => ['0', false],
            'off' => ['off', false],
            'garbage' => ['maybe', true],
        ];
    }

    /**
     * @param  list<int>  $pending
     * @param  (\Closure(string): array{created:int, budget_exhausted:bool})|null  $behaviour
     */
    private function runner(array $pending, ?\Closure $behaviour = null): object
    {
        $telemetry = $this->createStub(DistributedWorkerTelemetry::class);
        $behaviour ??= static fn (): array => ['created' => 0, 'budget_exhausted' => false];

        return new class($telemetry, $behaviour, $pending) extends ReleasesRunner
        {
            /** @var list<array{string, int, int}> */
            public array $calls = [];

            /** @var list<list<int>> */
            public array $probed = [];

            public int $now = 1_000_000;

            public bool $probeFails = false;

            /** @param list<int> $pending */
            public function __construct(
                private readonly DistributedWorkerTelemetry $telemetry,
                private readonly \Closure $behaviour,
                public array $pending,
            ) {
                parent::__construct();
            }

            /** @param array<int, array{id: int|string, name: string}> $groups */
            public function pass(array $groups): void
            {
                $this->runInProcess($groups);
            }

            protected function groupsWithPendingWork(array $groupIds): array
            {
                if ($this->probeFails) {
                    throw new \RuntimeException('probe down');
                }
                $this->probed[] = $groupIds;

                return array_values(array_intersect($groupIds, $this->pending));
            }

            protected function wallClock(): int
            {
                return $this->now;
            }

            protected function makeReleasePump(): ReleasePump
            {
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
