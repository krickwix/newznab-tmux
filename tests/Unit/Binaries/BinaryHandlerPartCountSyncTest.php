<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinaryHandler;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * The post-commit part recount must never wait while it holds a binaries row
 * lock: rows another transaction holds are skipped by the batched update
 * and then updated one autocommit statement at a time.
 */
class BinaryHandlerPartCountSyncTest extends TestCase
{
    public function test_contended_rows_are_skipped_in_the_batch_and_updated_one_per_statement(): void
    {
        $handler = new BinaryHandler;
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, [12 => true, 5 => true, 8 => true]);

        DB::shouldReceive('getDriverName')->once()->andReturn('mariadb');
        DB::shouldReceive('select')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM parts')), [5, 8, 12])
            ->andReturn([
                (object) ['binaries_id' => 5, 'parts' => 2, 'bytes' => 20],
                (object) ['binaries_id' => 8, 'parts' => 4, 'bytes' => 40],
                (object) ['binaries_id' => 12, 'parts' => 6, 'bytes' => 60],
            ]);
        DB::shouldReceive('beginTransaction')->once();
        // Row 8 is held by a concurrent chunk transaction.
        DB::shouldReceive('select')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'ORDER BY id FOR UPDATE SKIP LOCKED')), [5, 8, 12])
            ->andReturn([(object) ['id' => 5], (object) ['id' => 12]]);

        $statements = [];
        DB::shouldReceive('statement')
            ->twice()
            ->andReturnUsing(static function (string $sql, array $bindings) use (&$statements): bool {
                $statements[] = [$sql, $bindings];

                return true;
            });
        DB::shouldReceive('commit')->once();

        self::assertTrue($handler->syncPartCounts());

        self::assertStringStartsWith('UPDATE binaries b INNER JOIN (', $statements[0][0]);
        self::assertSame([5, 2, 20, 12, 6, 60], $statements[0][1], 'the batch only touches the rows it locked');
        self::assertSame(
            'UPDATE binaries SET currentparts = GREATEST(currentparts, ?), partsize = GREATEST(partsize, ?) WHERE id = ?',
            $statements[1][0],
        );
        self::assertSame([4, 40, 8], $statements[1][1]);
    }

    public function test_when_every_row_is_contended_no_batch_update_runs(): void
    {
        $handler = new BinaryHandler;
        (new \ReflectionProperty($handler, 'touchedBinaryIds'))->setValue($handler, [3 => true]);

        DB::shouldReceive('getDriverName')->once()->andReturn('mariadb');
        DB::shouldReceive('select')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM parts')), [3])
            ->andReturn([(object) ['binaries_id' => 3, 'parts' => 1, 'bytes' => 9]]);
        DB::shouldReceive('beginTransaction')->once();
        DB::shouldReceive('select')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'SKIP LOCKED')), [3])
            ->andReturn([]);
        DB::shouldReceive('commit')->once();
        DB::shouldReceive('statement')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_starts_with($sql, 'UPDATE binaries SET')), [1, 9, 3])
            ->andReturnTrue();

        self::assertTrue($handler->syncPartCounts());
    }
}
