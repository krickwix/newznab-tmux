<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\HopelessCollectionPurger;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Support\HopelessPurgeShard;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Runs the hopeless single-part collection test over every group, page by
 * page, until it has scanned its range or hits its deadline.
 *
 * The release worker runs the same test as one 2,000-row page per slice,
 * shared with every other release stage, and waits 6 hours. A busy
 * obfuscated group such as boneless adds ~400k such collections an hour, so
 * this lane runs it on its own with a shorter age and larger pages.
 *
 * Most passes are incremental: they scan only the ids between a high-water
 * mark and the newest collection already past the age cutoff, then move the
 * mark up. A collection scanned once at the cutoff rarely turns hopeless
 * later: its binary and part counts only grow, and totalparts, the regex id
 * and dateadded never change. The exceptions are rare (a releases_id reset
 * to NULL, a filecheck reset, binaries or parts removed by repair), so a
 * full sweep over every id still runs on the first pass in each process and
 * then every nntmux.hopeless_purge_full_sweep_minutes (0 = every pass). A
 * full sweep cut short by its deadline keeps its cursor and resumes on the
 * next pass. The mark never passes a collection still younger than the
 * cutoff: ids and dateadded are not strictly in step when inserts wait on
 * locks, so such a row is scanned again once it has aged.
 *
 * With --shard=i/N (or NNTMUX_HOPELESS_PURGE_SHARD) the run only scans ids
 * with id % N = i and keeps a cursor and mark of its own, so N replicas can
 * sweep the table in parallel.
 */
final class PurgeHopelessCollections extends Command
{
    public const string CURSOR_KEY = 'nntmux:hopeless-purge:cursor';

    public const string HIGH_WATER_SUFFIX = ':high-water';

    public const string FULL_SWEEP_AT_SUFFIX = ':full-sweep-at';

    /**
     * Cursor keys whose first full sweep this process has already started.
     *
     * @var array<string, true>
     */
    private static array $sweptSinceStart = [];

    protected $signature = 'nntmux:purge-hopeless-collections
        {--age-minutes= : Minimum collection age; defaults to nntmux.hopeless_purge_age_minutes}
        {--window= : Collections scanned per page}
        {--deadline= : Seconds before the run stops and keeps its cursor}
        {--group=0 : Restrict to one group id (0 = all groups)}
        {--generic-min-parts= : Part threshold for generic-regex-only collections; 0 = same as min_parts}
        {--shard= : Scan only ids with id % N = i, written i/N; defaults to nntmux.hopeless_purge_shard}
        {--full : Start a full sweep from the first id instead of an incremental pass}';

    protected $description = 'Delete one-part collections of per-article obfuscated posts, all groups';

    public function __construct(
        private readonly HopelessCollectionPurger $purger,
        private readonly DistributedWorkerTelemetry $workerTelemetry,
    ) {
        parent::__construct();
    }

    /** @internal Forget which sweeps this process started; for tests. */
    public static function resetProcessState(): void
    {
        self::$sweptSinceStart = [];
    }

    public function handle(): int
    {
        try {
            $shard = $this->option('shard') !== null
                ? HopelessPurgeShard::parse((string) $this->option('shard'))
                : HopelessPurgeShard::fromConfig();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $ageMinutes = (int) ($this->option('age-minutes') ?? config('nntmux.hopeless_purge_age_minutes', 0));
        if ($ageMinutes <= 0) {
            $this->info('Hopeless purge disabled (age is 0).');

            return self::SUCCESS;
        }
        $window = max(100, (int) ($this->option('window') ?? config('nntmux.hopeless_purge_window', 20_000)));
        $deadline = microtime(true) + max(1, (int) ($this->option('deadline') ?? config('nntmux.hopeless_purge_deadline_seconds', 240)));
        $groupId = max(0, (int) $this->option('group'));
        $minParts = (int) config('nntmux.release_hopeless_singleton_min_parts', 50);
        $genericMinParts = (int) ($this->option('generic-min-parts') ?? config('nntmux.hopeless_purge_generic_min_parts', 0));
        $genericMinParts = $genericMinParts > 0 ? min($genericMinParts, $minParts) : null;
        $cutoff = now()->subMinutes($ageMinutes);
        $cursorKey = self::CURSOR_KEY.':'.$groupId.($shard === null ? '' : ':'.$shard->suffix());

        $ceiling = $this->purger->newestIdBefore($cutoff);
        if ($ceiling === 0) {
            $this->info(sprintf('No collection is older than %d min yet.', $ageMinutes));

            return self::SUCCESS;
        }

        $mark = $this->readInt($cursorKey.self::HIGH_WATER_SUFFIX);
        $firstInProcess = ! isset(self::$sweptSinceStart[$cursorKey]);
        $restart = $firstInProcess || $mark === null || (bool) $this->option('full');
        $cursor = $restart ? 0 : (int) $this->readInt($cursorKey);
        $full = $restart || $cursor > 0 || $this->fullSweepDue($cursorKey);
        $mark ??= 0;

        $page = fn (int $after, int $maxId): array => $this->purger->purgePage(
            $groupId, $after, $cutoff, $minParts, $window, false, $genericMinParts, $shard, $maxId
        );
        $scanned = $deleted = 0;
        $finished = false;

        if ($full) {
            self::$sweptSinceStart[$cursorKey] = true;
            // A first sweep with no mark yet still needs one, so that a sweep
            // cut short by its deadline resumes instead of restarting at 0.
            $this->writeInt($cursorKey.self::HIGH_WATER_SUFFIX, $mark);
            $after = $cursor;
            $finished = $after >= $ceiling;
            while (! $finished) {
                $result = $page($after, $ceiling);
                $scanned += $result['scanned'];
                $deleted += $result['deleted'];
                $after = $result['next'];
                $finished = $after === 0;
                $this->writeInt($cursorKey, $after);
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
            if ($finished) {
                $after = 0;
                $this->writeInt($cursorKey, 0);
                $this->writeInt($cursorKey.self::FULL_SWEEP_AT_SUFFIX, now()->getTimestamp());
                $mark = max($mark, $this->safeLimit($mark, $ceiling, $cutoff));
                $this->writeInt($cursorKey.self::HIGH_WATER_SUFFIX, $mark);
            }
        } else {
            $limit = $this->safeLimit($mark, $ceiling, $cutoff);
            while ($mark < $limit) {
                $result = $page($mark, $limit);
                $scanned += $result['scanned'];
                $deleted += $result['deleted'];
                $mark = $result['next'] === 0 ? $limit : max($mark, $result['next']);
                $this->writeInt($cursorKey.self::HIGH_WATER_SUFFIX, $mark);
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
            $after = $mark;
        }

        if ($scanned > 0) {
            $this->workerTelemetry->recordItem('hopeless-purge', 'collection', 'scanned', $scanned);
        }
        if ($deleted > 0) {
            $this->workerTelemetry->recordItem('hopeless-purge', 'collection', 'deleted', $deleted);
        }
        $this->info(sprintf(
            'Scanned %d collections, deleted %d hopeless (age >= %d min)%s; cursor %d of %d. mode=%s high_water=%d',
            $scanned,
            $deleted,
            $ageMinutes,
            $shard === null ? '' : ' in '.$shard->suffix(),
            $after,
            $ceiling,
            $full ? ($finished ? 'full_sweep_done' : 'full_sweep_partial') : 'incremental',
            $mark,
        ));

        return self::SUCCESS;
    }

    /**
     * Highest id the mark may reach: the ceiling, or just below the first id
     * above $after that is still younger than the cutoff.
     */
    private function safeLimit(int $after, int $ceiling, DateTimeInterface $cutoff): int
    {
        if ($after >= $ceiling) {
            return $after;
        }
        $young = $this->purger->firstIdNotBefore($cutoff, $after, $ceiling);

        return $young === 0 ? $ceiling : max($after, $young - 1);
    }

    private function fullSweepDue(string $cursorKey): bool
    {
        $minutes = max(0, (int) config('nntmux.hopeless_purge_full_sweep_minutes', 60));
        if ($minutes === 0) {
            return true;
        }
        $last = $this->readInt($cursorKey.self::FULL_SWEEP_AT_SUFFIX);

        return $last === null || now()->getTimestamp() - $last >= $minutes * 60;
    }

    private function store(): Repository
    {
        return Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
    }

    private function readInt(string $key): ?int
    {
        try {
            $value = $this->store()->get($key);
        } catch (Throwable) {
            return null;
        }

        return $value === null ? null : max(0, (int) $value);
    }

    private function writeInt(string $key, int $value): void
    {
        try {
            $this->store()->forever($key, max(0, $value));
        } catch (Throwable) {
            // Without the cache the next run starts a full sweep; still safe.
        }
    }
}
