<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Models\Settings;
use App\Services\Binaries\ArticleRangeFloor;
use App\Services\Orchestrator\BackfillWindow;
use App\Services\Orchestrator\BackfillWindowPause;
use Illuminate\Support\Facades\DB;

class BinariesRunner extends BaseRunner
{
    public function binaries(int $maxPerGroup): void
    {
        $work = DB::select(
            sprintf(
                'SELECT name, %d AS max FROM usenet_groups WHERE active = 1',
                $maxPerGroup
            )
        );
        $work = $this->withoutWindowPausedGroups($work, 'name');

        $maxProcesses = (int) Settings::settingValue('binarythreads');

        $count = count($work);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($work as $group) {
                $commands[] = PHP_BINARY.' artisan update:binaries '.$group->name.' '.$group->max;
            }
            $this->runStreamingCommands($commands, $maxProcesses, 'binaries'); // @phpstan-ignore argument.type

            return;
        }

        $this->headerStart('binaries', $count, $maxProcesses);

        // Build commands array for parallel execution
        $commands = [];
        foreach ($work as $group) {
            $commands[$group->name] = PHP_BINARY.' artisan update:binaries '.$group->name.' '.$group->max;
        }

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands($commands, $maxProcesses);

        foreach ($results as $groupName => $output) {
            echo $output;
            cli()->primary('Updated group '.$groupName);
        }
    }

    public function safeBinaries(): void
    {
        // update group stats - Updated to use new script location (modernized)
        $this->executeCommand(PHP_BINARY.' app/Services/Tmux/Scripts/update_groups.php');

        $maxHeaders = (int) Settings::settingValue('max_headers_iteration') ?: 1000000;
        $maxMessages = (int) Settings::settingValue('maxmssgs');

        // Prevent division by zero - ensure maxmssgs is at least 1
        if ($maxMessages < 1) {
            $defaultMaxMessages = 20000;
            cli()->warning('maxmssgs setting is invalid or not set, using default of '.$defaultMaxMessages);
            $maxMessages = $defaultMaxMessages;
        }

        $maxProcesses = (int) Settings::settingValue('binarythreads');

        $groups = DB::select(
            '
            SELECT g.id AS group_id, g.name AS groupname, g.last_record AS our_last,
                a.last_record AS their_last, g.last_updated AS last_updated
            FROM usenet_groups g
            INNER JOIN short_groups a ON g.active = 1 AND g.name = a.name
            ORDER BY a.last_record DESC'
        );
        $groups = $this->withoutWindowPausedGroups($groups, 'groupname');

        if (empty($groups)) {
            $this->headerNone();

            return;
        }

        $interleave = $this->interleaveRanges($maxProcesses);
        $rangeFloor = $interleave ? app(ArticleRangeFloor::class) : null;

        $i = 1;
        $queues = [];
        foreach ($groups as $group) {
            $ranges = $this->safeBinaryRanges($group, $maxMessages, $maxHeaders);
            if ($rangeFloor !== null && \count($ranges) > 1 && (int) ($group->group_id ?? 0) > 0) {
                // Out-of-order dispatch is only safe with every range held
                // before the first child starts; see ArticleRangeFloor::queue().
                $rangeFloor->queue(ArticleRangeFloor::LANE_FORWARD, (int) $group->group_id, $ranges);
            }
            $parallel = $interleave ? $maxProcesses : 1;
            foreach ($this->safeBinaryQueueEntries($group, $maxMessages, $maxHeaders, $parallel) as $queueFactory) {
                $queues[$i] = $queueFactory($i);
                $i++;
            }
        }

        $lastUpdated = [];
        foreach ($groups as $group) {
            $lastUpdated[(string) $group->groupname] = (string) ($group->last_updated ?? '');
        }
        ['commands' => $commands, 'groups' => $groupMapping] = $this->safeBinaryCommands($queues, $lastUpdated);

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $this->runStreamingCommands(array_values($commands), $maxProcesses, 'safe_binaries'); // @phpstan-ignore argument.type

            return;
        }

        $this->headerStart('safe_binaries', count($commands), $maxProcesses);

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands($commands, $maxProcesses);

        foreach ($results as $idx => $output) {
            $groupNames = $groupMapping[$idx] ?? [];
            if ($groupNames !== []) {
                echo $output;
                foreach ($groupNames as $group) {
                    cli()->primary('Updated group '.$group);
                }
            }
        }
    }

    /**
     * Turn a cycle's legacy queue entries into child commands, in start order.
     *
     * With batching on, every update_group_headers entry (the small groups,
     * ~95 % artisan boot each) becomes ONE group:update-headers child that is
     * queued first, so its serial walk over the small groups overlaps the
     * get_range wave instead of costing a boot per group. Its groups run
     * least-recently-updated first, so a group the time budget left out runs
     * first next cycle.
     *
     * @param  array<int, string>  $queues  legacy entries keyed by queue index (from 1)
     * @param  array<string, string>  $lastUpdated  group name => usenet_groups.last_updated
     * @return array{commands: array<int, string>, groups: array<int, list<string>>}
     */
    public function safeBinaryCommands(array $queues, array $lastUpdated = []): array
    {
        $batched = (bool) config('nntmux.binaries_small_groups_batched', true);
        $smallGroups = [];
        $commands = [];
        $groupMapping = [];

        foreach ($queues as $idx => $queue) {
            $parts = array_values(array_filter(explode('  ', trim($queue))));
            if ($batched && ($parts[0] ?? '') === 'update_group_headers' && ($parts[1] ?? '') !== '') {
                $smallGroups[] = $parts[1];

                continue;
            }
            preg_match('/alt\..+/i', $queue, $hit);
            $commands[$idx] = $this->buildDnrCommand($queue);
            $groupMapping[$idx] = isset($hit[0]) ? [$hit[0]] : [];
        }

        if ($smallGroups === []) {
            return ['commands' => $commands, 'groups' => $groupMapping];
        }

        $position = array_flip($smallGroups);
        usort($smallGroups, static fn (string $a, string $b): int => [($lastUpdated[$a] ?? ''), $position[$a]]
            <=> [($lastUpdated[$b] ?? ''), $position[$b]]);

        $budget = max(0, (int) config('nntmux.binaries_small_groups_batch_budget_seconds', 45));
        $batch = PHP_BINARY.' artisan group:update-headers --time-budget='.$budget.' -- '
            .implode(' ', array_map('escapeshellarg', $smallGroups));

        // Key 0 is free (queue indexes start at 1) and array order is start
        // order in runParallelCommands, so the batch starts first.
        return [
            'commands' => [0 => $batch] + $commands,
            'groups' => [0 => $smallGroups] + $groupMapping,
        ];
    }

    /**
     * @return list<callable(int): string>
     */
    public function safeBinaryQueueEntries(object $group, int $maxMessages, int $maxHeaders, int $parallel = 1): array
    {
        $ranges = $this->safeBinaryRanges($group, $maxMessages, $maxHeaders);
        if ($ranges === []) {
            return [
                static fn (int $index): string => sprintf('update_group_headers  %s', $group->groupname),
            ];
        }

        $queues = [
            static fn (int $index): string => sprintf('part_repair  %s', $group->groupname),
        ];

        foreach (self::dispatchOrder(\count($ranges), $parallel) as $j) {
            [$start, $end] = $ranges[$j];
            $queues[] = static fn (int $index): string => sprintf(
                'get_range  binaries  %s  %s  %s  %s',
                $group->groupname,
                $start,
                $end,
                $index
            );
        }

        return $queues;
    }

    /**
     * The get_range windows of one cycle for a group, lowest first, or [] when
     * the group is fetched by one sequential update_group_headers child.
     *
     * @return list<array{0:int,1:int}>
     */
    public function safeBinaryRanges(object $group, int $maxMessages, int $maxHeaders): array
    {
        if ((int) $group->our_last === 0) {
            return [];
        }

        $count = (int) $group->their_last - (int) $group->our_last - 20000; // skip first 20k
        if ($count <= $maxMessages * 2) {
            return [];
        }

        $limit = min($count, $maxHeaders);
        $fullChunks = (int) floor($limit / $maxMessages);
        $remaining = (int) ($limit - $fullChunks * $maxMessages);

        $ranges = [];
        for ($j = 0; $j < $fullChunks; $j++) {
            $start = (int) $group->our_last + $j * $maxMessages + 1;
            $ranges[] = [$start, $start + $maxMessages - 1];
        }

        if ($remaining > 0) {
            $start = (int) $group->our_last + $fullChunks * $maxMessages + 1;
            $ranges[] = [$start, $start + $remaining - 1];
        }

        return $ranges;
    }

    /**
     * Start order for a group's ranges, spread so the children running at
     * once read windows a stride apart instead of side by side.
     *
     * Neighbouring windows share multi-part posts. Run side by side, their
     * children insert parts for the same binaries rows while a sibling's
     * post-commit part-count UPDATE holds those rows exclusively, and every
     * parts INSERT needs a shared lock on its parent for the foreign key. The
     * waits are ~10 ms each but arrive in bursts the orchestrator's fail-safe
     * counts. With 20 ranges on 8 processes the stride is 3: 0, 3, 6, ... 18,
     * then 1, 4, ... 19, then 2, 5, ... 17.
     *
     * @return list<int>
     */
    public static function dispatchOrder(int $count, int $parallel): array
    {
        if ($count <= 0) {
            return [];
        }
        if ($parallel < 2 || $count < 3) {
            return range(0, $count - 1);
        }

        $stride = (int) ceil($count / $parallel);
        $order = [];
        for ($offset = 0; $offset < $stride; $offset++) {
            for ($j = $offset; $j < $count; $j += $stride) {
                $order[] = $j;
            }
        }

        return $order;
    }

    /**
     * Interleave only when the range floor is on: it is what keeps the cursor
     * from passing a queued range (NNTMUX_BINARIES_INTERLEAVE_RANGES=false
     * restores ascending order).
     */
    private function interleaveRanges(int $maxProcesses): bool
    {
        return $maxProcesses > 1
            && (bool) config('nntmux.binaries_interleave_ranges', true)
            && app(ArticleRangeFloor::class)->enabled();
    }

    /**
     * Drop the groups an open backfill window pauses, so their forward fetch
     * stops for the window and backfill gets the provider and database.
     *
     * The clock alone is not enough: the window pauses only while the
     * orchestrator publishes a fresh pause signal, i.e. while backfill can
     * use the room. A missing or expired signal keeps forward fetch on.
     *
     * @param  array<int, object>  $groups
     * @return list<object>
     */
    private function withoutWindowPausedGroups(array $groups, string $nameField): array
    {
        $window = new BackfillWindow;
        $now = time();
        if (! $window->isOpen($now)) {
            return array_values($groups);
        }
        if (! (new BackfillWindowPause)->forwardFetchPaused($now)) {
            cli()->primary('Backfill window open: forward fetch NOT paused (no fresh orchestrator pause signal)');

            return array_values($groups);
        }
        $kept = [];
        $paused = [];
        foreach ($groups as $group) {
            $name = (string) ($group->{$nameField} ?? '');
            if ($window->pauses($name, $now)) {
                $paused[] = $name;
            } else {
                $kept[] = $group;
            }
        }
        if ($paused !== []) {
            cli()->primary('Backfill window open: forward fetch paused for '.implode(', ', $paused));
        }

        return $kept;
    }
}
