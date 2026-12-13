<?php

declare(strict_types=1);

namespace App\Services\Binaries;

/**
 * Two per-article junk shapes that PerArticleObfuscationDetector's
 * (poster, [k/N] slot, total parts) key cannot see (alt.binaries.boneless,
 * 2026-12-13, audit it2 "Recall", it4 characterisation):
 *
 * - sha1_subject: `<40 hex> yEnc (x/10)`. Every article carries a new sha1,
 *   so every article is its own collection; no name ever repeats and no
 *   collection ever got a second part. 0 releases in 7 days had this subject.
 *   Keyed on (subject shape, total part count) for the whole batch, without
 *   the poster: the poster is not a reliable invariant of this class.
 * - rotating_slot: `[k/N] "<16 hex>.bin" yEnc (x/N)` from `<12hex>@<12hex>.invalid`.
 *   The slot k changes on every article too, so each (poster, slot, parts)
 *   key holds one name. Keyed on (poster, N, total part count), slot dropped.
 *
 * Inside a key a name seen exactly once in the batch is a "singleton". A key
 * is flagged only when it holds at least $minNames singleton names AND the
 * singletons are at least $minSingletonRatio of the key's articles; only the
 * singleton articles are flagged. Real posts repeat each name once per part
 * the batch holds, so their singletons come from batch edges only and stay a
 * small share of the key. Single-article files (total part count <= 1) are
 * never looked at (audit it2 J1: they complete on arrival and are releases).
 *
 * - invalid_poster_bigset: `<28 base62> yEnc (k/7490)` from
 *   `<16 hex> <32 hex@invalid.invalid>` (a.b.multimedia.aviation, 2026-12-13,
 *   audit it7 #3). One big post per poster, a new random token on every
 *   article, so each article is a 1-of-N collection the hopeless purge
 *   deletes ~20 min later (~5k/min during the flood). Keyed on (poster, total
 *   part count); only posts of at least $minInvalidPosterParts parts are
 *   looked at.
 *
 * Callers pass the indexes the primary detector already flagged in $skip, so
 * these rules only count what it missed.
 */
final class JunkShapeDetector
{
    public const RULE_SHA1_SUBJECT = 'sha1_subject';

    public const RULE_ROTATING_SLOT = 'rotating_slot';

    public const RULE_INVALID_POSTER_BIGSET = 'invalid_poster_bigset';

    /** @var list<string> */
    public const RULES = [self::RULE_SHA1_SUBJECT, self::RULE_ROTATING_SLOT, self::RULE_INVALID_POSTER_BIGSET];

    private const SHA1_SUBJECT = '/^\s*([0-9a-f]{40})\s+yEnc\s*$/i';

    /** Same subject shape as PerArticleObfuscationDetector::SHAPE. */
    private const SLOT_SUBJECT = '/^\s*\[\d+\/(\d+)\]\s*(?:-\s*)?"([^"]+)"\s*yEnc\s*$/i';

    /** `f1a25dc1faf5c104 <07131594e3eed4684f78865f320ac31f@invalid.invalid>` */
    private const INVALID_POSTER = '/^\s*[0-9a-f]{16}\s+<[0-9a-f]{32}@invalid\.invalid>\s*$/i';

    /** `iFrpGQ9YY8sssCBY5KwKIvX7ZVKK yEnc`: one random token, no file name or [k/N]. */
    private const TOKEN_SUBJECT = '/^\s*[A-Za-z0-9]{20,40}\s+yEnc\s*$/i';

    private readonly int $minNames;

    private readonly int $minInvalidPosterParts;

    private readonly float $minSingletonRatio;

    public function __construct(int $minNames = 10, float $minSingletonRatio = 0.9, int $minInvalidPosterParts = 100)
    {
        $this->minNames = max(2, $minNames);
        $this->minSingletonRatio = min(1.0, max(0.5, $minSingletonRatio));
        $this->minInvalidPosterParts = max(2, $minInvalidPosterParts);
    }

    /**
     * @param  array<int, array<string, mixed>>  $headers  parsed headers: 'matches' from HeaderParser (1 = subject, 3 = total parts) and 'From'
     * @param  array<int, true>  $skip  header indexes already flagged by another rule
     * @param  list<string>  $rules  rules to evaluate (subset of RULES)
     * @return array{flagged: array<int, string>, groups: array<string, int>} flagged header index => rule; flagged count per "rule|key"
     */
    public function detect(array $headers, array $skip = [], array $rules = self::RULES): array
    {
        $enabled = array_fill_keys(array_intersect($rules, self::RULES), true);
        if ($enabled === []) {
            return ['flagged' => [], 'groups' => []];
        }

        /** @var array<string, array<string, list<int>>> $byKey "rule|key" => name => header indexes */
        $byKey = [];

        foreach ($headers as $index => $header) {
            if (isset($skip[$index])) {
                continue;
            }
            $matches = $header['matches'] ?? null;
            if (! \is_array($matches) || ! isset($matches[1], $matches[3]) || ! \is_string($matches[1])) {
                continue;
            }
            $parts = (int) $matches[3];
            // A one-part file is complete on arrival; see the class comment.
            if ($parts <= 1) {
                continue;
            }

            if (isset($enabled[self::RULE_SHA1_SUBJECT]) && preg_match(self::SHA1_SUBJECT, $matches[1], $shape) === 1) {
                $byKey[self::RULE_SHA1_SUBJECT.'|sha1|'.$parts][strtolower($shape[1])][] = $index;

                continue;
            }

            if (isset($enabled[self::RULE_ROTATING_SLOT]) && preg_match(self::SLOT_SUBJECT, $matches[1], $shape) === 1) {
                $from = \is_string($header['From'] ?? null) ? $header['From'] : '';
                $byKey[self::RULE_ROTATING_SLOT.'|'.$from.'|*/'.(int) $shape[1].'|'.$parts][$shape[2]][] = $index;

                continue;
            }

            if (isset($enabled[self::RULE_INVALID_POSTER_BIGSET])
                && $parts >= $this->minInvalidPosterParts
                && \is_string($header['From'] ?? null)
                && preg_match(self::INVALID_POSTER, $header['From']) === 1
                && preg_match(self::TOKEN_SUBJECT, $matches[1]) === 1) {
                $byKey[self::RULE_INVALID_POSTER_BIGSET.'|'.strtolower(trim($header['From'])).'|'.$parts][trim($matches[1])][] = $index;
            }
        }

        $flagged = [];
        $groups = [];
        foreach ($byKey as $key => $names) {
            $singletons = array_filter($names, static fn (array $indexes): bool => \count($indexes) === 1);
            $singletonCount = \count($singletons);
            if ($singletonCount < $this->minNames) {
                continue;
            }
            $articles = array_sum(array_map('count', $names));
            if ($singletonCount < $this->minSingletonRatio * $articles) {
                continue;
            }

            $rule = (string) strstr($key, '|', true);
            foreach ($singletons as $indexes) {
                $flagged[$indexes[0]] = $rule;
            }
            $groups[$key] = $singletonCount;
        }

        arsort($groups);

        return ['flagged' => $flagged, 'groups' => $groups];
    }
}
