<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\BacklogGrowthWindow;
use PHPUnit\Framework\TestCase;

final class BacklogGrowthWindowTest extends TestCase
{
    public function test_no_anchor_a_full_window_old_is_zero_growth(): void
    {
        $window = new BacklogGrowthWindow(900);

        $first = $window->advance(['binaries' => 400_000], 10_000, []);
        self::assertSame(['binaries' => 0.0], $first['growth']);
        self::assertSame([[10_000, ['binaries' => 400_000]]], $first['samples']);

        // 14 min later, +500k: still inside the window, still unmeasured.
        $later = $window->advance(['binaries' => 900_000], 10_840, $first['samples']);
        self::assertSame(['binaries' => 0.0], $later['growth']);
    }

    public function test_a_burst_inside_the_window_reads_as_at_most_its_amplitude_over_the_window(): void
    {
        // A flat ~430k level with a one-cycle +140k insert burst every 3 min,
        // observed every 18 s. The slow EWMA (alpha 0.05) turns each burst
        // into a 0.05 x 140k x 60 / 18 = 23k/min spike, x 60 min = 1.4M
        // projected: a guard trip on a flat backlog. The windowed delta can
        // only ever see the burst as amplitude / window (9.3k/min), and only
        // on the one cycle the burst is current.
        $window = new BacklogGrowthWindow(900);
        $samples = [];
        $ewma = 0.0;
        $previous = null;
        $maxDelta = 0.0;
        $maxEwma = 0.0;
        $nonZeroDelta = 0;
        $cycles = 0;
        for ($t = 0; $t <= 3_600; $t += 18) {
            $level = 430_000 + ($t % 180 === 0 ? 140_000 : 0);
            $step = $window->advance(['binaries' => $level], 100_000 + $t, $samples);
            $samples = $step['samples'];
            if ($previous !== null) {
                $ewma = 0.05 * (($level - $previous) * 60 / 18) + 0.95 * $ewma;
            }
            $previous = $level;
            if ($t >= 1_000) {
                $cycles++;
                $maxDelta = max($maxDelta, abs($step['growth']['binaries']));
                $maxEwma = max($maxEwma, $ewma);
                $nonZeroDelta += $step['growth']['binaries'] > 1.0 ? 1 : 0;
            }
        }

        self::assertLessThanOrEqual(140_000 / 15 + 1, $maxDelta);
        self::assertGreaterThan(2 * $maxDelta, $maxEwma);
        self::assertLessThanOrEqual((int) ceil($cycles / 10) + 1, $nonZeroDelta);
    }

    public function test_a_sustained_trend_is_measured_one_window_late_at_most(): void
    {
        $window = new BacklogGrowthWindow(900);
        $samples = [];
        $growth = [];
        for ($t = 0; $t <= 1_800; $t += 18) {
            $step = $window->advance(['binaries' => 400_000 + (int) round(5_000 * $t / 60)], 50_000 + $t, $samples);
            $samples = $step['samples'];
            $growth = $step['growth'];
        }

        self::assertEqualsWithDelta(5_000.0, $growth['binaries'], 1.0);
    }

    public function test_the_ring_is_spaced_and_bounded_and_keeps_its_anchor(): void
    {
        $window = new BacklogGrowthWindow(900, 60);
        $samples = [];
        for ($t = 0; $t <= 7_200; $t += 18) {
            $step = $window->advance(['binaries' => $t], 1_000 + $t, $samples);
            $samples = $step['samples'];
        }

        self::assertLessThanOrEqual(19, count($samples));
        // The oldest stored sample is the anchor: at least a window old, and
        // less than one spacing older than that.
        $age = 1_000 + 7_200 - $samples[0][0];
        self::assertGreaterThanOrEqual(900, $age);
        self::assertLessThan(900 + 60 + 18, $age);
        // Spaced at least 60 s apart.
        for ($i = 1; $i < count($samples); $i++) {
            self::assertGreaterThanOrEqual(60, $samples[$i][0] - $samples[$i - 1][0]);
        }
    }

    public function test_an_untrustworthy_ring_starts_over_instead_of_guessing(): void
    {
        $window = new BacklogGrowthWindow(900);

        foreach ([
            'not an array' => 'junk',
            'future sample' => [[5_000, ['binaries' => 1]]],
            'out of order' => [[1_000, ['binaries' => 1]], [900, ['binaries' => 1]]],
            'malformed' => [[1_000]],
        ] as $case => $samples) {
            $step = $window->advance(['binaries' => 10], 2_000, $samples);
            self::assertSame(['binaries' => 0.0], $step['growth'], $case);
            self::assertSame([[2_000, ['binaries' => 10]]], $step['samples'], $case);
        }
    }

    public function test_a_stage_missing_from_the_anchor_is_zero_growth(): void
    {
        $step = (new BacklogGrowthWindow(900))->advance(
            ['binaries' => 10, 'nzbs' => 50],
            2_000,
            [[1_000, ['binaries' => 4]]],
        );

        self::assertEqualsWithDelta(0.36, $step['growth']['binaries'], 0.0001);
        self::assertSame(0.0, $step['growth']['nzbs']);
    }
}
