<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Runners\BinariesRunner;
use Tests\TestCase;

final class BinariesRunnerSmallGroupBatchTest extends TestCase
{
    /** @var array<int, string> */
    private const QUEUES = [
        1 => 'part_repair  alt.binaries.boneless',
        2 => 'get_range  binaries  alt.binaries.boneless  1001  11000  2',
        3 => 'update_group_headers  alt.binaries.teevee',
        4 => 'get_range  binaries  alt.binaries.boneless  11001  21000  4',
        5 => 'update_group_headers  alt.binaries.rail',
        6 => 'update_group_headers  alt.binaries.midnightmovies',
    ];

    public function test_batching_puts_all_small_groups_in_one_child_started_first(): void
    {
        config([
            'nntmux.binaries_small_groups_batched' => true,
            'nntmux.binaries_small_groups_batch_budget_seconds' => 45,
        ]);

        ['commands' => $commands, 'groups' => $groups] = (new BinariesRunner)->safeBinaryCommands(self::QUEUES);

        self::assertSame([0, 1, 2, 4], array_keys($commands), 'batch first, then the rest in queue order');
        self::assertSame(
            PHP_BINARY." artisan group:update-headers --time-budget=45 -- 'alt.binaries.teevee' 'alt.binaries.rail' 'alt.binaries.midnightmovies'",
            $commands[0],
        );
        self::assertSame(PHP_BINARY.' artisan binaries:part-repair "alt.binaries.boneless"', $commands[1]);
        self::assertStringContainsString('articles:get-range "binaries" "alt.binaries.boneless" 1001 11000', $commands[2]);
        self::assertSame(['alt.binaries.teevee', 'alt.binaries.rail', 'alt.binaries.midnightmovies'], $groups[0]);
        self::assertCount(1, array_filter($commands, static fn (string $c): bool => str_contains($c, 'group:update-headers')));
    }

    public function test_batched_groups_run_least_recently_updated_first(): void
    {
        config(['nntmux.binaries_small_groups_batched' => true]);

        ['commands' => $commands, 'groups' => $groups] = (new BinariesRunner)->safeBinaryCommands(self::QUEUES, [
            'alt.binaries.teevee' => '2026-12-13 04:00:30',
            'alt.binaries.rail' => '2026-12-13 03:58:00',
            'alt.binaries.midnightmovies' => '2026-12-13 04:00:30',
        ]);

        // rail was left out by the budget last cycle, so it goes first; ties keep queue order.
        self::assertSame(['alt.binaries.rail', 'alt.binaries.teevee', 'alt.binaries.midnightmovies'], $groups[0]);
        self::assertStringEndsWith("-- 'alt.binaries.rail' 'alt.binaries.teevee' 'alt.binaries.midnightmovies'", $commands[0]);
    }

    public function test_batching_off_keeps_one_child_per_small_group(): void
    {
        config(['nntmux.binaries_small_groups_batched' => false]);

        ['commands' => $commands, 'groups' => $groups] = (new BinariesRunner)->safeBinaryCommands(self::QUEUES);

        self::assertSame([1, 2, 3, 4, 5, 6], array_keys($commands));
        self::assertSame(PHP_BINARY.' artisan group:update-headers "alt.binaries.teevee"', $commands[3]);
        self::assertSame(PHP_BINARY.' artisan group:update-headers "alt.binaries.rail"', $commands[5]);
        self::assertSame(['alt.binaries.midnightmovies'], $groups[6]);
    }

    public function test_no_small_groups_leaves_the_queue_unchanged(): void
    {
        config(['nntmux.binaries_small_groups_batched' => true]);
        $queues = [1 => self::QUEUES[1], 2 => self::QUEUES[2]];

        ['commands' => $commands] = (new BinariesRunner)->safeBinaryCommands($queues);

        self::assertSame([1, 2], array_keys($commands));
    }

    public function test_config_parses_the_env_switches_tolerantly(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../config/nntmux.php');

        self::assertStringContainsString("env('NNTMUX_BINARIES_SMALL_GROUPS_BATCHED', true)", $source);
        self::assertStringContainsString(
            "filter_var(env('NNTMUX_BINARIES_SMALL_GROUPS_BATCH_BUDGET_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 45]])",
            $source,
        );
    }
}
