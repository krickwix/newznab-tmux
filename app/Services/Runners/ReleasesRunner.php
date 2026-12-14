<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Models\Settings;
use App\Models\UsenetGroup;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\ReleaseProcessingService;
use App\Services\Releases\ReleaseCandidateGroups;
use App\Services\Releases\ReleasePump;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReleasesRunner extends BaseRunner
{
    /**
     * Per-group release readiness.
     *
     * The GROUP BY form this replaced aggregated every row of every active
     * group's collections (~650k rows through ix_collections_release_stage6,
     * plus "Using temporary; Using filesort") to answer two boolean questions,
     * and cost 1.5-2.5 s per call at 10.6 calls/min. The EXISTS form answers
     * each question with a short index probe per group: 66-79 ms measured on
     * live data, returning the same 15 rows in the same order with identical
     * actionable/ready values.
     *
     * The trailing guard reproduces the dropped INNER JOIN: a group with no
     * collections at all must not appear, because selectActionableGroups()
     * rotates its bounded idle sweep modulo the idle-group count, so padding
     * the list with collection-less groups would spend sweep slots launching
     * children that have nothing to process. It is written as a scalar
     * subquery rather than EXISTS on purpose -- EXISTS there makes the
     * optimizer materialize the whole groups_id index (~400 ms), while the
     * scalar form stays a per-group index probe.
     *
     * NOW() stays server-side: MariaDB's session clock runs on SYSTEM (UTC+1
     * here) while app.timezone is UTC, so computing the cutoff in PHP would
     * silently shift the 15-minute window by an hour.
     */
    public const string GROUP_READINESS_SQL = 'SELECT g.id, g.name,
                (EXISTS(SELECT 1 FROM collections c
                        WHERE c.groups_id = g.id AND c.filecheck IN (1, 2, 3, 15, 16))
                 OR EXISTS(SELECT 1 FROM collections c
                        WHERE c.groups_id = g.id AND c.filecheck = 0
                          AND c.dateadded >= (NOW() - INTERVAL 15 MINUTE))) AS actionable,
                EXISTS(SELECT 1 FROM collections c
                        WHERE c.groups_id = g.id AND c.filecheck = 3) AS ready
            FROM usenet_groups g
            WHERE (g.active = 1 OR g.backfill = 1)
              AND (SELECT 1 FROM collections c WHERE c.groups_id = g.id LIMIT 1) IS NOT NULL
            ORDER BY g.id';

    public function releases(): void
    {
        $rows = $this->groupReadinessRows();
        $maxProcesses = (int) Settings::settingValue('releasethreads');
        $groups = array_map(static fn (object $group): array => [
            'id' => (int) $group->id,
            'name' => (string) $group->name,
        ], $rows);
        $actionableGroupIds = array_values(array_map(
            static fn (object $group): int => (int) $group->id,
            array_filter($rows, static fn (object $group): bool => (int) $group->actionable === 1),
        ));
        $readyGroupIds = array_values(array_map(
            static fn (object $group): int => (int) $group->id,
            array_filter($rows, static fn (object $group): bool => (int) $group->ready === 1),
        ));

        $uGroups = $this->selectActionableGroups(
            $groups,
            trim((string) Settings::settingValue('orchestrator_bfc_group')),
            $actionableGroupIds,
            $this->nextReleaseSweepOffset(),
            max(1, (int) config('nntmux.distributed_release_sweep_groups', 1)),
            $readyGroupIds,
        );

        $count = count($uGroups);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        if (self::releasesRunnerMode() === 'inprocess') {
            $this->runInProcess($uGroups);

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($uGroups as $group) {
                $commands[] = $this->buildDnrCommand('releases  '.$group['id']);
            }
            $this->runStreamingCommands($commands, $maxProcesses, 'releases'); // @phpstan-ignore argument.type

            return;
        }

        $this->headerStart('releases', $count, $maxProcesses);

        // Process in batches using Laravel's native Concurrency facade
        $batches = array_chunk($uGroups, max(1, $maxProcesses));

        foreach ($batches as $batchIndex => $batch) {
            $tasks = [];
            foreach ($batch as $group) {
                $command = $this->buildDnrCommand('releases  '.$group['id']);
                $tasks[$group['id']] = fn () => $this->executeCommand($command);
            }

            try {
                $results = Concurrency::run($tasks, $this->concurrencyTimeout());

                foreach ($results as $groupId => $output) {
                    echo $output;
                    cli()->primary('Finished performing release processing for group ID: '.$groupId);
                }
            } catch (\Throwable $e) {
                Log::error('Release processing batch failed: '.$e->getMessage());
                cli()->error('Batch '.($batchIndex + 1).' failed: '.$e->getMessage());
            }
        }
    }

    /** @return list<object> */
    protected function groupReadinessRows(): array
    {
        return (new ReleaseCandidateGroups)->readinessRows();
    }

    public static function releasesRunnerMode(): string
    {
        return config('nntmux.releases_runner_mode') === 'spawn' ? 'spawn' : 'inprocess';
    }

    /**
     * @param  array<int, array{id: int|string, name: string}>  $groups
     */
    protected function runInProcess(array $groups): void
    {
        $idleProbe = self::idleProbeEnabled();
        if ($idleProbe) {
            $groups = $this->skipIdleGroups($groups);
            if ($groups === []) {
                return;
            }
        }
        $this->runReleasePassesInProcess($groups, $idleProbe);
    }

    public static function idleProbeEnabled(): bool
    {
        return config('nntmux.releases_idle_probe', true) !== false
            && (int) config('nntmux.releases_idle_full_pass_seconds', 60) > 0;
    }

    /**
     * Collections in these states are work the pump does on its next pass:
     * 3 is drained into releases, 2 is sized, 15/16 are settled by stages
     * 4/5. Everything else (0, 1, 4) only moves when new parts arrive or a
     * time threshold passes, which the periodic full pass covers.
     */
    public const string IDLE_PROBE_SQL = 'SELECT g.id FROM usenet_groups g
            WHERE g.id IN (%s)
              AND EXISTS(SELECT 1 FROM collections c
                         WHERE c.groups_id = g.id AND c.filecheck IN (2, 3, 15, 16))';

    private const string IDLE_PASS_KEY = 'nntmux:releases:idle-full-pass:';

    /**
     * Drop groups with nothing the pump must act on right now; their scans
     * and time-driven stages wait for the next periodic full pass.
     *
     * A group is skipped only when the probe finds none of its collections in
     * a state the pump acts on right away AND its last full pass created no
     * release, did not run out of time and did not fail, AND that pass was
     * less than releases_idle_full_pass_seconds ago. Every other group runs
     * the unchanged pump. Any probe or cache failure runs the group.
     *
     * Before this, 417 of 462 group passes found nothing, yet each re-read
     * ~2000-id scan windows per stage: 126k rows and ~3.4 s of DB execute
     * time per 7-group cycle every ~19 s.
     *
     * @param  array<int, array{id: int|string, name: string}>  $groups
     * @return array<int, array{id: int|string, name: string}>
     */
    protected function skipIdleGroups(array $groups): array
    {
        $groupIds = array_values(array_unique(array_map(static fn (array $group): int => (int) $group['id'], $groups)));
        if ($groupIds === []) {
            return $groups;
        }

        try {
            $busy = array_fill_keys($this->groupsWithPendingWork($groupIds), true);
        } catch (\Throwable $e) {
            Log::warning('Release idle probe failed, running every group: '.$e->getMessage());

            return $groups;
        }

        $interval = (int) config('nntmux.releases_idle_full_pass_seconds', 60);
        $now = $this->wallClock();
        $run = [];
        $skipped = [];
        foreach ($groups as $group) {
            $groupId = (int) $group['id'];
            $lastIdlePass = isset($busy[$groupId]) ? null : $this->lastIdlePassAt($groupId);
            if ($lastIdlePass !== null && $now - $lastIdlePass < $interval) {
                $skipped[] = $groupId;

                continue;
            }
            $run[] = $group;
        }

        if ($skipped !== []) {
            echo sprintf(
                'Release idle probe: skipped=%d ran=%d groups=%s',
                \count($skipped),
                \count($run),
                implode(',', $skipped),
            ).PHP_EOL;
        }

        return $run;
    }

    /**
     * @param  list<int>  $groupIds
     * @return list<int>
     */
    protected function groupsWithPendingWork(array $groupIds): array
    {
        $sql = sprintf(self::IDLE_PROBE_SQL, implode(', ', array_fill(0, \count($groupIds), '?')));

        return array_values(array_map(
            static fn (object $row): int => (int) $row->id,
            DB::select($sql, $groupIds),
        ));
    }

    protected function wallClock(): int
    {
        return time();
    }

    private function idlePassStore(): Repository
    {
        return Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
    }

    private function lastIdlePassAt(int $groupId): ?int
    {
        try {
            $value = $this->idlePassStore()->get(self::IDLE_PASS_KEY.$groupId);
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Remember when a group last ran a full pass that found nothing, or
     * forget it so the next pass runs in full.
     */
    private function recordIdlePassOutcome(string $groupId, ?bool $idle): void
    {
        try {
            $store = $this->idlePassStore();
            $key = self::IDLE_PASS_KEY.$groupId;
            if ($idle === true) {
                // Expires on its own so a stopped lane leaves nothing behind.
                $store->put($key, $this->wallClock(), max(60, 2 * (int) config('nntmux.releases_idle_full_pass_seconds', 60)));
            } else {
                $store->forget($key);
            }
        } catch (\Throwable) {
            // Without the marker the group simply runs in full next pass.
        }
    }

    /**
     * Run each group's bounded release pump in this already-booted process,
     * one group after another, instead of paying a Laravel bootstrap per
     * group in a `releases:process` child. The lane is supply-bound, so the
     * longer serial pass costs no throughput.
     *
     * Every group gets a fresh pump and ReleaseProcessingService (settings
     * are re-read, no per-instance cursor or deadline state carries over),
     * one group's failure is logged and the pass moves on, and a transaction
     * a failed stage left open is rolled back so the next group does not run
     * inside it -- a child process used to get all of that from exiting.
     *
     * @param  array<int, array{id: int|string, name: string}>  $groups
     * @param  bool  $recordIdleOutcome  remember which groups found nothing, for skipIdleGroups()
     */
    protected function runReleasePassesInProcess(array $groups, bool $recordIdleOutcome = false): void
    {
        $total = \count($groups);
        $deadlineSeconds = (int) config('nntmux.distributed_release_pump_deadline_seconds', 25);
        $batchSize = (int) config('nntmux.distributed_release_pump_batch_size', 200);
        $echo = (bool) config('nntmux.echocli');

        $this->headerStart('releases (in-process)', $total, 1);

        foreach (array_values($groups) as $index => $group) {
            $groupId = (string) $group['id'];
            $pump = null;
            $idle = false;
            try {
                $pump = $this->makeReleasePump();
                $result = $pump->run($groupId, $deadlineSeconds, $batchSize);
                $idle = $result['created'] === 0 && $result['budget_exhausted'] === false;
                if ($result['created'] > 0) {
                    $this->releaseTelemetry()->recordItem('releases', 'release', 'created', $result['created']);
                }
                // Same line the releases:process child prints; operators and
                // the audits count passes and created releases from it.
                echo sprintf(
                    'Release pass: created=%d budget_exhausted=%s',
                    $result['created'],
                    $result['budget_exhausted'] ? 'yes' : 'no',
                ).PHP_EOL;
            } catch (\Throwable $e) {
                Log::error(sprintf('In-process release pass for group %s failed: %s', $groupId, $e->getMessage()), [
                    'exception' => $e,
                ]);
                echo sprintf('Release pass for group %s failed: %s', $groupId, $e->getMessage()).PHP_EOL;
            } finally {
                if ($recordIdleOutcome) {
                    $this->recordIdlePassOutcome($groupId, $idle);
                }
                $this->rollBackLeakedTransaction($groupId);
                unset($pump);
                gc_collect_cycles();
            }

            if ($echo) {
                cli()->primary('Finished task #'.($total - $index).' for releases');
            }
        }
    }

    protected function makeReleasePump(): ReleasePump
    {
        return new ReleasePump(new ReleaseProcessingService);
    }

    protected function releaseTelemetry(): DistributedWorkerTelemetry
    {
        return app(DistributedWorkerTelemetry::class);
    }

    private function rollBackLeakedTransaction(string $groupId): void
    {
        $connection = DB::connection();
        $level = $connection->transactionLevel();
        if ($level === 0) {
            return;
        }

        Log::warning(sprintf('Release pass for group %s left %d open transaction level(s); rolling back', $groupId, $level));
        try {
            $connection->rollBack(0);
        } catch (\Throwable $e) {
            // A dead connection cannot roll back; dropping it discards the
            // server-side transaction and the next query reconnects.
            Log::warning('Release pass rollback failed, disconnecting: '.$e->getMessage());
            $connection->disconnect();
        }
    }

    /**
     * Put the group supplying the active immutable backfill permit first so its
     * collections reach release and NZB processing before unrelated backlog.
     * The remaining groups retain a stable ID/name order when no pin is active
     * or the pinned group has no eligible collections.
     *
     * @param  array<int, array{id: int|string, name: string}>  $groups
     * @return array<int, array{id: int|string, name: string}>
     */
    protected function prioritizePinnedGroup(array $groups, string $pinnedGroup): array
    {
        usort($groups, static function (array $left, array $right) use ($pinnedGroup): int {
            $leftPinned = $pinnedGroup !== '' && $left['name'] === $pinnedGroup;
            $rightPinned = $pinnedGroup !== '' && $right['name'] === $pinnedGroup;

            if ($leftPinned !== $rightPinned) {
                return $leftPinned ? -1 : 1;
            }

            $idOrder = (int) $left['id'] <=> (int) $right['id'];

            return $idOrder !== 0 ? $idOrder : $left['name'] <=> $right['name'];
        });

        return $groups;
    }

    /**
     * Select actionable groups plus a bounded rotating idle sweep. The sweep is
     * deliberately low-cardinality and prevents delayed/stuck cohorts from
     * starving without launching one child for every historical group.
     *
     * @param  array<int, array{id: int|string, name: string}>  $groups
     * @param  list<int>  $actionableGroupIds
     * @param  list<int>  $readyGroupIds
     * @return array<int, array{id: int|string, name: string}>
     */
    protected function selectActionableGroups(
        array $groups,
        string $pinnedGroup,
        array $actionableGroupIds,
        int $sweepOffset,
        int $sweepSize,
        array $readyGroupIds = [],
    ): array {
        $actionableLookup = array_fill_keys(array_map('intval', $actionableGroupIds), true);
        $readyLookup = array_fill_keys(array_map('intval', $readyGroupIds), true);
        $ready = [];
        $preparing = [];
        $idle = [];
        foreach ($groups as $group) {
            $groupId = (int) $group['id'];
            if (isset($readyLookup[$groupId])) {
                $ready[] = $group;
            } elseif (isset($actionableLookup[$groupId])) {
                $preparing[] = $group;
            } else {
                $idle[] = $group;
            }
        }

        $ready = $this->prioritizePinnedGroup($ready, $pinnedGroup);
        $preparing = $this->prioritizePinnedGroup($preparing, $pinnedGroup);
        $actionable = [...$ready, ...$preparing];
        $idle = $this->prioritizePinnedGroup($idle, '');
        if ($idle === [] || $sweepSize <= 0) {
            return $actionable;
        }

        $offset = max(0, $sweepOffset) % \count($idle);
        $rotated = [...array_slice($idle, $offset), ...array_slice($idle, 0, $offset)];

        return [...$actionable, ...array_slice($rotated, 0, min($sweepSize, \count($idle)))];
    }

    private function nextReleaseSweepOffset(): int
    {
        try {
            $store = Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
            $key = 'nntmux:releases:sweep-cursor';
            if (! $store->has($key)) {
                $store->forever($key, 0);
            }

            $current = max(0, (int) $store->get($key, 0));
            $store->forever($key, $current + 1);

            return $current;
        } catch (\Throwable $e) {
            if (config('app.debug') === true) {
                Log::debug('Release sweep cursor unavailable: '.$e->getMessage());
            }

            return 0;
        }
    }

    public function updatePerGroup(): void
    {
        $groups = DB::select('SELECT id , name FROM usenet_groups WHERE (active = 1 OR backfill = 1)');
        $maxProcesses = (int) Settings::settingValue('releasethreads');

        $count = count($groups);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($groups as $group) {
                $commands[] = $this->buildDnrCommand('update_per_group  '.$group->id);
            }
            $this->runStreamingCommands($commands, $maxProcesses, 'update_per_group'); // @phpstan-ignore argument.type

            return;
        }

        $this->headerStart('update_per_group', $count, $maxProcesses);

        // Process in batches using Laravel's native Concurrency facade
        $batches = array_chunk($groups, max(1, $maxProcesses));

        foreach ($batches as $batchIndex => $batch) {
            $tasks = [];
            foreach ($batch as $group) {
                $command = $this->buildDnrCommand('update_per_group  '.$group->id);
                $tasks[$group->id] = fn () => $this->executeCommand($command);
            }

            try {
                $results = Concurrency::run($tasks, $this->concurrencyTimeout());

                foreach ($results as $groupId => $output) {
                    echo $output;
                    $name = UsenetGroup::getNameByID($groupId);
                    cli()->primary('Finished updating binaries, processing releases and additional postprocessing for group: '.$name);
                }
            } catch (\Throwable $e) {
                Log::error('Update per group batch failed: '.$e->getMessage());
                cli()->error('Batch '.($batchIndex + 1).' failed: '.$e->getMessage());
            }
        }
    }

    public function fixRelNames(string $mode, int $maxPerRun, int $maxThreads): void
    {
        $maxThreads = max(1, min(16, $maxThreads));

        $leftGuids = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'a', 'b', 'c', 'd', 'e', 'f'];

        if ($mode === 'predbft') {
            $preCount = DB::select(
                "SELECT COUNT(p.id) AS num FROM predb p WHERE LENGTH(p.title) >= 15 AND p.title NOT REGEXP '[\"\<\> ]' AND p.searched = 0 AND p.predate < (NOW() - INTERVAL 1 DAY)"
            );
            if (! empty($preCount) && (int) $preCount[0]->num > 0 && $maxPerRun > 0) {
                $leftGuids = \array_slice($leftGuids, 0, (int) ceil($preCount[0]->num / $maxPerRun));
            } else {
                $leftGuids = [];
            }
        }

        $queues = [];
        $idx = 0;
        foreach ($leftGuids as $leftGuid) {
            if ($maxPerRun > 0) {
                $idx++;
                $queues[$idx] = sprintf('%s %s %s %s', $mode, $leftGuid, $maxPerRun, $idx);
            }
        }

        $count = count($queues);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($queues as $queue) {
                // Updated to use new script location (modernized)
                $commands[] = PHP_BINARY.' app/Services/Tmux/Scripts/groupfixrelnames.php "'.$queue.'" true';
            }
            $this->runStreamingCommands($commands, $maxThreads, 'fixRelNames_'.$mode); // @phpstan-ignore argument.type

            return;
        }

        $this->headerStart('fixRelNames_'.$mode, $count, $maxThreads);

        // Process in batches using Laravel's native Concurrency facade
        $batches = array_chunk($queues, max(1, $maxThreads), true);

        foreach ($batches as $batchIndex => $batch) {
            $tasks = [];
            foreach ($batch as $idx => $queue) {
                // Updated to use new script location (modernized)
                $command = PHP_BINARY.' app/Services/Tmux/Scripts/groupfixrelnames.php "'.$queue.'" true';
                $tasks[$idx] = fn () => $this->executeCommand($command);
            }

            try {
                $results = Concurrency::run($tasks, $this->concurrencyTimeout());

                foreach ($results as $taskIdx => $output) {
                    echo $output;
                    cli()->primary('Task #'.$taskIdx.' Finished fixing releases names');
                }
            } catch (\Throwable $e) {
                Log::error('Fix rel names batch failed: '.$e->getMessage());
                cli()->error('Batch '.($batchIndex + 1).' failed: '.$e->getMessage());
            }
        }
    }
}
