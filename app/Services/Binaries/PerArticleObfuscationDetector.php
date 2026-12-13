<?php

declare(strict_types=1);

namespace App\Services\Binaries;

/**
 * Finds per-article-obfuscated junk inside one header batch.
 *
 * The shape (alt.binaries.boneless, Dec 2026): `[16/62] "<32 random chars>"
 * yEnc (x/1286)` from one poster, where every article of file 16/62 carries
 * a different random name. Each article becomes its own collection, binary
 * and part that never completes, and the hopeless purge deletes them again
 * (~18k collections/min, 85-90% of all collection inserts).
 *
 * Articles are grouped by (poster, [k/N] slot, total part count). In a real
 * post every part of file k shares one name, so a name appears once per part
 * the batch holds. A name seen exactly once in its group is a "singleton";
 * a group is flagged only when it holds at least $minNames singleton names,
 * and only those singleton articles are flagged -- names seen more than once
 * are always kept. A real post can only produce a singleton at a batch edge
 * (at most one per file per edge), so reaching the threshold would need
 * several parallel releases by one poster with the same file count and the
 * same part count per file, all cut at the same file by the batch edge.
 *
 * Single-article files (total part count <= 1) are never flagged: hex-named
 * posters put up bursts of `[001/001] "<hex>.bin" yEnc (1/1)` posts, each
 * with its own name. Every one is complete at insert and becomes a release
 * (cat 20), so it is not purge junk -- flagging it would only lose releases
 * (435-1,302/day measured, audit it2 J1).
 */
final class PerArticleObfuscationDetector
{
    /** `[k/N] "name" yEnc` or `[k/N] - "name" yEnc`, nothing else, after the (x/y) counter was removed. */
    private const SHAPE = '/^\s*\[(\d+)\/(\d+)\]\s*(?:-\s*)?"([^"]+)"\s*yEnc\s*$/i';

    public function __construct(private readonly int $minNames = 5) {}

    /**
     * @param  array<int, array<string, mixed>>  $headers  parsed headers: 'matches' from HeaderParser (1 = subject, 3 = total parts) and 'From'
     * @return array{flagged: array<int, true>, groups: array<string, int>} flagged header indexes; flagged count per group key
     */
    public function detect(array $headers): array
    {
        /** @var array<string, array<string, list<int>>> $byKey key => name => header indexes */
        $byKey = [];

        foreach ($headers as $index => $header) {
            $matches = $header['matches'] ?? null;
            if (! \is_array($matches) || ! isset($matches[1], $matches[3]) || ! \is_string($matches[1])) {
                continue;
            }
            // A one-part file is complete on arrival; see the class comment.
            if ((int) $matches[3] <= 1) {
                continue;
            }
            if (preg_match(self::SHAPE, $matches[1], $shape) !== 1) {
                continue;
            }

            $from = \is_string($header['From'] ?? null) ? $header['From'] : '';
            $key = $from.'|'.(int) $shape[1].'/'.(int) $shape[2].'|'.(int) $matches[3];
            $byKey[$key][$shape[3]][] = $index;
        }

        $flagged = [];
        $groups = [];
        foreach ($byKey as $key => $names) {
            $singletons = array_filter($names, static fn (array $indexes): bool => \count($indexes) === 1);
            if (\count($singletons) < $this->minNames) {
                continue;
            }

            foreach ($singletons as $indexes) {
                $flagged[$indexes[0]] = true;
            }
            $groups[$key] = \count($singletons);
        }

        arsort($groups);

        return ['flagged' => $flagged, 'groups' => $groups];
    }
}
