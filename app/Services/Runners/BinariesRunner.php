<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Models\Settings;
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
            SELECT g.name AS groupname, g.last_record AS our_last,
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

        $i = 1;
        $queues = [];
        foreach ($groups as $group) {
            foreach ($this->safeBinaryQueueEntries($group, $maxMessages, $maxHeaders) as $queueFactory) {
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
    public function safeBinaryQueueEntries(object $group, int $maxMessages, int $maxHeaders): array
    {
        if ((int) $group->our_last === 0) {
            return [
                static fn (int $index): string => sprintf('update_group_headers  %s', $group->groupname),
            ];
        }

        $count = (int) $group->their_last - (int) $group->our_last - 20000; // skip first 20k
        if ($count <= $maxMessages * 2) {
            return [
                static fn (int $index): string => sprintf('update_group_headers  %s', $group->groupname),
            ];
        }

        $limit = min($count, $maxHeaders);
        $fullChunks = (int) floor($limit / $maxMessages);
        $remaining = (int) ($limit - $fullChunks * $maxMessages);

        $queues = [
            static fn (int $index): string => sprintf('part_repair  %s', $group->groupname),
        ];

        for ($j = 0; $j < $fullChunks; $j++) {
            $start = (int) $group->our_last + $j * $maxMessages + 1;
            $end = (int) $group->our_last + $j * $maxMessages + $maxMessages;
            $queues[] = static fn (int $index): string => sprintf(
                'get_range  binaries  %s  %s  %s  %s',
                $group->groupname,
                $start,
                $end,
                $index
            );
        }

        if ($remaining > 0) {
            $start = (int) $group->our_last + $fullChunks * $maxMessages + 1;
            $end = $start + $remaining - 1;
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
