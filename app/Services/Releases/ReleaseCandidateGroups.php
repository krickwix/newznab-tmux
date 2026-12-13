<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Models\UsenetGroup;
use App\Services\Runners\ReleasesRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the release lane's per-pass group-readiness query against a cached
 * list of active/backfill group ids.
 *
 * `active = 1 OR backfill = 1` cannot use an index (backfill has none), so
 * ReleasesRunner::GROUP_READINESS_SQL read all ~111k usenet_groups rows by
 * PRIMARY on every pass (35 of its 51-69 ms, about 7.8 % of the lane's DB
 * time at one pass every ~11 s). The same statement restricted to
 * `g.id IN (<cached ids>)` reads 35 rows and returned the same rows in
 * 5-7 ms on live data (it13).
 *
 * The id list is refreshed every releases_candidate_groups_cache_seconds,
 * so a newly enabled group joins the lane that much later at worst. The
 * per-group EXISTS probes still run on every pass, so readiness itself is
 * never stale. 0 restores the original statement; any cache failure or an
 * empty id list falls back to it too.
 */
class ReleaseCandidateGroups
{
    public const string CACHE_KEY = 'nntmux:releases:candidate-group-ids';

    private const string GROUP_FILTER = 'WHERE (g.active = 1 OR g.backfill = 1)';

    /** @return list<object> */
    public function readinessRows(): array
    {
        $ttl = self::cacheSeconds();
        if ($ttl <= 0) {
            return $this->select(ReleasesRunner::GROUP_READINESS_SQL);
        }

        try {
            $ids = Cache::store((string) config('nntmux.distributed_lock_store', 'redis'))
                ->remember(self::CACHE_KEY, $ttl, static fn (): array => self::candidateGroupIds());
        } catch (Throwable $e) {
            Log::warning('Release candidate-group cache failed, using the full readiness query: '.$e->getMessage());

            return $this->select(ReleasesRunner::GROUP_READINESS_SQL);
        }

        $ids = \is_array($ids) ? array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)) : [];
        if ($ids === []) {
            return $this->select(ReleasesRunner::GROUP_READINESS_SQL);
        }

        return $this->select(self::readinessSqlForGroupIds(\count($ids)), $ids);
    }

    /** The readiness statement with the group filter replaced by an id list of $count placeholders. */
    public static function readinessSqlForGroupIds(int $count): string
    {
        $placeholders = implode(', ', array_fill(0, max(1, $count), '?'));
        $sql = str_replace(self::GROUP_FILTER, 'WHERE g.id IN ('.$placeholders.')', ReleasesRunner::GROUP_READINESS_SQL, $replaced);
        if ($replaced !== 1) {
            throw new \LogicException('GROUP_READINESS_SQL no longer contains its active/backfill filter.');
        }

        return $sql;
    }

    /**
     * @param  list<int>  $bindings
     * @return list<object>
     */
    protected function select(string $sql, array $bindings = []): array
    {
        return DB::select($sql, $bindings);
    }

    public static function cacheSeconds(): int
    {
        return min(3600, max(0, (int) config('nntmux.releases_candidate_groups_cache_seconds', 120)));
    }

    /** @return list<int> */
    private static function candidateGroupIds(): array
    {
        return UsenetGroup::query()
            ->where('active', 1)
            ->orWhere('backfill', 1)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
