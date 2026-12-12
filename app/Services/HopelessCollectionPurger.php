<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CollectionFileCheckStatus;
use App\Models\Collection;
use App\Support\HopelessPurgeShard;
use App\Support\TransientDatabaseError;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes collections whose only binary holds one part of a many-part file
 * long after the collection was first seen.
 *
 * Per-article obfuscated posts give every article its own random subject
 * and poster, so each article becomes a collection of one binary with one
 * part that no later article can join. Depending on the subject shape the
 * part total also lands in totalfiles, so totalfiles is not a filter. A
 * real post of that size arrives within minutes, so after the age cutoff
 * such a collection cannot reach completion and would otherwise sit in the
 * backlog until collection_timeout.
 *
 * Shared by the release worker's cleanup stage and the dedicated
 * hopeless-purge lane, so both apply exactly the same test.
 *
 * The lane can also pass a lower part threshold for collections that only
 * matched the generic regex: obfuscated groups such as boneless post
 * smaller files the same way, and with no group regex behind them those
 * one-part collections are just as dead.
 *
 * The lane can run as several shards; each one only scans the collection
 * ids that fall in its slice. It also stops each sweep at the newest id
 * already past the age cutoff, since nothing above it can be deleted yet.
 */
final class HopelessCollectionPurger
{
    private const int MAX_RETRIES = 5;

    private const int RETRY_BASE_DELAY_US = 20000;

    public function __construct(
        private readonly CollectionCleanupService $collectionCleanupService = new CollectionCleanupService,
    ) {}

    /**
     * Scan one page of collection ids after $after and delete the hopeless ones.
     *
     * `next` is the cursor for the following page, or 0 once the page
     * reached the last collection. $genericMinParts, when set, replaces
     * $minParts for collections that only matched the generic regex. With
     * $shard set, the page holds only ids in that shard's slice. With
     * $maxId set, the page stops at that id and `next` is 0 past it.
     *
     * @return array{next: int, scanned: int, deleted: int}
     *
     * @throws Throwable
     */
    public function purgePage(
        int $groupId,
        int $after,
        DateTimeInterface $cutoff,
        int $minParts,
        int $window,
        bool $echoCLI = false,
        ?int $genericMinParts = null,
        ?HopelessPurgeShard $shard = null,
        ?int $maxId = null,
    ): array {
        $minParts = max(2, $minParts);
        $genericMinParts = $genericMinParts === null ? $minParts : max(2, $genericMinParts);
        $window = max(1, $window);

        $page = $this->retryTransient(
            fn (): array => Collection::query()
                ->whereIn('filecheck', [
                    CollectionFileCheckStatus::Default->value,
                    CollectionFileCheckStatus::CompleteCollection->value,
                ])
                ->where('id', '>', $after)
                ->when($groupId !== 0, static fn ($q) => $q->where('groups_id', $groupId))
                ->when($shard !== null, static fn ($q) => $q->whereRaw('id % ? = ?', [$shard->count, $shard->index]))
                ->when($maxId !== null, static fn ($q) => $q->where('id', '<=', $maxId))
                ->orderBy('id')
                ->limit($window)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all()
        );
        if ($page === []) {
            return ['next' => 0, 'scanned' => 0, 'deleted' => 0];
        }

        $ids = $this->retryTransient(
            static fn (): array => DB::table('collections as c')
                ->join('binaries as b', 'b.collections_id', '=', 'c.id')
                ->whereIn('c.id', $page)
                ->whereNull('c.releases_id')
                ->where('c.dateadded', '<', $cutoff)
                ->groupBy('c.id')
                ->havingRaw('COUNT(b.id) = 1')
                ->havingRaw('MAX(b.currentparts) <= 1')
                ->havingRaw(
                    'MIN(b.totalparts) >= CASE WHEN MAX(c.collection_regexes_id) = ? THEN ? ELSE ? END',
                    [CollectionsCleaningService::REGEX_GENERIC_MATCH, $genericMinParts, $minParts]
                )
                ->pluck('c.id')
                ->map(static fn ($id): int => (int) $id)
                ->all()
        );

        // currentparts can undercount (it is recounted after each chunk
        // commits), so confirm against parts — but only for the few
        // candidates left: inside the HAVING it was counted for every binary
        // of the page (12.7k per page, 0.93 s vs 0.07 s without it).
        if ($ids !== []) {
            $ids = $this->retryTransient(
                static fn (): array => DB::table('binaries as b')
                    ->whereIn('b.collections_id', $ids)
                    ->whereRaw('(SELECT COUNT(*) FROM parts p WHERE p.binaries_id = b.id) <= 1')
                    ->orderBy('b.collections_id')
                    ->pluck('b.collections_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all()
            );
        }

        $deleted = $ids === [] ? 0 : $this->collectionCleanupService->deleteCollectionsAndDescendants(
            $ids,
            'Hopeless single-part collections cleanup',
            $echoCLI
        );

        return [
            'next' => \count($page) < $window ? 0 : max($page),
            'scanned' => \count($page),
            'deleted' => $deleted,
        ];
    }

    /**
     * Newest collection id first seen before $cutoff, or 0 when there is none.
     *
     * The age test is `dateadded < $cutoff`, so no id above this one can be
     * deleted at that cutoff. Newly fetched collections hold the highest
     * ids, and without this bound a sweep spends whole passes on them.
     *
     * @throws Throwable
     */
    public function newestIdBefore(DateTimeInterface $cutoff): int
    {
        return (int) $this->retryTransient(
            static fn (): mixed => Collection::query()->where('dateadded', '<', $cutoff)->max('id')
        );
    }

    /**
     * Lowest id in ($after, $maxId] first seen at or after $cutoff, or 0.
     *
     * Ids and dateadded are not strictly in step: an insert that waited on
     * locks gets a later id than rows stamped after it. A row like that sits
     * below the ceiling yet is still too young to delete, so the lane's
     * high-water mark must stop short of it until it has aged.
     *
     * @throws Throwable
     */
    public function firstIdNotBefore(DateTimeInterface $cutoff, int $after, int $maxId): int
    {
        if ($maxId <= $after) {
            return 0;
        }

        return (int) $this->retryTransient(
            static fn (): mixed => Collection::query()
                ->where('id', '>', $after)
                ->where('id', '<=', $maxId)
                ->where('dateadded', '>=', $cutoff)
                ->min('id')
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     *
     * @throws Throwable
     */
    private function retryTransient(callable $operation): mixed
    {
        $attempt = 0;

        while (true) {
            try {
                return $operation();
            } catch (Throwable $e) {
                if (! TransientDatabaseError::is($e) || $attempt >= self::MAX_RETRIES) {
                    throw $e;
                }

                $attempt++;
                usleep(self::RETRY_BASE_DELAY_US * (2 ** $attempt));
            }
        }
    }
}
