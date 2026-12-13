<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Enums\FileCompletionStatus;
use App\Models\Release;
use App\Models\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class NzbBacklogCreationService
{
    private const int MAX_CANDIDATE_SCAN = 10000;

    private const int ELIGIBILITY_CHUNK_SIZE = 100;

    private const string ELIGIBLE_COUNT_CACHE_KEY = 'nntmux:orchestrator:eligible-nzbs:';

    private const string ELIGIBLE_POSITIVE_CACHE_KEY = 'nntmux:orchestrator:eligible-nzbs-positive:';

    /**
     * A single-part release smaller than this is "tiny" for the real-first
     * NZB order; anything with more than one part, or at least this big, is
     * real and is offered a batch slot first.
     */
    private const int TINY_RELEASE_MAX_BYTES = 1048576;

    /**
     * Release creation's stage 4 acceptance test, character for character.
     *
     * Copied from ReleaseProcessingService::stageFourAcceptable() and pinned
     * against it by ReleaseProcessingCompletionPredicateTest, because the only
     * thing that makes the alignment below worth anything is that the two
     * predicates cannot drift.
     */
    private const string STAGE_FOUR_ACCEPTABLE_SQL = '(SELECT COUNT(b.id) FROM binaries b WHERE b.collections_id = collections.id AND (b.partcheck = ? OR (b.partcheck = ? AND b.totalparts > 0 AND b.currentparts >= CEIL(b.totalparts * ? / 100)))) >= GREATEST(1, CEIL(collections.totalfiles * ? / 100))';

    public function __construct(private readonly NzbService $nzb) {}

    /**
     * @param  array<int, int|string>  $groups
     * @param  array<int, string>  $leftGuids
     * @param  callable(int, int): void|null  $onCreated
     *
     * When candidate counting is requested, candidate_total is exact within
     * the bounded pending-ID scan rather than an unbounded global backlog count.
     * @return array{candidate_total: int, selected: int, scanned: int, scan_exhausted: bool, selection_duration_seconds: float, attempted: int, created: int, failed: int, marked_failed: int, quarantined: int, quarantined_ids: list<int>}
     */
    public function create(
        array $groups = [],
        array $leftGuids = [],
        int $limit = 250,
        bool $markFailed = false,
        string $order = 'asc',
        bool $countCandidates = false,
        ?callable $onCreated = null,
        ?int $scanCap = null,
        bool $quarantineTerminalStale = false,
    ): array {
        $limit = max(1, min(5000, $limit));
        $configuredScanCap = max(
            1,
            min(self::MAX_CANDIDATE_SCAN, (int) config('nntmux.distributed_nzb_scan_cap', self::MAX_CANDIDATE_SCAN))
        );
        $scanCap = $scanCap === null
            ? $configuredScanCap
            : max(1, min($configuredScanCap, $scanCap));
        $order = strtolower($order) === 'desc' ? 'desc' : 'asc';

        $completion = $this->requiredCompletionPercent();
        $selectionStartedAt = hrtime(true);

        $query = $this->pendingIdQuery();
        $this->applyGroupFilter($query, $groups);
        $this->applyLeftGuidFilter($query, $leftGuids);

        $pendingIds = $query
            ->orderBy('id', $order)
            ->limit($scanCap + 1)
            ->pluck('id');
        $hasMorePending = $pendingIds->count() > $scanCap;

        $releases = [];
        $eligibleCount = 0;
        $scanned = 0;
        $pendingIdValues = $pendingIds
            ->take($scanCap)
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
        if ($this->prioritizesRealReleases()) {
            $pendingIdValues = $this->realFirst(
                $this->realPendingIds($groups, $leftGuids, $order, $scanCap),
                $pendingIdValues,
            );
        }
        foreach (array_chunk($pendingIdValues, self::ELIGIBILITY_CHUNK_SIZE) as $pendingIdChunk) {
            $eligibleById = $this->eligibleReleasesByIds($pendingIdChunk, $completion)->keyBy('id');

            foreach ($pendingIdChunk as $pendingId) {
                $scanned++;
                $release = $eligibleById->get($pendingId);
                if (! $release instanceof Release) {
                    continue;
                }

                $eligibleCount++;
                if (count($releases) < $limit) {
                    $releases[] = $release;
                }

                if (! $countCandidates && count($releases) >= $limit) {
                    break 2;
                }
            }
        }
        $candidateTotal = $countCandidates ? $eligibleCount : count($releases);
        $scanExhausted = $hasMorePending && $scanned >= $scanCap && count($releases) < $limit;
        $selectionDurationSeconds = max(0.0, (hrtime(true) - $selectionStartedAt) / 1_000_000_000);

        $result = [
            'candidate_total' => $candidateTotal,
            'selected' => count($releases),
            'scanned' => $scanned,
            'scan_exhausted' => $scanExhausted,
            'selection_duration_seconds' => $selectionDurationSeconds,
            'attempted' => 0,
            'created' => 0,
            'failed' => 0,
            'marked_failed' => 0,
            'quarantined' => 0,
            'quarantined_ids' => [],
        ];

        foreach ($releases as $release) {
            $result['attempted']++;
            if ($this->nzb->writeNzbForReleaseId($release)) {
                $result['created']++;
                if ($onCreated !== null) {
                    $onCreated($result['created'], $candidateTotal);
                }

                continue;
            }

            $result['failed']++;
            if ($markFailed && $this->markReleaseFailed((int) $release->id)) {
                $result['marked_failed']++;
            }
        }

        // An underfilled pass means this lane found the frontier (or its
        // partition of it) drained: make the orchestrator re-probe next cycle
        // rather than trust a cached positive that may now be stale.
        if ($result['selected'] < $limit) {
            $this->forgetEligiblePositive($configuredScanCap);
        }

        if ($quarantineTerminalStale && $result['selected'] === 0 && $this->hasFreshActiveOrchestratorLease()) {
            $result['quarantined_ids'] = $this->quarantineTerminalStale(
                $pendingIdValues,
                $limit,
                $order,
            );
            $result['quarantined'] = count($result['quarantined_ids']);
        }

        return $result;
    }

    /**
     * Count exact actionable candidates within the same bounded selector used
     * by the worker, without creating files or mutating release state.
     */
    public function eligibleCandidateCount(int $scanCap = self::MAX_CANDIDATE_SCAN): int
    {
        $scanCap = max(1, min(self::MAX_CANDIDATE_SCAN, $scanCap));
        $completion = $this->requiredCompletionPercent();
        $pendingIds = $this->pendingIdQuery()
            ->orderByDesc('id')
            ->limit($scanCap)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $eligible = 0;
        foreach (array_chunk($pendingIds, self::ELIGIBILITY_CHUNK_SIZE) as $chunk) {
            // A COUNT on the same predicate: the rows and the category tree
            // the selector loads are not needed for a number.
            $eligible += $this->eligibleQueryByIds($chunk, $completion)?->count() ?? 0;
        }

        return $eligible;
    }

    /**
     * Whether the bounded selector has at least one actionable candidate.
     *
     * Same pending window and predicate as eligibleCandidateCount(), but it
     * stops at the first chunk with an eligible row and loads no relations.
     * With ~6.7k pending IDs the count is ~68 chunks and ~200 queries; the
     * usual answer here costs the pluck plus two queries.
     */
    public function hasEligibleCandidate(int $scanCap = self::MAX_CANDIDATE_SCAN): bool
    {
        $scanCap = max(1, min(self::MAX_CANDIDATE_SCAN, $scanCap));
        $completion = $this->requiredCompletionPercent();
        $pendingIds = $this->pendingIdQuery()
            ->orderByDesc('id')
            ->limit($scanCap)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        foreach (array_chunk($pendingIds, self::ELIGIBILITY_CHUNK_SIZE) as $chunk) {
            $query = $this->eligibleQueryByIds($chunk, $completion);
            if ($query !== null && $query->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The orchestrator snapshot's eligible-NZB figure: the exact count cached
     * for eligible_count_ttl_seconds, with its "> 0" side trusted from the
     * cache and its "=== 0" side re-probed every call.
     *
     * Cache first (it10): a cached positive count is returned with no query
     * while a positive probe younger than eligible_positive_ttl_seconds backs
     * it. A cached 0, a missing count, or an expired positive marker runs the
     * hasEligibleCandidate() probe as before, so new candidates are still
     * seen on the next cycle. Before this, the probe ran on every cycle (3-7
     * chunk queries, ~5% of MariaDB time on 2026-12-13) only to confirm a
     * count of ~5.7k that had been stable for 30 minutes.
     *
     * Staleness: a cached positive can outlive the candidates behind it once
     * the nzb lane drains them. Every consumer reads only "> 0" / "=== 0",
     * and the one that matters is the current-forward gate, which waits for
     * eligibleNzbs === 0. Two bounds keep that wait short: the positive
     * marker expires after eligible_positive_ttl_seconds (60 s, ~3 cycles,
     * capped at the count TTL), and create() drops the marker whenever a
     * lane pass selects fewer releases than its limit, which is how the lane
     * observes a drained frontier, so the next cycle re-probes. Dropping it
     * is always safe: it only costs one probe.
     *
     * eligible_positive_ttl_seconds = 0 restores the probe on every call
     * (#122); eligible_early_exit = false restores the exact count every
     * call.
     */
    public function eligibleCandidateSignal(int $scanCap = self::MAX_CANDIDATE_SCAN): int
    {
        // Clamped here as create() clamps its cap, so both sides name the
        // same cache keys whatever NNTMUX_DISTRIBUTED_NZB_SCAN_CAP says.
        $scanCap = max(1, min(self::MAX_CANDIDATE_SCAN, $scanCap));
        if (! (bool) config('nntmux.orchestrator.eligible_early_exit', true)) {
            return $this->eligibleCandidateCount($scanCap);
        }

        $cached = $this->cacheGet(self::ELIGIBLE_COUNT_CACHE_KEY.$scanCap);
        $positiveTtl = $this->positiveTtl();
        if ($positiveTtl > 0
            && is_int($cached) && $cached > 0
            && $this->cacheGet(self::ELIGIBLE_POSITIVE_CACHE_KEY.$scanCap) === 1) {
            return $cached;
        }

        if (! $this->hasEligibleCandidate($scanCap)) {
            $this->cacheEligibleCount($scanCap, 0);
            $this->forgetEligiblePositive($scanCap);

            return 0;
        }

        if ($positiveTtl > 0) {
            $this->cachePut(self::ELIGIBLE_POSITIVE_CACHE_KEY.$scanCap, 1, $positiveTtl);
        }
        if (is_int($cached) && $cached > 0) {
            return $cached;
        }

        $count = $this->eligibleCandidateCount($scanCap);
        $this->cacheEligibleCount($scanCap, $count);

        // The rows can move between the two reads; the decision follows the
        // boolean read first.
        return max(1, $count);
    }

    /**
     * Drop the trusted-positive marker so the next eligibleCandidateSignal()
     * call re-probes instead of answering from the cached count.
     */
    public function forgetEligiblePositive(int $scanCap = self::MAX_CANDIDATE_SCAN): void
    {
        $scanCap = max(1, min(self::MAX_CANDIDATE_SCAN, $scanCap));
        try {
            Cache::store($this->signalStore())->forget(self::ELIGIBLE_POSITIVE_CACHE_KEY.$scanCap);
        } catch (Throwable) {
            // No cache: there is no marker to trust either.
        }
    }

    private function positiveTtl(): int
    {
        $countTtl = max(1, (int) config('nntmux.orchestrator.eligible_count_ttl_seconds', 120));

        return min($countTtl, max(0, (int) config('nntmux.orchestrator.eligible_positive_ttl_seconds', 60)));
    }

    private function cacheEligibleCount(int $scanCap, int $count): void
    {
        $ttl = max(1, (int) config('nntmux.orchestrator.eligible_count_ttl_seconds', 120));
        // No cache: the next call recounts, as before this cache existed.
        $this->cachePut(self::ELIGIBLE_COUNT_CACHE_KEY.$scanCap, $count, $ttl);
    }

    private function cacheGet(string $key): mixed
    {
        try {
            return Cache::store($this->signalStore())->get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function cachePut(string $key, int $value, int $ttl): void
    {
        try {
            Cache::store($this->signalStore())->put($key, $value, $ttl);
        } catch (Throwable) {
            // A missing entry only costs a probe or a recount next call.
        }
    }

    private function signalStore(): string
    {
        return (string) config('nntmux.orchestrator.state_store', 'redis');
    }

    /**
     * Pending IDs of releases that are not tiny single-part posts, in the
     * lane's own order.
     *
     * A flood of 1-part, sub-MiB releases (boneless cat-20 junk from
     * <hex>@<hex>.invalid posters, ~2.4k/h from 2026-12-13 04:00 UTC) arrives
     * faster than the lane's 5-per-run drain, and with --order=desc the
     * newest junk always sorts ahead of older real releases, which then wait
     * for the flood to end. Scanning this class first gives real releases the
     * batch slots; tiny ones still fill whatever slots are left, so they are
     * delayed, never skipped.
     *
     * Same (nzbstatus, id) index range as the main pending scan, with the
     * class test applied on the row: ~20 ms for 6.3k pending rows on live.
     *
     * @param  array<int, int|string>  $groups
     * @param  array<int, string>  $leftGuids
     * @return list<int>
     */
    private function realPendingIds(array $groups, array $leftGuids, string $order, int $scanCap): array
    {
        $query = $this->pendingIdQuery();
        $this->applyGroupFilter($query, $groups);
        $this->applyLeftGuidFilter($query, $leftGuids);

        return $query
            ->where(static function ($query): void {
                $query->where('totalpart', '>', 1)
                    ->orWhere('size', '>=', self::TINY_RELEASE_MAX_BYTES);
            })
            ->orderBy('id', $order)
            ->limit($scanCap)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Real releases first, then the rest of the usual pending window, each
     * in the order it was selected in and with no ID twice.
     *
     * @param  list<int>  $realIds
     * @param  list<int>  $pendingIds
     * @return list<int>
     */
    private function realFirst(array $realIds, array $pendingIds): array
    {
        if ($realIds === []) {
            return $pendingIds;
        }

        $seen = array_flip($realIds);
        $rest = array_values(array_filter(
            $pendingIds,
            static fn (int $id): bool => ! isset($seen[$id])
        ));

        return [...$realIds, ...$rest];
    }

    private function prioritizesRealReleases(): bool
    {
        return (bool) config('nntmux.nzb_priority_real_first', true);
    }

    /**
     * @return Builder<Release>
     */
    private function pendingIdQuery(): Builder
    {
        $query = Release::query();
        $query->getQuery()->forceIndex('ix_releases_nzbstatus_id');

        return $query
            ->where('nzbstatus', '=', NzbService::NZB_NONE)
            ->select('id');
    }

    /**
     * @param  list<int>  $releaseIds
     * @return EloquentCollection<int, Release>
     */
    private function eligibleReleasesByIds(array $releaseIds, int $completion): EloquentCollection
    {
        $query = $this->eligibleQueryByIds($releaseIds, $completion);
        if ($query === null) {
            return new EloquentCollection;
        }

        return $query
            ->with('category.parent')
            ->select(['id', 'guid', 'name', 'categories_id', 'groups_id', 'leftguid', 'nzbstatus'])
            ->get();
    }

    /**
     * The eligibility predicate over the given IDs, or null when none passes
     * the counter-complete pre-filter.
     *
     * @param  list<int>  $releaseIds
     * @return Builder<Release>|null
     */
    private function eligibleQueryByIds(array $releaseIds, int $completion): ?Builder
    {
        $releaseIds = array_values(array_unique(array_map('intval', $releaseIds)));
        if ($releaseIds === []) {
            return null;
        }

        $counterCompleteIds = $this->counterCompleteReleaseIds($releaseIds, $completion);
        if ($counterCompleteIds === []) {
            return null;
        }

        $query = Release::query();
        if (DB::getDriverName() !== 'sqlite') {
            $query->getQuery()->forceIndex('PRIMARY');
        }

        return $query
            ->whereIn('releases.id', $counterCompleteIds)
            ->where('nzbstatus', '=', NzbService::NZB_NONE)
            ->where(function ($query): void {
                $query->selectRaw('1')
                    ->from('collections')
                    ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                    ->whereColumn('collections.releases_id', 'releases.id')
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('parts')
                            ->whereColumn('parts.binaries_id', 'binaries.id')
                            ->limit(1);
                    })
                    ->limit(1);
            }, '=', null);
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<int>
     */
    private function counterCompleteReleaseIds(array $releaseIds, int $completion): array
    {
        $query = Release::query();
        if (DB::getDriverName() !== 'sqlite') {
            $query->getQuery()->forceIndex('PRIMARY');
        }

        return $query
            ->whereIn('releases.id', $releaseIds)
            ->where('nzbstatus', '=', NzbService::NZB_NONE)
            ->where(function ($query): void {
                $query->selectRaw('1')
                    ->from('collections')
                    ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                    ->whereColumn('collections.releases_id', 'releases.id')
                    ->limit(1);
            }, '!=', null)
            ->where(function ($query) use ($completion): void {
                $this->applyShortCollectionClause($query, $completion);
            }, '=', null)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Subquery selecting one collection of the release that is not complete
     * enough to write, used as an anti-join.
     *
     * Two definitions of "not complete enough", chosen by
     * NNTMUX_NZB_ALIGN_RELEASE_COMPLETION.
     *
     * Default (false) keeps the historical rule: a single short binary
     * anywhere in the release blocks the NZB. That is strictly harsher than
     * the rule release creation applied when it accepted the release in the
     * first place -- stage 4 accepts a collection once
     * GREATEST(1, CEIL(totalfiles * completion / 100)) of its binaries are
     * complete, so with completionpercent at 94 it tolerates up to 6% short
     * files. The gap is not theoretical: 4,543 releases older than 48 hours
     * sit at nzbstatus = 0 with no path forward, pinning 66M parts rows,
     * because they were created under one rule and are being judged by
     * another.
     *
     * When enabled, the gate applies stage 4's own predicate per collection,
     * reusing its SQL verbatim and negating it, so "write the NZB" means
     * exactly "release creation would still accept this".
     *
     * This stays behind a flag that defaults to the current behaviour because
     * turning it on makes releases writable that have been unwritable for
     * weeks, and writing an NZB deletes the release's collections, binaries
     * and parts. The deletion is not a separate sweep that could run away:
     * NzbService does it inline per release, in 500-row chunks, as each NZB is
     * written. So the backlog drains at the NZB worker's own per-run limit and
     * not faster -- but mind which limit that is: distributed_nzb_limit only
     * applies without a fresh active lease, and with one the lane takes
     * orchestrator_nzb_limit clamped to 5..20 instead. To hold the drain at a
     * rate you chose, set distributed_nzb_limit_max, which caps both.
     *
     * @param  Builder<Release>|QueryBuilder  $query
     */
    private function applyShortCollectionClause(Builder|QueryBuilder $query, int $completion): void
    {
        if (! $this->alignsWithReleaseCompletion()) {
            $query->selectRaw('1')
                ->from('collections')
                ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                ->whereColumn('collections.releases_id', 'releases.id')
                ->where(function ($query) use ($completion): void {
                    $query->whereRaw('binaries.currentparts < CEIL(binaries.totalparts * ? / 100)', [$completion])
                        ->orWhere('binaries.totalparts', '<=', 0);
                })
                ->limit(1);

            return;
        }

        $query->selectRaw('1')
            ->from('collections')
            ->whereColumn('collections.releases_id', 'releases.id')
            ->whereRaw('NOT ('.self::STAGE_FOUR_ACCEPTABLE_SQL.')', [
                FileCompletionStatus::Complete->value,
                FileCompletionStatus::Incomplete->value,
                $completion,
                $completion,
            ])
            ->limit(1);
    }

    private function alignsWithReleaseCompletion(): bool
    {
        return (bool) config('nntmux.nzb_align_release_completion', false);
    }

    private function requiredCompletionPercent(): int
    {
        $completion = (int) Settings::settingValue('completionpercent');
        if ($completion <= 0) {
            return 100;
        }

        return min(100, $completion);
    }

    /**
     * @param  Builder<Release>  $query
     * @param  array<int, int|string>  $groups
     */
    private function applyGroupFilter(Builder $query, array $groups): void
    {
        $groups = array_values(array_filter(array_map(
            static fn (int|string $group): string => trim((string) $group),
            $groups
        )));
        if ($groups === []) {
            return;
        }

        $groupIds = [];
        $groupNames = [];
        foreach ($groups as $group) {
            if (is_numeric($group)) {
                $groupIds[] = (int) $group;
            } else {
                $groupNames[] = $group;
            }
        }

        if ($groupNames !== []) {
            $groupIds = array_merge(
                $groupIds,
                DB::table('usenet_groups')
                    ->whereIn('name', $groupNames)
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all()
            );
        }

        $query->getQuery()->forceIndex('ix_releases_nzb_backlog_partition');
        $query->whereIn('groups_id', array_values(array_unique($groupIds)));
    }

    /**
     * @param  Builder<Release>  $query
     * @param  array<int, string>  $leftGuids
     */
    private function applyLeftGuidFilter(Builder $query, array $leftGuids): void
    {
        $leftGuids = array_values(array_unique(array_filter(array_map(
            static fn (string $leftGuid): string => strtolower(trim($leftGuid)),
            $leftGuids
        ))));
        if ($leftGuids === []) {
            return;
        }

        $query->whereIn('leftguid', $leftGuids);
    }

    private function markReleaseFailed(int $releaseId): bool
    {
        return DB::table('releases')
            ->where('id', $releaseId)
            ->where('nzbstatus', NzbService::NZB_NONE)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('collections')
                    ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                    ->join('parts', 'parts.binaries_id', '=', 'binaries.id')
                    ->whereColumn('collections.releases_id', 'releases.id')
                    ->limit(1);
            })
            ->update(['nzbstatus' => NzbService::NZB_FAILED]) === 1;
    }

    /**
     * @param  list<int>  $pendingIds
     * @return list<int>
     */
    private function quarantineTerminalStale(array $pendingIds, int $limit, string $order): array
    {
        if ($pendingIds === []) {
            return [];
        }

        $cutoff = now()->subHours((int) config('nntmux.distributed_nzb_terminal_stale_hours', 168));
        $completion = $this->requiredCompletionPercent();
        $ids = Release::query()
            ->whereIn('id', $pendingIds)
            ->where('nzbstatus', NzbService::NZB_NONE)
            ->where('adddate', '<=', $cutoff)
            ->where(function ($query): void {
                $query->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('collections')
                        ->whereColumn('collections.releases_id', 'releases.id');
                })->orWhereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('usenet_groups')
                        ->whereColumn('usenet_groups.id', 'releases.groups_id')
                        ->where('usenet_groups.active', 0)
                        ->where('usenet_groups.backfill', 0);
                });
            })
            ->where(fn ($query) => $this->applyCurrentlyIneligiblePredicate($query, $completion))
            ->orderBy('id', $order)
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($ids === []) {
            return [];
        }

        $quarantined = [];
        foreach ($ids as $id) {
            if (! $this->hasFreshActiveOrchestratorLease()) {
                break;
            }
            $updated = DB::table('releases')
                ->where('id', $id)
                ->where('nzbstatus', NzbService::NZB_NONE)
                ->where('adddate', '<=', $cutoff)
                ->where(function ($query): void {
                    $query->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('collections')
                            ->whereColumn('collections.releases_id', 'releases.id');
                    })->orWhereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('usenet_groups')
                            ->whereColumn('usenet_groups.id', 'releases.groups_id')
                            ->where('usenet_groups.active', 0)
                            ->where('usenet_groups.backfill', 0);
                    });
                })
                ->where(fn ($query) => $this->applyCurrentlyIneligiblePredicate($query, $completion))
                ->update(['nzbstatus' => NzbService::NZB_FAILED]);
            if ($updated === 1) {
                $quarantined[] = $id;
            }
        }

        if ($quarantined !== []) {
            Settings::query()->updateOrCreate(
                ['name' => 'nzb_quarantine_last_ids'],
                ['value' => implode(',', $quarantined)],
            );
            Settings::query()->updateOrCreate(
                ['name' => 'nzb_quarantine_last_at'],
                ['value' => now()->toIso8601String()],
            );
            Settings::forgetCachedSettings();
            Log::notice('NNTmux terminal-stale NZB quarantine applied.', [
                'release_ids' => $quarantined,
                'cutoff' => $cutoff->toIso8601String(),
            ]);
        }

        return $quarantined;
    }

    /** @param Builder<Release>|QueryBuilder $query */
    private function applyCurrentlyIneligiblePredicate(Builder|QueryBuilder $query, int $completion): void
    {
        $query->whereNotExists(function ($query): void {
            $query->selectRaw('1')
                ->from('collections')
                ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                ->whereColumn('collections.releases_id', 'releases.id');
        })->orWhereExists(function ($query) use ($completion): void {
            // Same definition of "short" the selection gate uses, so the
            // completion-alignment flag cannot leave this path quarantining a
            // release the gate has just started accepting.
            $this->applyShortCollectionClause($query, $completion);
        })->orWhereExists(function ($query): void {
            $query->selectRaw('1')
                ->from('collections')
                ->join('binaries', 'binaries.collections_id', '=', 'collections.id')
                ->whereColumn('collections.releases_id', 'releases.id')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('parts')
                        ->whereColumn('parts.binaries_id', 'binaries.id');
                });
        });
    }

    private function hasFreshActiveOrchestratorLease(): bool
    {
        $settings = Settings::query()
            ->whereIn('name', ['orchestrator_mode', 'orchestrator_lease_until'])
            ->pluck('value', 'name');

        return (string) $settings->get('orchestrator_mode', '') === 'active'
            && (int) $settings->get('orchestrator_lease_until', 0) >= time();
    }
}
