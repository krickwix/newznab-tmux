<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Support\Utf8;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Handles binary record creation and updates during header storage.
 */
final class BinaryHandler
{
    /**
     * Hard upper bound on the number of rows packed into a single SQL
     * statement (multi-row INSERT, OR-clause SELECT, etc.). Keeps the
     * generated SQL string and PDO parameter list bounded regardless of
     * how many headers the caller passes in.
     */
    private const MAX_SQL_ROWS_PER_STATEMENT = 500;

    /**
     * A binary stops taking parts once it holds this many times its declared
     * part count (and at least OVERFLOW_MIN_PARTS). binaryhash is
     * md5(name + poster + group), so every repost of an identical subject
     * folds into one row: on 2026-11-26 one alt.binaries.boneless file
     * declared 250 parts and held 64,235. Every header chunk touching it
     * X-locked that row for the whole ~2.4 s chunk transaction, and 81% of
     * all ingest row-lock waits queued behind it. Such a binary can never
     * become a release, so further parts are skipped, not failed: they do
     * not go to part repair and never take the row lock.
     */
    private const OVERFLOW_PART_RATIO = 4;

    private const OVERFLOW_MIN_PARTS = 1000;

    /** @var array<int, array{Size: int, Parts: int}> Pending binary updates */
    private array $binariesUpdate = [];

    /** @var array<int, true> Binaries that received parts in this batch; recounted after commit */
    private array $touchedBinaryIds = [];

    /** @var array<int, true> IDs of binaries created in this batch */
    private array $insertedBinaryIds = [];

    /** @var array<string, array{CollectionID: int, BinaryID: int}> Processed articles */
    private array $articles = [];

    /** @var array<int, true> Existing binaries found over the overflow limit in this batch */
    private array $overflowedBinaryIds = [];

    /** @var array<int, true> Header indexes skipped because their binary overflowed */
    private array $overflowSkippedIndexes = [];

    /**
     * Binaries that crossed the overflow limit INSIDE this batch: their DB
     * counter was still under it, but the headers of this batch alone pushed
     * them over. The parts taken before the limit are kept and recounted, so
     * the next batch sees the raised counter and skips the binary outright.
     *
     * @var array<int, true>
     */
    private array $inBatchOverflowedBinaryIds = [];

    /** @var array<int, true> Header indexes skipped by the in-batch limit (subset of overflowSkippedIndexes) */
    private array $inBatchCappedIndexes = [];

    /** @var array<int, array{0: int, 1: int}> binary id => [currentparts as read, totalparts] */
    private array $partBudgets = [];

    /** @var array<int, int> binary id => parts attributed in this batch */
    private array $batchPartCounts = [];

    /** Recount ids dropped because the binary already overflowed (process lifetime). */
    private int $recountOverflowSkips = 0;

    /** @var array<int, array{0:int,1:int}> binaries id => [parts, bytes] this batch inserted, exactly known */
    private array $insertedPartTally = [];

    public function __construct(
        private ?DeferredPartRecounts $deferredRecounts = null,
        private ?IncrementalPartRecounts $incrementalRecounts = null,
    ) {}

    /**
     * The binary identity a header resolves to inside its collection.
     *
     * Extracted so CollectionFileNumberAllocator can ask "does this file already
     * exist in this collection, and at which ordinal?" with exactly the identity
     * the insert will use. If the two ever disagree, the allocator hands out an
     * ordinal for a file the insert then matches to a different row -- which is
     * the failure the allocator exists to prevent.
     */
    public static function binaryHash(string $name, string $fromName, int $groupId): string
    {
        return md5($name.$fromName.$groupId);
    }

    /**
     * Reset state for a new batch.
     */
    public function reset(): void
    {
        $this->binariesUpdate = [];
        $this->touchedBinaryIds = [];
        $this->insertedBinaryIds = [];
        $this->articles = [];
        $this->overflowedBinaryIds = [];
        $this->overflowSkippedIndexes = [];
        $this->inBatchOverflowedBinaryIds = [];
        $this->inBatchCappedIndexes = [];
        $this->partBudgets = [];
        $this->batchPartCounts = [];
        $this->insertedPartTally = [];
    }

    /**
     * Rows the committed batch inserted per binary (PartHandler::
     * insertedPartTally()). Only these binaries may take the incremental
     * recount; every other one is counted exactly.
     *
     * @param  array<int, array{0:int,1:int}>  $tally  binaries id => [parts, bytes]
     */
    public function noteInsertedParts(array $tally): void
    {
        $this->insertedPartTally = $tally;
    }

    /**
     * Header indexes from the last getOrCreateBinaries() call that resolved to
     * an overflowed binary. They keep their binary id in its result, so the
     * ordinal check (CollectionFileNumberAllocator::assertOrdinalsHeld()) still
     * sees which row they resolved to, but callers must check this set first:
     * no part may be written for them, and they count as skipped, not failed.
     *
     * @return array<int, true>
     */
    public function getOverflowSkippedIndexes(): array
    {
        return $this->overflowSkippedIndexes;
    }

    /**
     * The subset of getOverflowSkippedIndexes() skipped by the in-batch limit.
     *
     * @return array<int, true>
     */
    public function getInBatchCappedIndexes(): array
    {
        return $this->inBatchCappedIndexes;
    }

    /** @return list<int> every binary skipped in this batch, by DB counter or in-batch limit */
    public function getOverflowedBinaryIds(): array
    {
        return array_keys($this->overflowedBinaryIds + $this->inBatchOverflowedBinaryIds);
    }

    /** @return list<int> binaries that crossed the limit inside this batch */
    public function getInBatchOverflowedBinaryIds(): array
    {
        return array_keys($this->inBatchOverflowedBinaryIds);
    }

    /** Recount ids dropped because their binary had already overflowed. */
    public function recountOverflowSkips(): int
    {
        return $this->recountOverflowSkips;
    }

    public static function isOverflowed(int $currentParts, int $totalParts): bool
    {
        return $totalParts > 0
            && $currentParts >= self::OVERFLOW_MIN_PARTS
            && $currentParts >= $totalParts * self::OVERFLOW_PART_RATIO;
    }

    /** @param list<int> $binaryIds */
    public function prelockForPartWrites(array $binaryIds): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $binaryIds = array_values(array_unique(array_map('intval', $binaryIds)));
        sort($binaryIds, SORT_NUMERIC);

        foreach (array_chunk($binaryIds, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
            $placeholders = implode(',', array_fill(0, \count($chunk), '?'));
            DB::select(
                "SELECT id FROM binaries FORCE INDEX (PRIMARY) WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE",
                $chunk,
            );
        }
    }

    /**
     * Get or create a binary for the given header.
     *
     * @param  array<string, mixed>  $header
     * @return int|null Binary ID or null on failure
     */
    public function getOrCreateBinary(
        array $header,
        int $collectionId,
        int $groupId,
        int $fileNumber
    ): ?int {
        $articleKey = $this->articleKey($collectionId, $header['matches'][1]);

        // Return cached if already processed
        if (isset($this->articles[$articleKey])) {
            $binaryId = $this->articles[$articleKey]['BinaryID'];
            $this->binariesUpdate[$binaryId]['Size'] += $header['Bytes'];
            $this->binariesUpdate[$binaryId]['Parts']++;

            return $binaryId;
        }

        $hash = self::binaryHash(
            (string) ($header['matches'][1] ?? ''),
            (string) ($header['From'] ?? ''),
            $groupId
        );
        $driver = DB::getDriverName();

        try {
            $binaryId = $this->insertOrGetBinary(
                $driver,
                $hash,
                $header,
                $collectionId,
                $fileNumber
            );

            if ($binaryId > 0) {
                $this->binariesUpdate[$binaryId] = ['Size' => 0, 'Parts' => 0];
                $this->articles[$articleKey] = [
                    'CollectionID' => $collectionId,
                    'BinaryID' => $binaryId,
                ];

                return $binaryId;
            }
        } catch (Throwable $e) {
            Log::error('Binary insert failed', [
                'driver' => DB::getDriverName(),
                'collection_id' => $collectionId,
                'group_id' => $groupId,
                'hash' => $hash,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Resolve binaries for a chunk of headers with one bulk insert and one id lookup.
     *
     * @param  array<int, array{header: array<string, mixed>, collection_id: int, file_number: int}>  $records
     * @return array<int, int> Binary ids keyed by header index
     */
    public function getOrCreateBinaries(array $records, int $groupId): array
    {
        $this->overflowSkippedIndexes = [];
        $resolved = [];
        $pending = [];
        $indexesByArticleKey = [];

        foreach ($records as $index => $record) {
            $header = $record['header'];
            $collectionId = (int) $record['collection_id'];
            $fileNumber = (int) $record['file_number'];
            $articleKey = $this->articleKey($collectionId, $header['matches'][1]);

            if (isset($this->articles[$articleKey])) {
                $binaryId = $this->articles[$articleKey]['BinaryID'];
                $this->touchedBinaryIds[$binaryId] = true;
                $resolved[$index] = $binaryId;

                continue;
            }

            $indexesByArticleKey[$articleKey][] = $index;
            if (isset($pending[$articleKey])) {
                continue;
            }

            $hash = self::binaryHash(
                (string) ($header['matches'][1] ?? ''),
                (string) ($header['From'] ?? ''),
                $groupId
            );
            $pending[$articleKey] = [
                'hash' => $hash,
                'name' => Utf8::clean($header['matches'][1]),
                'collections_id' => $collectionId,
                'totalparts' => (int) $header['matches'][3],
                'filenumber' => $fileNumber,
                'partsize' => (int) $header['Bytes'],
                'number' => (int) $header['Number'],
            ];
        }

        if ($pending === []) {
            return $resolved;
        }

        $this->sortBinaryInsertRows($pending);

        try {
            $result = $this->bulkInsertAndResolve($pending);
            $idsByKey = $result['ids'];
            foreach ($pending as $articleKey => $row) {
                $hashLookupKey = $this->binaryHashLookupKey((string) $row['hash'], (int) $row['collections_id']);
                $fileLookupKey = $this->binaryFileLookupKey((int) $row['collections_id'], (int) $row['filenumber']);
                $binaryId = $idsByKey[$hashLookupKey] ?? $idsByKey[$fileLookupKey] ?? 0;
                if ($binaryId <= 0) {
                    continue;
                }

                if (isset($this->overflowedBinaryIds[$binaryId])) {
                    foreach ($indexesByArticleKey[$articleKey] ?? [] as $index) {
                        $resolved[$index] = $binaryId;
                        $this->overflowSkippedIndexes[$index] = true;
                    }

                    continue;
                }

                // A binary inserted by this batch was not in either lookup:
                // it starts at zero parts against the header's declared count.
                $this->partBudgets[$binaryId] ??= [0, (int) $row['totalparts']];
                $this->touchedBinaryIds[$binaryId] = true;

                $this->articles[$articleKey] = [
                    'CollectionID' => (int) $row['collections_id'],
                    'BinaryID' => $binaryId,
                ];

                foreach ($indexesByArticleKey[$articleKey] ?? [] as $index) {
                    $resolved[$index] = $binaryId;
                }
            }
        } catch (Throwable $e) {
            if (TransientHeaderStorageFailure::is($e)) {
                throw $e;
            }

            Log::error('Bulk binary insert failed', [
                'driver' => DB::getDriverName(),
                'group_id' => $groupId,
                'pending' => \count($pending),
                'sample_hashes' => array_slice(array_column($pending, 'hash'), 0, 5),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        $this->capPartsWithinBatch($resolved);

        return $resolved;
    }

    /**
     * The DB guard reads currentparts, which only the post-commit recount
     * raises, and which a deferred (SKIP LOCKED) recount can leave stale for
     * minutes. Without this, one chunk could still pile any number of parts
     * onto a binary whose counter was under the limit when the chunk started.
     * Counting per binary across the batch, in header order, lets parts in up
     * to the limit and skips the rest. The part that reaches the limit is kept
     * on purpose: the recount then lifts currentparts to the limit, and from
     * the next batch on the DB guard skips the binary and the recount drops it.
     *
     * @param  array<int, int>  $resolved  binary id keyed by header index
     */
    private function capPartsWithinBatch(array $resolved): void
    {
        ksort($resolved, SORT_NUMERIC);
        foreach ($resolved as $index => $binaryId) {
            if (isset($this->overflowSkippedIndexes[$index]) || ! isset($this->partBudgets[$binaryId])) {
                continue;
            }

            [$currentParts, $totalParts] = $this->partBudgets[$binaryId];
            $taken = $this->batchPartCounts[$binaryId] ?? 0;
            if (self::isOverflowed($currentParts + $taken, $totalParts)) {
                $this->overflowSkippedIndexes[$index] = true;
                $this->inBatchCappedIndexes[$index] = true;
                $this->inBatchOverflowedBinaryIds[$binaryId] = true;

                continue;
            }

            $this->batchPartCounts[$binaryId] = $taken + 1;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $rowsByArticleKey
     * @return array{ids: array<string, int>, existing: array<string, true>}
     */
    private function bulkInsertAndResolve(array $rowsByArticleKey): array
    {
        $lookupRows = array_values($rowsByArticleKey);

        // One SELECT establishes both "did this row exist?" and "what is its
        // id?", instead of two identical SELECTs (existingBinaryKeys +
        // resolveBinaryIds) that the previous implementation issued.
        $idsByKey = $this->selectBinaryIdsByHash($lookupRows);
        $idsByFileKeyBeforeInsert = $this->selectBinaryIdsByFileNumber(
            $this->rowsNeedingFileNumberLookup($lookupRows, $idsByKey)
        );
        $existingKeys = [];
        foreach ($idsByKey as $key => $_id) {
            $existingKeys[$key] = true;
        }
        foreach ($idsByFileKeyBeforeInsert as $key => $id) {
            $idsByKey[$key] = $id;
            $existingKeys[$key] = true;
        }

        $insertRows = [];
        foreach ($lookupRows as $row) {
            $hashKey = $this->binaryHashLookupKey((string) $row['hash'], (int) $row['collections_id']);
            $fileKey = $this->binaryFileLookupKey((int) $row['collections_id'], (int) $row['filenumber']);
            if (! isset($idsByKey[$hashKey]) && ! isset($idsByKey[$fileKey])) {
                $insertRows[] = $row;
            }
        }

        $this->sortBinaryInsertRows($insertRows);
        // Existing binaries are deliberately NOT locked here. The chunk
        // transaction no longer updates them: part inserts take only the
        // shared FK lock on the parent row, which concurrent chunks of the
        // same file can hold together. The aggregate is recounted after
        // commit by syncPartCounts(). Before, every chunk X-locked the row
        // for its whole transaction, so the parallel range workers took turns
        // on any large file they shared.

        if (DB::getDriverName() === 'sqlite') {
            $this->bulkInsertBinariesSqlite($insertRows);
        } else {
            // With RETURNING, the INSERT itself reports the id of every row
            // it was given: the inserted one, or (ON DUPLICATE KEY) the row
            // already at that (collections_id, filenumber), read under its
            // lock, so also one another worker committed meanwhile. Same
            // columns and keys as the file-number SELECT below, which then
            // only runs for rows the INSERT did not report.
            foreach ($this->bulkInsertBinariesMysql($insertRows) as $row) {
                $this->noteOverflow($row);
                $idsByKey[$this->binaryFileLookupKey((int) $row->collections_id, (int) $row->filenumber)] = (int) $row->id;
            }
        }

        // Only re-query for rows we couldn't satisfy from the prefetch
        // (i.e. those that didn't exist before the bulk INSERT) or from the
        // INSERT's RETURNING rows.
        $missingRows = [];
        foreach ($insertRows as $row) {
            $hashKey = $this->binaryHashLookupKey((string) $row['hash'], (int) $row['collections_id']);
            $fileKey = $this->binaryFileLookupKey((int) $row['collections_id'], (int) $row['filenumber']);
            if (! isset($idsByKey[$hashKey]) && ! isset($idsByKey[$fileKey])) {
                $missingRows[] = $row;
            }
        }

        if ($missingRows !== []) {
            foreach ($this->selectBinaryIdsByFileNumber($missingRows) as $key => $id) {
                $idsByKey[$key] = $id;
            }
        }

        foreach ($idsByKey as $key => $id) {
            if (! isset($existingKeys[$key])) {
                $this->insertedBinaryIds[$id] = true;
            }
        }

        return ['ids' => $idsByKey, 'existing' => $existingKeys];
    }

    /**
     * Rows the pre-insert file-number lookup still has to resolve.
     *
     * A row whose hash matched resolves to that binary whatever its
     * (collections_id, filenumber) holds: getOrCreateBinaries() prefers the
     * hash key, and the row is not inserted. Looking its file number up as
     * well only produced a key nobody reads (and an overflow note for a
     * binary no header of the chunk resolves to). Most ingest chunks resolve
     * nearly every row by hash, so this drops most of the lookup's values
     * (it13: about 68 of 80 per call, 0.02 s/s of MariaDB statement time).
     * Unresolved rows -- new files, and the repost case where the poster
     * changed so only the file number matches -- are still looked up, so
     * resolution, the overflow guard and getInsertedIds() are unchanged.
     *
     * NNTMUX_BINARIES_FILENUMBER_LOOKUP_UNRESOLVED_ONLY=false restores the
     * lookup of every row.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $idsByHashKey
     * @return list<array<string, mixed>>
     */
    private function rowsNeedingFileNumberLookup(array $rows, array $idsByHashKey): array
    {
        if ($idsByHashKey === [] || ! (bool) config('nntmux.binaries_filenumber_lookup_unresolved_only', true)) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            fn (array $row): bool => ! isset($idsByHashKey[$this->binaryHashLookupKey((string) $row['hash'], (int) $row['collections_id'])])
        ));
    }

    /** @param array<int|string, array<string, mixed>> $rows */
    private function sortBinaryInsertRows(array &$rows): void
    {
        uasort($rows, static function (array $left, array $right): int {
            return ((int) $left['collections_id'] <=> (int) $right['collections_id'])
                ?: ((int) $left['filenumber'] <=> (int) $right['filenumber'])
                ?: strcmp((string) $left['hash'], (string) $right['hash']);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int> id keyed by binaryHashLookupKey(hash, collectionId)
     */
    private function selectBinaryIdsByHash(array $rows): array
    {
        $resolved = [];
        foreach ($this->selectBinaryRowsByHash($rows) as $row) {
            $this->noteOverflow($row);
            $resolved[$this->binaryHashLookupKey((string) $row->hashvalue, (int) $row->collections_id)] = (int) $row->id;
        }

        return $resolved;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int> id keyed by binaryFileLookupKey(collectionId, fileNumber)
     */
    private function selectBinaryIdsByFileNumber(array $rows): array
    {
        $resolved = [];
        foreach ($this->selectBinaryRowsByFileNumber($rows) as $row) {
            $this->noteOverflow($row);
            $resolved[$this->binaryFileLookupKey((int) $row->collections_id, (int) $row->filenumber)] = (int) $row->id;
        }

        return $resolved;
    }

    /**
     * Both lookups mark a binary overflowed. A file-number match used to be
     * exempt, so a repost flood whose articles each carry a different poster
     * (ngPost randomises From by default) never matched by hash: every article
     * folded into the first file's row through (collections_id, filenumber) and
     * the guard never fired (it8: a 250-part file reached 76,778 parts in
     * minutes). The exemption protected the ordinal collision check; that check
     * still runs, because skipped headers keep their binary id in the result
     * of getOrCreateBinaries().
     */
    private function noteOverflow(object $row): void
    {
        $id = (int) $row->id;
        $currentParts = (int) ($row->currentparts ?? 0);
        $totalParts = (int) ($row->totalparts ?? 0);
        $this->partBudgets[$id] = [$currentParts, $totalParts];

        if (self::isOverflowed($currentParts, $totalParts)) {
            $this->overflowedBinaryIds[$id] = true;
        }
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function bulkInsertBinariesSqlite(array $rows): void
    {
        foreach (array_chunk($rows, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
            $insertRows = [];
            foreach ($chunk as $row) {
                $insertRows[] = [
                    'binaryhash' => $row['hash'],
                    'name' => $row['name'],
                    'collections_id' => $row['collections_id'],
                    'totalparts' => $row['totalparts'],
                    'currentparts' => 0,
                    'filenumber' => $row['filenumber'],
                    'partsize' => 0,
                ];
            }

            DB::table('binaries')->insertOrIgnore($insertRows);
        }
    }

    /**
     * NNTMUX_BINARIES_INSERT_RETURNING=false drops the RETURNING clause:
     * nothing is returned and bulkInsertAndResolve() resolves every inserted
     * row with the post-insert file-number SELECT, as before it14. With it,
     * that SELECT (about half the file-number lookups, 0.017 s/s of MariaDB
     * statement time at v332) is skipped.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<object> id, filenumber, collections_id, currentparts, totalparts per row given
     */
    private function bulkInsertBinariesMysql(array $rows): array
    {
        $returning = (bool) config('nntmux.binaries_insert_returning', true);
        $results = [];
        foreach (array_chunk($rows, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
            $placeholders = [];
            $bindings = [];
            foreach ($chunk as $row) {
                $placeholders[] = '(UNHEX(?), ?, ?, ?, 0, ?, 0)';
                array_push(
                    $bindings,
                    $row['hash'],
                    $row['name'],
                    $row['collections_id'],
                    $row['totalparts'],
                    $row['filenumber']
                );
            }

            $sql = 'INSERT INTO binaries (binaryhash, name, collections_id, totalparts, currentparts, filenumber, partsize) VALUES '
                .implode(',', $placeholders)
                .' ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)';

            if (! $returning) {
                $this->runBinaryWriteWithRetry(fn (): bool => DB::statement($sql, $bindings));

                continue;
            }

            // Write connection: a read replica must never see this INSERT.
            $returned = $this->runBinaryWriteWithRetry(fn (): array => DB::select(
                $sql.' RETURNING id, filenumber, collections_id, currentparts, totalparts',
                $bindings,
                false
            ));
            foreach ($returned as $row) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<object>
     */
    private function selectBinaryRowsByHash(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $driver = DB::getDriverName();
        $hashExpression = $driver === 'sqlite' ? 'binaryhash' : 'LOWER(HEX(binaryhash))';

        $hashesByCollection = [];
        foreach ($rows as $row) {
            $hashesByCollection[(int) $row['collections_id']][] = (string) $row['hash'];
        }

        return $this->selectBinariesPerCollection(
            "id, {$hashExpression} AS hashvalue, collections_id, currentparts, totalparts",
            'binaryhash',
            $driver === 'sqlite' ? '?' : 'UNHEX(?)',
            $hashesByCollection
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<object>
     */
    private function selectBinaryRowsByFileNumber(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $fileNumbersByCollection = [];
        foreach ($rows as $row) {
            $fileNumbersByCollection[(int) $row['collections_id']][] = (int) $row['filenumber'];
        }

        return $this->selectBinariesPerCollection(
            'id, filenumber, collections_id, currentparts, totalparts',
            'filenumber',
            '?',
            $fileNumbersByCollection
        );
    }

    /**
     * Non-locking lookup of binaries by `{$column} IN (...) AND collections_id = ?`.
     *
     * Each collection keeps its own branch with exactly that predicate, so
     * every branch uses the same (collections_id, ...) index access as a
     * standalone per-collection query and no thousand-clause OR expression is
     * ever produced. The branches are joined with UNION ALL and packed up to
     * MAX_SQL_ROWS_PER_STATEMENT values per statement: a header chunk that
     * touches many collections with one file each used to cost one round
     * trip per collection, it now costs one per 500 values.
     *
     * Plain SELECT, no FOR UPDATE: it takes no locks, so packing the branches
     * changes neither the lock set nor the order prelockForPartWrites() locks
     * in. Results are only merged into maps keyed by collection, so row order
     * across branches is irrelevant.
     *
     * @param  array<int, list<int|string>>  $valuesByCollection
     * @return list<object>
     */
    private function selectBinariesPerCollection(
        string $columns,
        string $column,
        string $valuePlaceholder,
        array $valuesByCollection
    ): array {
        if (DB::getDriverName() !== 'sqlite' && (bool) config('nntmux.binaries_lookup_row_in', true)) {
            return $this->selectBinariesByRowIn($columns, $column, $valuePlaceholder, $valuesByCollection);
        }

        $statements = [];
        $branches = [];
        $bindings = [];
        $valueCount = 0;

        foreach ($valuesByCollection as $collectionId => $values) {
            $values = array_values(array_unique($values));
            while ($values !== []) {
                $take = array_splice($values, 0, self::MAX_SQL_ROWS_PER_STATEMENT - $valueCount);
                $placeholders = implode(',', array_fill(0, \count($take), $valuePlaceholder));
                $branches[] = "SELECT {$columns} FROM binaries WHERE {$column} IN ({$placeholders}) AND collections_id = ?";
                array_push($bindings, ...$take);
                $bindings[] = $collectionId;
                $valueCount += \count($take);

                if ($valueCount >= self::MAX_SQL_ROWS_PER_STATEMENT) {
                    $statements[] = [$branches, $bindings];
                    $branches = [];
                    $bindings = [];
                    $valueCount = 0;
                }
            }
        }

        if ($branches !== []) {
            $statements[] = [$branches, $bindings];
        }

        $results = [];
        foreach ($statements as [$statementBranches, $statementBindings]) {
            foreach (DB::select(implode(' UNION ALL ', $statementBranches), $statementBindings) as $row) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /**
     * The same lookup as one `(collections_id, {$column}) IN ((?, ?), ...)`
     * predicate per MAX_SQL_ROWS_PER_STATEMENT pairs, on the
     * (collections_id, {$column}) index named below.
     *
     * A UNION ALL statement is planned branch by branch, and a header chunk
     * touches about one collection per value: at 500 values that is ~500
     * SELECTs to parse and optimise. Measured on production MariaDB
     * (free_run it8, 2026-12-16): 113-145 ms per 500-value hash lookup as
     * UNION ALL, 13-16 ms as a row IN; 78-84 ms vs 8-9 ms by file number.
     * Same rows, same plain non-locking read. The index is forced because
     * without the hint the optimiser picked ux_collection_id_filenumber for
     * the hash lookup, a range on collections_id alone that reads every
     * binary of each collection.
     *
     * NNTMUX_BINARIES_LOOKUP_ROW_IN=false restores the UNION ALL statement.
     *
     * @param  array<int, list<int|string>>  $valuesByCollection
     * @return list<object>
     */
    private function selectBinariesByRowIn(
        string $columns,
        string $column,
        string $valuePlaceholder,
        array $valuesByCollection
    ): array {
        $index = match ($column) {
            'binaryhash' => 'ix_binaries_collection_hash',
            'filenumber' => 'ux_collection_id_filenumber',
            default => throw new \InvalidArgumentException("No (collections_id, {$column}) index"),
        };

        $pairs = [];
        foreach ($valuesByCollection as $collectionId => $values) {
            foreach (array_values(array_unique($values)) as $value) {
                $pairs[] = [$collectionId, $value];
            }
        }

        $results = [];
        foreach (array_chunk($pairs, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
            $bindings = [];
            foreach ($chunk as [$collectionId, $value]) {
                array_push($bindings, $collectionId, $value);
            }
            $tuples = implode(',', array_fill(0, \count($chunk), "(?, {$valuePlaceholder})"));
            foreach (DB::select(
                "SELECT {$columns} FROM binaries FORCE INDEX ({$index}) WHERE (collections_id, {$column}) IN ({$tuples})",
                $bindings,
            ) as $row) {
                $results[] = $row;
            }
        }

        return $results;
    }

    private function binaryHashLookupKey(string $hash, int $collectionId): string
    {
        return strtolower($hash).':hash:'.$collectionId;
    }

    private function binaryFileLookupKey(int $collectionId, int $fileNumber): string
    {
        return $collectionId.':file:'.$fileNumber;
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function insertOrGetBinary(
        string $driver,
        string $hash,
        array $header,
        int $collectionId,
        int $fileNumber
    ): int {
        $name = Utf8::clean($header['matches'][1]);
        $totalParts = (int) $header['matches'][3];
        $partSize = (int) $header['Bytes'];

        if ($driver === 'sqlite') {
            return $this->insertBinarySqlite($hash, $name, $collectionId, $totalParts, $fileNumber, $partSize);
        }

        return $this->insertBinaryMysql($hash, $name, $collectionId, $totalParts, $fileNumber, $partSize);
    }

    private function insertBinarySqlite(
        string $hash,
        string $name,
        int $collectionId,
        int $totalParts,
        int $fileNumber,
        int $partSize
    ): int {
        $affected = DB::table('binaries')->insertOrIgnore([
            'binaryhash' => $hash,
            'name' => $name,
            'collections_id' => $collectionId,
            'totalparts' => $totalParts,
            'currentparts' => 1,
            'filenumber' => $fileNumber,
            'partsize' => $partSize,
        ]);

        if ($affected > 0 && ($lastId = (int) DB::connection()->getPdo()->lastInsertId()) > 0) {
            $this->insertedBinaryIds[$lastId] = true;

            return $lastId;
        }

        $bin = DB::selectOne(
            'SELECT id FROM binaries WHERE collections_id = ? AND filenumber = ? LIMIT 1',
            [$collectionId, $fileNumber]
        );

        return (int) ($bin->id ?? 0);
    }

    private function insertBinaryMysql(
        string $hash,
        string $name,
        int $collectionId,
        int $totalParts,
        int $fileNumber,
        int $partSize
    ): int {

        $sql = 'INSERT INTO binaries '
            .'(binaryhash, name, collections_id, totalparts, currentparts, filenumber, partsize) '
            .'VALUES (UNHEX(?), ?, ?, ?, 1, ?, ?) '
            .'ON DUPLICATE KEY UPDATE currentparts = currentparts + 1, partsize = partsize + VALUES(partsize)';

        $this->runBinaryWriteWithRetry(
            fn (): bool => DB::statement($sql, [$hash, $name, $collectionId, $totalParts, $fileNumber, $partSize])
        );

        $lastId = (int) DB::connection()->getPdo()->lastInsertId();
        if ($lastId > 0) {
            $this->insertedBinaryIds[$lastId] = true;

            return $lastId;
        }

        $bin = DB::selectOne(
            'SELECT id FROM binaries WHERE collections_id = ? AND filenumber = ? LIMIT 1',
            [$collectionId, $fileNumber]
        );

        return (int) ($bin->id ?? 0);
    }

    /**
     * Set currentparts/partsize of every binary that received parts in this
     * batch from the parts rows that actually exist. Call it AFTER the chunk
     * transaction commits, so the X lock it needs on each binary row is held
     * for one short statement instead of the whole chunk transaction.
     *
     * Absolute, not incremental: the count no longer depends on a pre-insert
     * "does this part exist" read, which concurrent chunks of the same file
     * would race once they stop serialising on the parent row. GREATEST()
     * keeps the counter monotonic as before (purges that drop parts never
     * lowered it), and stops a recount whose snapshot predates another
     * chunk's commit from undoing that chunk's own, later recount.
     *
     * It never waits on a row lock (v318 did, ~356 waits/min): rows another
     * transaction holds are skipped (SKIP LOCKED) and DEFERRED, not updated
     * with a blocking statement. Why deferring loses nothing:
     *  - The holder is almost always a chunk transaction writing parts of
     *    the same file (prelockForPartWrites() X-locks the binary for the
     *    whole chunk). That chunk recounts the binary after ITS commit,
     *    with a fresh snapshot that already contains our committed parts.
     *  - Any other holder (another worker's recount whose snapshot may
     *    predate our commit, a purge, ...) is covered by the retry: deferred
     *    ids sit in DeferredPartRecounts (process-local + shared Redis set),
     *    and every later call, in any worker, recounts them from parts and
     *    applies them wait-free again.
     *  - An id still deferred after ingest_recount_defer_max_seconds gets one
     *    blocking autocommit UPDATE under a short innodb_lock_wait_timeout;
     *    on timeout it stays deferred. That statement holds no other lock,
     *    so it cannot close a cycle.
     * A recount missed because the process died between commit and this call
     * (or Redis was down and the process exited) is repaired by the next
     * chunk that touches the same binary, as before.
     *
     * Failure here never rolls anything back -- the parts are committed --
     * so it is retried, then logged.
     */
    public function syncPartCounts(int $chunkSize = self::MAX_SQL_ROWS_PER_STATEMENT): bool
    {
        $ids = array_keys(array_diff_key($this->touchedBinaryIds, $this->overflowedBinaryIds));
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return $ids === [] || $this->syncPartCountsSqlite($ids);
        }

        $deferred = $this->deferredRecounts();
        $retryIds = $deferred->retryCandidates((int) config('nntmux.ingest_recount_retry_limit', 500));
        $all = array_values(array_unique(array_merge($ids, $retryIds)));
        $stats = ['binaries' => \count($ids), 'retried' => \count($retryIds), 'resolved' => 0, 'deferred' => 0, 'forced' => 0, 'force_timeouts' => 0];

        sort($all, SORT_NUMERIC);
        $batch = max(1, min($chunkSize, (int) config('nntmux.ingest_recount_batch_size', 200), self::MAX_SQL_ROWS_PER_STATEMENT));
        $retrySet = array_fill_keys($retryIds, true);

        try {
            foreach (array_chunk($all, $batch) as $chunk) {
                [$done, $skipped] = $this->runBinaryWriteWithRetry(fn (): array => $this->syncPartCountChunk($chunk, $retrySet));
                $resolved = array_values(array_filter($done, static fn (int $id): bool => isset($retrySet[$id])));
                $deferred->resolve($resolved);
                $deferred->defer($skipped);
                $stats['resolved'] += \count($resolved);
                $stats['deferred'] += \count($skipped);
            }

            $this->forceOverdueRecounts($deferred, $stats);
        } catch (Throwable $e) {
            // Keep this batch's binaries for a later retry instead of
            // waiting for the next chunk that happens to touch them.
            $deferred->defer($ids);
            Log::warning('Binary part-count recount failed after commit', [
                'driver' => $driver,
                'binaries' => \count($all),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        } finally {
            if ($stats['retried'] + $stats['deferred'] + $stats['forced'] + $stats['force_timeouts'] > 0) {
                Log::info('Binary part-count recount deferrals', $stats + ['pending_local' => $deferred->localCount()]);
            }
        }

        return true;
    }

    /** The queue state is process-wide; the instance only carries the Redis seam. */
    private function deferredRecounts(): DeferredPartRecounts
    {
        return $this->deferredRecounts ??= new DeferredPartRecounts;
    }

    private function incrementalRecounts(): IncrementalPartRecounts
    {
        return $this->incrementalRecounts ??= new IncrementalPartRecounts;
    }

    /** @param  list<int>  $ids */
    private function syncPartCountsSqlite(array $ids): bool
    {
        sort($ids, SORT_NUMERIC);
        try {
            foreach (array_chunk($ids, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
                $live = array_keys($this->recountableCounters($chunk));
                if ($live === []) {
                    continue;
                }
                foreach ($this->countParts($live) as $id => [$parts, $bytes]) {
                    DB::statement(
                        'UPDATE binaries SET currentparts = MAX(currentparts, ?), partsize = MAX(partsize, ?) WHERE id = ?',
                        [$parts, $bytes, $id],
                    );
                }
            }
        } catch (Throwable $e) {
            Log::warning('Binary part-count recount failed after commit', [
                'driver' => 'sqlite',
                'binaries' => \count($ids),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * A plain SELECT: a consistent, non-locking read under any isolation
     * level. Folding it into UPDATE ... JOIN parts would, at the session's
     * default REPEATABLE READ, take shared next-key locks across each
     * binary's part range and block the inserts of every other chunk.
     *
     * @param  list<int>  $ids
     * @return array<int, array{0:int,1:int}> binaries id => [parts, bytes], ascending
     */
    private function countParts(array $ids): array
    {
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $byId = [];
        foreach (DB::select(
            "SELECT binaries_id, COUNT(*) AS parts, COALESCE(SUM(size), 0) AS bytes FROM parts WHERE binaries_id IN ({$placeholders}) GROUP BY binaries_id ORDER BY binaries_id",
            $ids,
        ) as $row) {
            $byId[(int) $row->binaries_id] = [(int) $row->parts, (int) $row->bytes];
        }

        return $byId;
    }

    /**
     * Current counters of the ids still worth recounting, by a plain
     * (non-locking) read. Ids without a binaries row (purged) and binaries
     * already past the overflow limit are left out: ingest skips every further
     * part of an overflowed binary, so its counter has nothing left to catch
     * up on, and it is junk that can never become a release either way.
     *
     * @param  list<int>  $ids
     * @return array<int, array{0:int,1:int}> binaries id => [currentparts, partsize], ascending
     */
    private function recountableCounters(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $counters = [];
        foreach (DB::select(
            "SELECT id, currentparts, partsize, totalparts FROM binaries WHERE id IN ({$placeholders})",
            $ids,
        ) as $row) {
            if (self::isOverflowed((int) $row->currentparts, (int) ($row->totalparts ?? 0))) {
                $this->recountOverflowSkips++;

                continue;
            }
            $counters[(int) $row->id] = [(int) $row->currentparts, (int) $row->partsize];
        }
        ksort($counters, SORT_NUMERIC);

        return $counters;
    }

    /**
     * @param  list<int>  $ids  ascending
     * @param  array<int, true>  $retrySet  deferred ids being retried: their counter may be stale
     * @return array{0: list<int>, 1: list<int>} [ids that need nothing more, ids skipped because locked]
     */
    private function syncPartCountChunk(array $ids, array $retrySet = []): array
    {
        // Non-locking read of the current counters FIRST, so an overflowed
        // binary is dropped before countParts() reads its (tens of thousands
        // of) part rows: it8 saw one such binary in every recount batch, 61-65%
        // of the rows each recount read. Rows already at (or past) the fresh
        // count then need no X lock at all -- most retried ids, since the
        // chunk that held them has recounted since -- which keeps the
        // wait-free transaction, that parts inserts can wait on, minimal.
        // The counters only grow, and the read precedes the count, so a stale
        // value can only cause a redundant (GREATEST) update, never skip a
        // needed one.
        $counters = $this->recountableCounters($ids);
        $large = $this->largeBinaryCounters($counters);
        $counters = array_diff_key($counters, $large);
        $counts = $counters === [] ? [] : $this->countParts(array_keys($counters));

        $need = [];
        foreach ($counts as $id => [$parts, $bytes]) {
            if ($parts > $counters[$id][0] || $bytes > $counters[$id][1]) {
                $need[$id] = [$parts, $bytes];
            }
        }
        ksort($need, SORT_NUMERIC);

        // Ids without parts or without a binaries row (purged) need nothing.
        $skipped = $need === [] ? [] : $this->syncPartCountsWithoutWaiting($need);
        if ($large !== []) {
            $skipped = array_merge($skipped, $this->syncLargePartCounts(array_keys($large), $retrySet));
        }

        return [array_values(array_diff($ids, $skipped)), $skipped];
    }

    /**
     * Counters of the binaries the incremental recount owns: stored
     * currentparts at or above NNTMUX_RECOUNT_INCREMENTAL_MIN_PARTS. Empty
     * when NNTMUX_RECOUNT_INCREMENTAL is off, which leaves every id on the
     * exact path above, as before.
     *
     * @param  array<int, array{0:int,1:int}>  $counters
     * @return array<int, array{0:int,1:int}>
     */
    private function largeBinaryCounters(array $counters): array
    {
        $incremental = $this->incrementalRecounts();
        if ($counters === [] || ! $incremental->enabled()) {
            return [];
        }

        $minParts = $incremental->minParts();

        return array_filter($counters, static fn (array $counter): bool => $counter[0] >= $minParts);
    }

    /**
     * Recount of large binaries, in one wait-free transaction:
     *  1. lock the rows nobody else holds (SKIP LOCKED; held rows are
     *     deferred, and a deferred id is always counted exactly on retry), and
     *     read their LATEST counters through that locking read;
     *  2. a binary whose inserted count this batch is exactly known, whose
     *     last exact count is younger than exact_seconds, and whose counter
     *     plus that count stays at or below cap() gets the count ADDED;
     *  3. every other one is COUNTed now, under the row lock, and its
     *     counter SET to the count (not GREATEST).
     *
     * Why the count runs under the lock: a part another chunk commits after
     * the count is then always added later by that chunk's own recount,
     * which needs this row lock and so runs after this commit (or is
     * deferred and counted exactly). The SET therefore never drops a
     * committed part. It can lower the counter, which is the point: a part
     * counted both by an exact count and, an instant later, by its own
     * chunk's increment (the chunk committed between the two) is an
     * over-count, and the next exact count removes it. Increments never take
     * the counter past cap(), and a counter above cap() only ever comes from
     * an exact count, so an over-count can never make a binary look complete.
     *
     * Wait-free: the locking read skips held rows, the parts count is a
     * consistent (non-locking) read, and the UPDATEs touch only rows this
     * transaction already holds. So it can never be part of a lock cycle.
     *
     * @param  list<int>  $ids  ascending
     * @param  array<int, true>  $retrySet
     * @return list<int> ids skipped because another transaction held them (or deleted meanwhile)
     */
    private function syncLargePartCounts(array $ids, array $retrySet): array
    {
        $incremental = $this->incrementalRecounts();
        $candidates = array_values(array_filter(
            $ids,
            fn (int $id): bool => isset($this->insertedPartTally[$id]) && ! isset($retrySet[$id]),
        ));
        $fresh = $incremental->freshExact($candidates);
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $add = [];
        $set = [];
        $exactReasons = [];
        $counted = [];

        DB::beginTransaction();
        try {
            $locked = [];
            foreach (DB::select(
                "SELECT id, currentparts, partsize, totalparts FROM binaries WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE SKIP LOCKED",
                $ids,
            ) as $row) {
                $locked[(int) $row->id] = [(int) $row->currentparts, (int) $row->partsize, (int) ($row->totalparts ?? 0)];
            }

            $exact = [];
            foreach ($locked as $id => [$currentParts, , $totalParts]) {
                if (self::isOverflowed($currentParts, $totalParts)) {
                    $this->recountOverflowSkips++;

                    continue;
                }

                $reason = match (true) {
                    isset($retrySet[$id]) => 'retry',
                    ! isset($this->insertedPartTally[$id]) => 'unknown',
                    ! isset($fresh[$id]) => 'ttl',
                    $currentParts + $this->insertedPartTally[$id][0] > $incremental->cap($totalParts) => 'cap',
                    default => null,
                };
                if ($reason === null) {
                    if ($this->insertedPartTally[$id][0] > 0 || $this->insertedPartTally[$id][1] > 0) {
                        $add[$id] = $this->insertedPartTally[$id];
                    }
                    $incremental->record('incremental');

                    continue;
                }

                $exact[] = $id;
                $exactReasons[$reason] = ($exactReasons[$reason] ?? 0) + 1;
            }

            // Ids without parts rows keep their counter, as on the exact path.
            foreach ($exact === [] ? [] : $this->countParts($exact) as $id => [$parts, $bytes]) {
                $counted[] = $id;
                if ($parts !== $locked[$id][0] || $bytes !== $locked[$id][1]) {
                    $set[$id] = [$parts, $bytes];
                }
            }
            $counted = array_values(array_unique(array_merge($counted, $exact)));

            $this->applyLargeCounterWrites($add, 'b.currentparts = b.currentparts + u.parts, b.partsize = b.partsize + u.bytes');
            $this->applyLargeCounterWrites($set, 'b.currentparts = u.parts, b.partsize = u.bytes');

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        foreach ($exactReasons as $reason => $count) {
            $incremental->record('exact_'.$reason, $count);
        }
        $incremental->markExact($counted);

        return array_values(array_diff($ids, array_keys($locked)));
    }

    /** @param  array<int, array{0:int,1:int}>  $byId  binaries id => [parts, bytes] */
    private function applyLargeCounterWrites(array $byId, string $assignments): void
    {
        if ($byId === []) {
            return;
        }

        ksort($byId, SORT_NUMERIC);
        $selects = [];
        $bindings = [];
        foreach ($byId as $id => [$parts, $bytes]) {
            $selects[] = 'SELECT ? AS id, ? AS parts, ? AS bytes';
            array_push($bindings, $id, $parts, $bytes);
        }

        DB::statement(
            'UPDATE binaries b INNER JOIN ('.implode(' UNION ALL ', $selects).') u ON u.id = b.id SET '.$assignments,
            $bindings,
        );
    }

    /**
     * Update every row nobody else holds, in one short transaction that never
     * waits. The v308 multi-row UPDATE took its row locks one by one; while
     * it waited on a binary that a chunk transaction had just written, it
     * held the rows it had already updated, and that chunk's INSERT IGNORE
     * INTO parts then waited on one of them for the parts FK S lock -- a
     * cross-table cycle (~1.1 deadlocks/min on prod) that id sorting cannot
     * break. SKIP LOCKED makes this side wait-free, so the cycle cannot form.
     *
     * @param  array<int, array{0:int,1:int}>  $byId  binaries id => [parts, bytes], ascending ids
     * @return list<int> ids that were locked by another transaction (or deleted meanwhile)
     */
    private function syncPartCountsWithoutWaiting(array $byId): array
    {
        $ids = array_keys($byId);
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));

        DB::beginTransaction();
        try {
            $locked = array_map(
                static fn (object $row): int => (int) $row->id,
                DB::select(
                    "SELECT id FROM binaries WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE SKIP LOCKED",
                    $ids,
                ),
            );

            if ($locked !== []) {
                $selects = [];
                $bindings = [];
                foreach ($locked as $id) {
                    $selects[] = 'SELECT ? AS id, ? AS parts, ? AS bytes';
                    array_push($bindings, $id, $byId[$id][0], $byId[$id][1]);
                }

                DB::statement(
                    'UPDATE binaries b INNER JOIN ('.implode(' UNION ALL ', $selects).') u ON u.id = b.id '
                    .'SET b.currentparts = GREATEST(b.currentparts, u.parts), b.partsize = GREATEST(b.partsize, u.bytes)',
                    $bindings,
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        // A row deleted since the read is deferred too; its retry finds no
        // parts (or no row) and resolves it.
        return array_values(array_diff($ids, $locked));
    }

    /**
     * Deferred too long: one blocking autocommit UPDATE per id, each allowed
     * to wait only ingest_recount_force_lock_wait_seconds. Stops at the first
     * timeout (the id stays deferred) so waits cannot stack up in one call.
     *
     * @param  array<string, int>  $stats
     */
    private function forceOverdueRecounts(DeferredPartRecounts $deferred, array &$stats): void
    {
        $ids = $deferred->overdue(
            (int) config('nntmux.ingest_recount_defer_max_seconds', 300),
            (int) config('nntmux.ingest_recount_force_limit', 20),
        );
        // Never inside a caller's transaction: its locks would be held
        // across the wait.
        if ($ids === [] || DB::transactionLevel() > 0) {
            return;
        }

        sort($ids, SORT_NUMERIC);
        $counters = $this->recountableCounters($ids);
        $counts = $counters === [] ? [] : $this->countParts(array_keys($counters));
        $deferred->resolve(array_values(array_diff($ids, array_keys($counts))));

        $previous = DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS t');
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.max(1, (int) config('nntmux.ingest_recount_force_lock_wait_seconds', 3)));
        try {
            foreach ($counts as $id => [$parts, $bytes]) {
                try {
                    DB::update(
                        'UPDATE binaries SET currentparts = GREATEST(currentparts, ?), partsize = GREATEST(partsize, ?) WHERE id = ?',
                        [$parts, $bytes, $id],
                    );
                } catch (Throwable $e) {
                    if (! TransientHeaderStorageFailure::is($e)) {
                        throw $e;
                    }
                    $stats['force_timeouts']++;
                    break;
                }
                $deferred->resolve([$id]);
                $stats['forced']++;
            }
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.max(1, (int) ($previous->t ?? 50)));
        }
    }

    /**
     * Flush accumulated size/parts updates to the database.
     */
    public function flushUpdates(int $chunkSize = 1000): bool
    {
        $updates = $this->getPendingUpdates();
        if (empty($updates)) {
            return true;
        }

        $driver = DB::getDriverName();

        try {
            if ($driver === 'sqlite') {
                return $this->flushUpdatesSqlite($updates); // @phpstan-ignore argument.type
            }

            return $this->flushUpdatesMysql($updates, $chunkSize); // @phpstan-ignore argument.type
        } catch (Throwable $e) {
            if (TransientHeaderStorageFailure::is($e)) {
                throw $e;
            }

            Log::error('Binaries aggregate update failed', [
                'driver' => $driver,
                'updates' => \count($updates),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function flushUpdatesSqlite(array $updates): bool
    {
        foreach ($updates as $row) {
            DB::statement(
                'UPDATE binaries SET partsize = partsize + ?, currentparts = currentparts + ? WHERE id = ?',
                [$row['partsize'], $row['currentparts'], $row['id']]
            );
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function flushUpdatesMysql(array $updates, int $chunkSize): bool
    {
        // Clamp the caller-provided chunk size to our hard upper bound so an
        // unusually large config value cannot produce a 100 KB+ UNION ALL
        // query that exhausts memory on either side of the connection.
        $chunkSize = max(1, min($chunkSize, self::MAX_SQL_ROWS_PER_STATEMENT));

        foreach (array_chunk($updates, $chunkSize) as $chunk) {
            $selects = [];
            $bindings = [];

            foreach ($chunk as $row) {
                $selects[] = 'SELECT ? AS id, ? AS partsize, ? AS currentparts';
                $bindings[] = $row['id'];
                $bindings[] = $row['partsize'];
                $bindings[] = $row['currentparts'];
            }

            $sql = 'UPDATE binaries b INNER JOIN ('
                .implode(' UNION ALL ', $selects)
                .') u ON u.id = b.id '
                .'SET b.partsize = b.partsize + u.partsize, '
                .'b.currentparts = b.currentparts + u.currentparts';

            $this->runBinaryWriteWithRetry(fn (): bool => DB::statement($sql, $bindings));
        }

        return true;
    }

    private function runBinaryWriteWithRetry(callable $write): mixed
    {
        $attempts = 0;

        while (true) {
            try {
                return $write();
            } catch (Throwable $e) {
                $attempts++;
                if ($attempts >= 3 || ! TransientHeaderStorageFailure::canRetryStatement($e)) {
                    throw $e;
                }

                usleep(25_000 * $attempts);
            }
        }
    }

    /**
     * Check if article is already processed.
     */
    public function hasArticle(string $articleKey): bool
    {
        return isset($this->articles[$articleKey]);
    }

    private function articleKey(int $collectionId, string $name): string
    {
        return $collectionId.':'.$name;
    }

    /**
     * Get IDs created in this batch.
     *
     * @return list<int>
     */
    public function getInsertedIds(): array
    {
        return array_keys($this->insertedBinaryIds);
    }

    /**
     * Get pending binary updates that haven't been flushed.
     *
     * @return list<array<string, int>>
     */
    private function getPendingUpdates(): array
    {
        $rows = [];
        foreach ($this->binariesUpdate as $binaryId => $binary) {
            if (($binary['Size'] ?? 0) > 0 || ($binary['Parts'] ?? 0) > 0) {
                $rows[] = [
                    'id' => $binaryId,
                    'partsize' => $binary['Size'],
                    'currentparts' => $binary['Parts'],
                ];
            }
        }

        return $rows;
    }
}
