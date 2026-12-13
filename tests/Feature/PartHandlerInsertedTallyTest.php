<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Binaries\PartHandler;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The per-binary inserted-row tally the incremental recount adds to
 * currentparts. A row INSERT IGNORE dropped must never be counted: a
 * statement that dropped some rows makes every binary in it unknown.
 */
final class PartHandlerInsertedTallyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge();
        DB::reconnect();
        DB::statement('CREATE TABLE parts (
            binaries_id INT, number INT, messageid VARCHAR(255), partnumber INT, size INT,
            UNIQUE(binaries_id, number)
        )');
    }

    public function test_fully_inserted_statements_are_tallied_per_binary(): void
    {
        $handler = new PartHandler(100);
        foreach ([[7, 1, 10], [7, 2, 20], [9, 1, 5]] as [$binary, $number, $bytes]) {
            $handler->addPart($binary, $this->header($number, $bytes));
        }
        self::assertTrue($handler->flush());

        self::assertSame([7 => [2, 30], 9 => [1, 5]], $handler->insertedPartTally());
    }

    public function test_a_statement_with_dropped_duplicates_makes_its_binaries_unknown(): void
    {
        DB::table('parts')->insert(['binaries_id' => 7, 'number' => 2, 'messageid' => 'x', 'partnumber' => 2, 'size' => 20]);

        $handler = new PartHandler(100);
        foreach ([[7, 1, 10], [7, 2, 20], [9, 1, 5]] as [$binary, $number, $bytes]) {
            $handler->addPart($binary, $this->header($number, $bytes));
        }
        $handler->flush();

        self::assertSame([], $handler->insertedPartTally(), 'neither 7 nor 9 can be placed');
    }

    public function test_an_all_duplicate_statement_is_known_to_add_nothing(): void
    {
        DB::table('parts')->insert(['binaries_id' => 7, 'number' => 1, 'messageid' => 'x', 'partnumber' => 1, 'size' => 10]);

        $handler = new PartHandler(100);
        $handler->addPart(7, $this->header(1, 10));
        $handler->flush();

        self::assertSame([7 => [0, 0]], $handler->insertedPartTally());
    }

    public function test_a_repeat_in_a_later_flush_of_the_same_batch_is_not_counted_twice(): void
    {
        $handler = new PartHandler(100);
        $handler->addPart(7, $this->header(1, 10));
        $handler->flush();
        $handler->addPart(7, $this->header(1, 10));
        $handler->addPart(7, $this->header(2, 10));
        $handler->flush();

        self::assertSame([], $handler->insertedPartTally(), 'the second statement dropped a row: unknown');
        self::assertSame(2, (int) DB::table('parts')->count());

        $handler->reset();
        self::assertSame([], $handler->insertedPartTally());
    }

    public function test_storage_hands_the_committed_tally_to_the_recount(): void
    {
        $source = (string) file_get_contents(app_path('Services/Binaries/HeaderStorageService.php'));
        $note = strpos($source, '$this->binaryHandler->noteInsertedParts($this->partHandler->insertedPartTally());');
        $commit = strpos($source, '$transaction->finish()');
        $sync = strpos($source, '$this->binaryHandler->syncPartCounts(');

        self::assertNotFalse($note);
        self::assertGreaterThan((int) $commit, (int) $note, 'after the commit');
        self::assertLessThan((int) $sync, (int) $note, 'before the recount');
    }

    /** @return array<string, mixed> */
    private function header(int $number, int $bytes): array
    {
        return [
            'Number' => $number,
            'Message-ID' => "m{$number}-".bin2hex(random_bytes(3)).'@x',
            'Bytes' => $bytes,
            'matches' => [2 => $number],
        ];
    }
}
