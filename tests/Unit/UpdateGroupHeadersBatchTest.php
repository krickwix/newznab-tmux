<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\UpdateGroupHeaders;
use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\BinariesService;
use App\Services\NNTP\NNTPService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class UpdateGroupHeadersBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        DB::statement('CREATE TABLE usenet_groups (
            id INTEGER PRIMARY KEY,
            name VARCHAR(255) UNIQUE,
            first_record INTEGER DEFAULT 0,
            first_record_postdate DATETIME NULL,
            last_record INTEGER DEFAULT 0,
            last_record_postdate DATETIME NULL,
            last_updated DATETIME NULL
        )');
        DB::statement('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT NULL)');
        foreach (['alt.binaries.teevee' => 1, 'alt.binaries.rail' => 2, 'alt.binaries.midnightmovies' => 3] as $name => $id) {
            DB::table('usenet_groups')->insert([
                'id' => $id,
                'name' => $name,
                'first_record' => 1000,
                'first_record_postdate' => '2026-12-01 00:00:00',
                'last_record' => 5000,
                'last_record_postdate' => '2026-12-12 00:00:00',
                'last_updated' => '2026-12-12 00:00:00',
            ]);
        }
    }

    public function test_one_connection_serves_every_group_and_a_failing_group_does_not_stop_the_rest(): void
    {
        $command = $this->command(failOn: ['alt.binaries.rail']);

        $this->artisan('group:update-headers', ['group' => ['alt.binaries.teevee', 'alt.binaries.rail', 'alt.binaries.midnightmovies']])
            ->expectsOutputToContain('rail blew up')
            ->expectsOutputToContain('group:update-headers failed for: alt.binaries.rail')
            ->assertExitCode(1);

        self::assertSame(['alt.binaries.teevee', 'alt.binaries.rail', 'alt.binaries.midnightmovies'], $command->attempted);
        // One for the first group, one fresh after the failure.
        self::assertSame(2, $command->connects);
    }

    public function test_all_groups_succeeding_uses_a_single_connection(): void
    {
        $command = $this->command();

        $this->artisan('group:update-headers', ['group' => ['alt.binaries.teevee', 'alt.binaries.rail']])
            ->assertExitCode(0);

        self::assertSame(['alt.binaries.teevee', 'alt.binaries.rail'], $command->attempted);
        self::assertSame(1, $command->connects);
    }

    public function test_unknown_group_is_reported_and_the_rest_still_run(): void
    {
        $command = $this->command();

        $this->artisan('group:update-headers', ['group' => ['alt.binaries.nope', 'alt.binaries.rail']])
            ->expectsOutputToContain('Group not found: alt.binaries.nope')
            ->assertExitCode(1);

        self::assertSame(['alt.binaries.rail'], $command->attempted);
    }

    public function test_no_connection_skips_the_remaining_groups(): void
    {
        $command = $this->command(connectFails: true);

        $this->artisan('group:update-headers', ['group' => ['alt.binaries.teevee', 'alt.binaries.rail']])
            ->expectsOutputToContain('Unable to connect to usenet.')
            ->expectsOutputToContain('Skipping, no usenet connection: alt.binaries.rail')
            ->assertExitCode(1);

        self::assertSame(1, $command->connects);
        self::assertSame([], $command->attempted);
    }

    public function test_time_budget_leaves_the_remaining_groups_for_the_next_cycle(): void
    {
        $command = $this->command(sleepSeconds: 1.1);

        $this->artisan('group:update-headers', [
            'group' => ['alt.binaries.teevee', 'alt.binaries.rail', 'alt.binaries.midnightmovies'],
            '--time-budget' => 1,
        ])
            ->expectsOutputToContain('left for the next cycle: alt.binaries.rail, alt.binaries.midnightmovies')
            ->assertExitCode(0);

        self::assertSame(['alt.binaries.teevee'], $command->attempted);
    }

    public function test_the_real_update_touches_last_updated_for_every_group_over_one_connection(): void
    {
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('selectGroup')->times(3)->andReturnUsing(
            static fn (string $name): array => ['group' => $name, 'first' => 1000, 'last' => 5000, 'count' => 4000],
        );
        $nntp->shouldReceive('doQuit')->once()->andReturnTrue();

        $command = new class($nntp) extends UpdateGroupHeaders
        {
            public int $connects = 0;

            public function __construct(private readonly NNTPService $fake)
            {
                parent::__construct();
            }

            protected function connectNntp(): NNTPService
            {
                $this->connects++;

                return $this->fake;
            }

            protected function updateOneGroup(NNTPService $nntp, array $groupMySQL): void
            {
                $binaries = new BinariesService(config: new BinariesConfig(partRepair: false));
                $binaries->setNntp($nntp);
                $binaries->updateGroup($groupMySQL);
            }
        };
        $this->app->make(Kernel::class)->registerCommand($command);

        $this->artisan('group:update-headers', ['group' => ['alt.binaries.teevee', 'alt.binaries.rail', 'alt.binaries.midnightmovies']])
            ->assertExitCode(0);

        self::assertSame(1, $command->connects);
        $stale = DB::table('usenet_groups')->where('last_updated', '<=', '2026-12-12 00:00:00')->pluck('name')->all();
        self::assertSame([], $stale, 'every group in the batch must have last_updated touched');
    }

    /**
     * @param  list<string>  $failOn
     */
    private function command(array $failOn = [], bool $connectFails = false, float $sleepSeconds = 0.0): UpdateGroupHeaders
    {
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('doQuit')->andReturnTrue();

        $command = new class($nntp, $failOn, $connectFails, $sleepSeconds) extends UpdateGroupHeaders
        {
            /** @var list<string> */
            public array $attempted = [];

            public int $connects = 0;

            /**
             * @param  list<string>  $failOn
             */
            public function __construct(
                private readonly NNTPService $fake,
                private readonly array $failOn,
                private readonly bool $connectFails,
                private readonly float $sleepSeconds,
            ) {
                parent::__construct();
            }

            protected function connectNntp(): NNTPService
            {
                $this->connects++;
                if ($this->connectFails) {
                    throw new \Exception('Unable to connect to usenet.');
                }

                return $this->fake;
            }

            protected function updateOneGroup(NNTPService $nntp, array $groupMySQL): void
            {
                $this->attempted[] = $groupMySQL['name'];
                if ($this->sleepSeconds > 0) {
                    usleep((int) ($this->sleepSeconds * 1_000_000));
                }
                if (in_array($groupMySQL['name'], $this->failOn, true)) {
                    throw new \RuntimeException('rail blew up');
                }
            }
        };
        $this->app->make(Kernel::class)->registerCommand($command);

        return $command;
    }
}
