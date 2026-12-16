<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinaryHandler;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The MariaDB form of BinaryHandler's id lookups (NNTMUX_BINARIES_LOOKUP_ROW_IN):
 * one `(collections_id, col) IN ((?, ?), ...)` statement per 500 pairs on
 * the matching composite index. The SQLite test database never takes this
 * path, so the statements are captured with DB::pretend(),
 * which reports them with the bindings already substituted.
 */
class BinaryRowInLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
    }

    public function test_hash_lookup_is_one_row_in_statement_on_the_hash_index(): void
    {
        $queries = $this->capture('binaryhash', 'UNHEX(?)', [
            7 => ['aa', 'bb', 'aa'],
            9 => ['cc'],
        ]);

        $this->assertCount(1, $queries);
        $this->assertSame(
            'SELECT id FROM binaries FORCE INDEX (ix_binaries_collection_hash) '
            .'WHERE (collections_id, binaryhash) IN ((7, UNHEX(\'aa\')),(7, UNHEX(\'bb\')),(9, UNHEX(\'cc\')))',
            $queries[0]['query'],
        );
        // Duplicates within a collection are dropped; pairs keep collection order.
        $this->assertSame([7, 'aa', 7, 'bb', 9, 'cc'], $queries[0]['bindings']);
    }

    public function test_file_number_lookup_uses_the_unique_file_number_index(): void
    {
        $queries = $this->capture('filenumber', '?', [3 => [1, 2]]);

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('FORCE INDEX (ux_collection_id_filenumber)', $queries[0]['query']);
        $this->assertStringContainsString('(collections_id, filenumber) IN ((3, 1),(3, 2))', $queries[0]['query']);
        $this->assertSame([3, 1, 3, 2], $queries[0]['bindings']);
    }

    public function test_statements_are_cut_at_the_value_cap(): void
    {
        $values = [];
        for ($c = 1; $c <= 501; $c++) {
            $values[$c] = [$c * 10];
        }

        $queries = $this->capture('filenumber', '?', $values);

        $this->assertCount(2, $queries);
        $this->assertCount(1000, $queries[0]['bindings']);
        $this->assertSame([501, 5010], $queries[1]['bindings']);
    }

    public function test_a_column_without_a_composite_index_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->capture('name', '?', [1 => ['x']]);
    }

    /**
     * @param  array<int, list<int|string>>  $valuesByCollection
     * @return list<array{query: string, bindings: array<int, mixed>}>
     */
    private function capture(string $column, string $placeholder, array $valuesByCollection): array
    {
        $method = new ReflectionMethod(BinaryHandler::class, 'selectBinariesByRowIn');
        $handler = new BinaryHandler;

        return array_map(
            static fn (array $q): array => ['query' => $q['query'], 'bindings' => array_values($q['bindings'])],
            DB::pretend(static fn () => $method->invoke($handler, 'id', $column, $placeholder, $valuesByCollection)),
        );
    }
}
