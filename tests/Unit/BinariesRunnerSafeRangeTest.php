<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Runners\BinariesRunner;
use PHPUnit\Framework\TestCase;
use stdClass;

final class BinariesRunnerSafeRangeTest extends TestCase
{
    public function test_safe_binaries_partial_range_stops_at_remaining_article_count(): void
    {
        $group = new stdClass;
        $group->groupname = 'alt.binaries.blu-ray';
        $group->our_last = 1000;
        $group->their_last = 41505;

        $queueFactories = (new BinariesRunner)->safeBinaryQueueEntries($group, 10000, 50000);
        $queues = [];
        foreach ($queueFactories as $offset => $queueFactory) {
            $queues[] = $queueFactory($offset + 1);
        }

        $this->assertSame([
            'part_repair  alt.binaries.blu-ray',
            'get_range  binaries  alt.binaries.blu-ray  1001  11000  2',
            'get_range  binaries  alt.binaries.blu-ray  11001  21000  3',
            'get_range  binaries  alt.binaries.blu-ray  21001  21505  4',
        ], $queues);
    }

    public function test_dispatch_order_spreads_concurrent_ranges_a_stride_apart(): void
    {
        $this->assertSame(
            [0, 3, 6, 9, 12, 15, 18, 1, 4, 7, 10, 13, 16, 19, 2, 5, 8, 11, 14, 17],
            BinariesRunner::dispatchOrder(20, 8),
        );
        $this->assertSame([0, 1, 2, 3], BinariesRunner::dispatchOrder(4, 1));
        $this->assertSame([0, 1], BinariesRunner::dispatchOrder(2, 8));
        $this->assertSame([], BinariesRunner::dispatchOrder(0, 8));

        foreach ([[20, 8], [21, 8], [7, 3], [100, 8], [5, 16]] as [$count, $parallel]) {
            $order = BinariesRunner::dispatchOrder($count, $parallel);
            sort($order);
            $this->assertSame(range(0, $count - 1), $order, "{$count}/{$parallel} must dispatch every range once");
        }
    }

    public function test_safe_binaries_queue_entries_follow_the_dispatch_order(): void
    {
        $group = new stdClass;
        $group->groupname = 'alt.binaries.boneless';
        $group->our_last = 1000;
        $group->their_last = 1000 + 20000 + 50000;

        $runner = new BinariesRunner;
        $queues = [];
        foreach ($runner->safeBinaryQueueEntries($group, 10000, 50000, 2) as $offset => $queueFactory) {
            $queues[] = $queueFactory($offset + 1);
        }

        $this->assertSame([
            'part_repair  alt.binaries.boneless',
            'get_range  binaries  alt.binaries.boneless  1001  11000  2',
            'get_range  binaries  alt.binaries.boneless  31001  41000  3',
            'get_range  binaries  alt.binaries.boneless  11001  21000  4',
            'get_range  binaries  alt.binaries.boneless  41001  51000  5',
            'get_range  binaries  alt.binaries.boneless  21001  31000  6',
        ], $queues);
        $this->assertSame(
            [[1001, 11000], [11001, 21000], [21001, 31000], [31001, 41000], [41001, 51000]],
            $runner->safeBinaryRanges($group, 10000, 50000),
        );
    }

    public function test_a_small_gap_has_no_ranges(): void
    {
        $group = new stdClass;
        $group->groupname = 'alt.binaries.teevee';
        $group->our_last = 1000;
        $group->their_last = 1000 + 20000 + 15000;

        $this->assertSame([], (new BinariesRunner)->safeBinaryRanges($group, 10000, 50000));
    }
}
