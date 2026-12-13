<?php

declare(strict_types=1);

namespace App\Services\Orchestrator;

/**
 * Backlog growth measured as a level delta over a trailing window.
 *
 * The pressure signals used to project growth with a per-cycle EWMA of the
 * snapshot-to-snapshot rate. Ingest is bursty on a 1-3 min period (a
 * binaries run inserts ~200k articles in ~40 s; boneless collections cross
 * the in-flight boundary in waves), and even the slow EWMA (alpha 0.05, a
 * ~6.5 min time constant at ~18 s cycles) passed those bursts through: over
 * a 60 min horizon a single run read as a breach and held header ingest at
 * the 160 s guard timer on 49% of v319 cycles. The level change from the
 * newest sample at least one window old is blind to anything periodic
 * inside the window and still sees a real trend, one window late at most.
 * A replay of the v319 and v317 decision logs: 98-100% steady tier.
 *
 * Pure: the caller persists the returned samples and passes them back,
 * already checked for freshness and schema. No anchor old enough (the first
 * window after a cold start) is zero growth, as the EWMAs cold-start at 0.
 */
final readonly class BacklogGrowthWindow
{
    public function __construct(
        private int $windowSeconds,
        private int $sampleSpacingSeconds = 60,
    ) {}

    /**
     * @param  array<string, int>  $levels
     * @param  mixed  $samples  the previously returned samples, or anything else to start over
     * @return array{growth: array<string, float>, samples: list<array{0: int, 1: array<string, int>}>}
     */
    public function advance(array $levels, int $now, mixed $samples): array
    {
        $window = max(1, $this->windowSeconds);
        $ring = $this->validSamples($samples, $now);

        $anchorIndex = null;
        foreach ($ring as $index => [$at]) {
            if ($now - $at >= $window) {
                $anchorIndex = $index;
            }
        }

        $growth = [];
        foreach ($levels as $stage => $level) {
            $growth[$stage] = 0.0;
            if ($anchorIndex !== null && isset($ring[$anchorIndex][1][$stage])) {
                [$at, $anchorLevels] = $ring[$anchorIndex];
                $growth[$stage] = (float) (($level - $anchorLevels[$stage]) * 60 / ($now - $at));
            }
        }

        // The anchor stays until a newer sample is old enough to replace it.
        if ($anchorIndex !== null) {
            $ring = array_slice($ring, $anchorIndex);
        }
        $last = $ring === [] ? null : $ring[array_key_last($ring)];
        if ($last === null || $now - $last[0] >= max(1, $this->sampleSpacingSeconds)) {
            $ring[] = [$now, array_map('intval', $levels)];
        }
        $cap = (int) ceil($window / max(1, $this->sampleSpacingSeconds)) + 4;
        if (count($ring) > $cap) {
            $ring = array_slice($ring, -$cap);
        }

        return ['growth' => $growth, 'samples' => array_values($ring)];
    }

    /** @return list<array{0: int, 1: array<string, int>}> */
    private function validSamples(mixed $samples, int $now): array
    {
        if (! is_array($samples)) {
            return [];
        }

        $ring = [];
        $previousAt = PHP_INT_MIN;
        foreach ($samples as $sample) {
            // Anything malformed, out of order or from the future means the
            // stored ring cannot be trusted: start over rather than guess.
            if (! is_array($sample) || ! isset($sample[0], $sample[1]) || ! is_array($sample[1])
                || ! is_numeric($sample[0])
            ) {
                return [];
            }
            $at = (int) $sample[0];
            if ($at <= $previousAt || $at > $now) {
                return [];
            }
            $levels = [];
            foreach ($sample[1] as $stage => $level) {
                if (is_string($stage) && is_numeric($level)) {
                    $levels[$stage] = (int) $level;
                }
            }
            $ring[] = [$at, $levels];
            $previousAt = $at;
        }

        return $ring;
    }
}
