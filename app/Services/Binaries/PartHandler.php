<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles part record creation during header storage.
 */
final class PartHandler
{
    /**
     * Hard upper bound on rows packed into a single SQL statement
     * (multi-row INSERT, OR-clause SELECT). The public chunkSize controls
     * when we flush; this constant guarantees the actual SQL we emit is
     * never large enough to blow up PHP/MySQL memory.
     */
    private const MAX_SQL_ROWS_PER_STATEMENT = 100;

    /** @var array<string, mixed> Pending parts to insert */
    private array $parts = [];

    /** @var array<string, mixed> Part numbers successfully inserted */
    private array $insertedPartNumbers = [];

    /** @var array<string, array{binaries_id:int,number:int}> */
    private array $insertedParts = [];

    /** @var array<string, mixed> Part numbers that failed to insert */
    private array $failedPartNumbers = [];

    /** @var array<int, array{0:int,1:int}> binaries id => [rows inserted, bytes inserted], exact */
    private array $insertedTally = [];

    /** @var array<int, true> binaries in a statement whose INSERT IGNORE dropped some rows */
    private array $ambiguousTally = [];

    private int $chunkSize;

    /** @phpstan-ignore property.onlyWritten */
    private bool $addToPartRepair;

    private bool $trackInsertedParts = false;

    public function __construct(int $chunkSize = 5000, bool $addToPartRepair = true)
    {
        $this->chunkSize = max(100, $chunkSize);
        $this->addToPartRepair = $addToPartRepair;
    }

    /**
     * Reset state for a new batch.
     */
    public function reset(): void
    {
        $this->parts = [];
        $this->insertedPartNumbers = [];
        $this->insertedParts = [];
        $this->failedPartNumbers = [];
        $this->insertedTally = [];
        $this->ambiguousTally = [];
    }

    /**
     * Set whether to add failed parts to repair queue.
     */
    public function setAddToPartRepair(bool $value): void
    {
        $this->addToPartRepair = $value;
    }

    public function setTrackInsertedParts(bool $value): void
    {
        $this->trackInsertedParts = $value;
    }

    /**
     * Add a part to the pending insert queue.
     *
     * @param  array<string, mixed>  $header
     * @return bool True if chunk was flushed successfully (or not needed), false on flush failure
     */
    public function addPart(int $binaryId, array $header): bool
    {
        $key = $this->partKey($binaryId, (int) $header['Number']);
        if (isset($this->parts[$key])) {
            return true;
        }

        $this->parts[$key] = [
            'binaries_id' => $binaryId,
            'number' => $header['Number'],
            'messageid' => $header['Message-ID'],
            'partnumber' => $header['matches'][2],
            'size' => $header['Bytes'],
        ];

        // Auto-flush when chunk size reached
        if (\count($this->parts) >= $this->chunkSize) {
            return $this->flush();
        }

        return true;
    }

    /**
     * Flush pending parts to database.
     */
    public function flush(): bool
    {
        if (empty($this->parts)) {
            return true;
        }

        $insertedCount = $this->insertChunk($this->parts);

        if ($insertedCount === null) {
            foreach ($this->parts as $part) {
                $this->failedPartNumbers[] = $part['number'];
            }

            $this->parts = [];

            return false;
        }

        if ($insertedCount === \count($this->parts)) {
            foreach ($this->parts as $part) {
                $this->insertedPartNumbers[] = $part['number'];
            }

            $this->parts = [];

            return true;
        }

        $existingKeys = $this->existingPartKeys($this->parts);
        foreach ($this->parts as $part) {
            $key = $this->partKey((int) $part['binaries_id'], (int) $part['number']);
            if (! isset($existingKeys[$key])) {
                $this->failedPartNumbers[] = $part['number'];
            }
        }

        $failedCount = \count($this->failedPartNumbers);
        if ($failedCount > 0) {
            Log::warning('Parts insert partially failed', [
                'driver' => DB::getDriverName(),
                'attempted' => \count($this->parts),
                'inserted' => $insertedCount,
                'failed' => $failedCount,
                'failed_numbers' => array_slice(array_values($this->failedPartNumbers), 0, 10),
            ]);
        }

        $this->parts = [];

        return empty($this->failedPartNumbers);
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function insertChunk(array $parts): ?int
    {
        $driver = DB::getDriverName();
        $totalInserted = 0;

        // `parts` is clustered by PRIMARY KEY (binaries_id, number). Concurrent
        // header transactions must visit that key space in the same order or
        // their multi-row inserts can deadlock on the same leaf-page supremum.
        $parts = array_values($parts);
        usort($parts, static function (array $left, array $right): int {
            $binaryOrder = (int) $left['binaries_id'] <=> (int) $right['binaries_id'];

            return $binaryOrder !== 0
                ? $binaryOrder
                : (int) $left['number'] <=> (int) $right['number'];
        });

        try {
            foreach (array_chunk($parts, self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
                $preexisting = $this->trackInsertedParts ? $this->existingPartKeys($chunk) : [];
                $placeholders = [];
                $bindings = [];

                foreach ($chunk as $row) {
                    $placeholders[] = '(?,?,?,?,?)';
                    $bindings[] = $row['binaries_id'];
                    $bindings[] = $row['number'];
                    $bindings[] = $row['messageid'];
                    $bindings[] = $row['partnumber'];
                    $bindings[] = $row['size'];
                }

                $sql = $driver === 'sqlite'
                    ? 'INSERT OR IGNORE INTO parts (binaries_id, number, messageid, partnumber, size) VALUES '.implode(',', $placeholders)
                    : 'INSERT IGNORE INTO parts (binaries_id, number, messageid, partnumber, size) VALUES '.implode(',', $placeholders);

                $inserted = (int) DB::affectingStatement($sql, $bindings);
                $totalInserted += $inserted;
                $this->tallyInserted($chunk, $inserted);
                if ($this->trackInsertedParts && $inserted > 0) {
                    $candidates = [];
                    foreach ($chunk as $row) {
                        $key = $this->partKey((int) $row['binaries_id'], (int) $row['number']);
                        if (! isset($preexisting[$key])) {
                            $candidates[$key] = [
                                'binaries_id' => (int) $row['binaries_id'],
                                'number' => (int) $row['number'],
                            ];
                        }
                    }
                    if (count($candidates) !== $inserted) {
                        throw new \RuntimeException('Current-forward inserted-part lineage became ambiguous.');
                    }
                    $this->insertedParts += $candidates;
                }
            }

            return $totalInserted;
        } catch (\Throwable $e) {
            if (TransientHeaderStorageFailure::is($e)) {
                throw $e;
            }

            Log::error('Parts chunk insert failed', [
                'driver' => $driver,
                'attempted' => \count($parts),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return array<string, true>
     */
    private function existingPartKeys(array $parts): array
    {
        if (empty($parts)) {
            return [];
        }

        // Deduplicate (binaries_id, number) pairs so we don't bind the same
        // tuple twice when a chunk contains repeats.
        $uniquePairs = [];
        foreach ($parts as $part) {
            $bid = (int) $part['binaries_id'];
            $num = (int) $part['number'];
            $uniquePairs[$bid.':'.$num] = [$bid, $num];
        }

        $keys = [];
        // Single tuple-IN per sub-chunk: (binaries_id, number) IN ((?,?),...).
        // Both MySQL and SQLite (3.15+) support this row-constructor form,
        // which lets one SELECT replace the previous "one SELECT per binary".
        foreach (array_chunk(array_values($uniquePairs), self::MAX_SQL_ROWS_PER_STATEMENT) as $chunk) {
            $tuples = implode(',', array_fill(0, \count($chunk), '(?,?)'));
            $bindings = [];
            foreach ($chunk as [$bid, $num]) {
                $bindings[] = $bid;
                $bindings[] = $num;
            }

            $rows = DB::select(
                "SELECT binaries_id, number FROM parts WHERE (binaries_id, number) IN ({$tuples})",
                $bindings
            );

            foreach ($rows as $row) {
                $keys[$this->partKey((int) $row->binaries_id, (int) $row->number)] = true;
            }
        }

        return $keys;
    }

    /**
     * Per-binary rows this statement inserted, for the incremental recount.
     * The affected-row count is per statement: when it equals the rows sent
     * (or is 0), every row's fate is known; otherwise the dropped duplicates
     * cannot be placed, and every binary of the statement is marked
     * ambiguous so it gets an exact count.
     *
     * @param  list<array<string, mixed>>  $chunk
     */
    private function tallyInserted(array $chunk, int $inserted): void
    {
        $known = $inserted === \count($chunk) || $inserted === 0;
        foreach ($chunk as $row) {
            $binaryId = (int) $row['binaries_id'];
            if (! $known) {
                $this->ambiguousTally[$binaryId] = true;

                continue;
            }
            $this->insertedTally[$binaryId] ??= [0, 0];
            if ($inserted > 0) {
                $this->insertedTally[$binaryId][0]++;
                $this->insertedTally[$binaryId][1] += (int) $row['size'];
            }
        }
    }

    /**
     * Rows inserted per binary since reset(), for binaries whose every
     * statement had a known outcome. Ambiguous binaries are left out.
     *
     * @return array<int, array{0:int,1:int}> binaries id => [parts, bytes]
     */
    public function insertedPartTally(): array
    {
        return array_diff_key($this->insertedTally, $this->ambiguousTally);
    }

    private function partKey(int $binaryId, int $number): string
    {
        return $binaryId.':'.$number;
    }

    /**
     * Get numbers of successfully inserted parts.
     *
     * @return array<string, mixed>
     */
    public function getInsertedNumbers(): array
    {
        return $this->insertedPartNumbers;
    }

    /** @return list<array{binaries_id:int,number:int}> */
    public function getInsertedParts(): array
    {
        return array_values($this->insertedParts);
    }

    /**
     * Get numbers of failed part inserts.
     *
     * @return array<string, mixed>
     */
    public function getFailedNumbers(): array
    {
        return $this->failedPartNumbers;
    }

    /**
     * Check if there are pending parts waiting to be flushed.
     */
    public function hasPending(): bool
    {
        return ! empty($this->parts);
    }
}
