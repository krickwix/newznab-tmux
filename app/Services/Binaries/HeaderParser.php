<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Services\BlacklistService;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use App\Services\NNTP\NntpArticleDate;
use Illuminate\Support\Facades\Log;

/**
 * Parses and filters raw NNTP headers.
 */
final class HeaderParser
{
    private BlacklistService $blacklistService;

    private ObfuscatedSubjectNormalizer $obfuscatedSubjectNormalizer;

    private int $notYEnc = 0;

    private int $blacklisted = 0;

    private int $invalidDate = 0;

    private int $obfuscationNormalized = 0;

    /** Articles the junk filter flagged (shadow) or dropped (enforce) in this batch. */
    private int $junkFiltered = 0;

    /** Articles the junk filter actually removed from this batch (enforce, allowlisted group), all rules. */
    private int $junkDropped = 0;

    /** Articles the shape rules (JunkShapeDetector) flagged in this batch, on top of $junkFiltered. */
    private int $junkShapesFiltered = 0;

    /** @var array<string, int> flagged articles per rule in this batch */
    private array $junkFilteredByRule = [];

    public const JUNK_FILTER_OFF = 'off';

    public const JUNK_FILTER_SHADOW = 'shadow';

    public const JUNK_FILTER_ENFORCE = 'enforce';

    private string $junkFilterMode;

    private PerArticleObfuscationDetector $junkDetector;

    /** Own mode for the JunkShapeDetector rules, so they can shadow while poster_slot enforces. */
    private string $junkShapesMode;

    private JunkShapeDetector $junkShapeDetector;

    /**
     * Own mode for the invalid_poster_bigset rule (new in it7), so it can
     * shadow while sha1_subject and rotating_slot enforce.
     */
    private string $junkInvalidPosterMode;

    /**
     * Groups where enforce really drops (lower-case names, as keys). In every
     * other group enforce behaves as shadow: count and log, keep the article.
     *
     * @var array<string, true>
     */
    private array $junkFilterEnforceGroups;

    private IngestJunkFilterTelemetry $junkTelemetry;

    /**
     * @param  list<string>|null  $junkFilterEnforceGroups  null = config('nntmux.ingest_junk_filter_enforce_groups')
     * @param  string|null  $junkShapesMode  null = config('nntmux.ingest_junk_filter_shapes_mode')
     * @param  string|null  $junkInvalidPosterMode  null = config('nntmux.ingest_junk_filter_invalid_poster_mode')
     */
    public function __construct(
        ?BlacklistService $blacklistService = null,
        ?ObfuscatedSubjectNormalizer $obfuscatedSubjectNormalizer = null,
        ?string $junkFilterMode = null,
        ?int $junkFilterMinNames = null,
        ?array $junkFilterEnforceGroups = null,
        ?IngestJunkFilterTelemetry $junkTelemetry = null,
        ?string $junkShapesMode = null,
        ?JunkShapeDetector $junkShapeDetector = null,
        ?string $junkInvalidPosterMode = null,
    ) {
        $this->blacklistService = $blacklistService ?? new BlacklistService;
        $this->obfuscatedSubjectNormalizer = $obfuscatedSubjectNormalizer ?? new ObfuscatedSubjectNormalizer;

        $this->junkFilterMode = self::normalizeMode($junkFilterMode ?? self::configValue('nntmux.ingest_junk_filter_mode', self::JUNK_FILTER_SHADOW));
        $this->junkShapesMode = self::normalizeMode($junkShapesMode ?? self::configValue('nntmux.ingest_junk_filter_shapes_mode', self::JUNK_FILTER_SHADOW));
        $this->junkInvalidPosterMode = self::normalizeMode($junkInvalidPosterMode ?? self::configValue('nntmux.ingest_junk_filter_invalid_poster_mode', self::JUNK_FILTER_SHADOW));
        $this->junkShapeDetector = $junkShapeDetector ?? new JunkShapeDetector(
            (int) self::configValue('nntmux.ingest_junk_filter_shapes_min_names', 10),
            (float) self::configValue('nntmux.ingest_junk_filter_shapes_min_singleton_ratio', 0.9),
            (int) self::configValue('nntmux.ingest_junk_filter_invalid_poster_min_parts', 100),
        );
        $this->junkDetector = new PerArticleObfuscationDetector(
            max(2, $junkFilterMinNames ?? (int) self::configValue('nntmux.ingest_junk_filter_min_names', 5))
        );
        $groups = $junkFilterEnforceGroups
            ?? (array) self::configValue('nntmux.ingest_junk_filter_enforce_groups', ['alt.binaries.boneless']);
        $this->junkFilterEnforceGroups = [];
        foreach ($groups as $group) {
            $group = strtolower(trim((string) $group));
            if ($group !== '') {
                $this->junkFilterEnforceGroups[$group] = true;
            }
        }
        $this->junkTelemetry = $junkTelemetry ?? new IngestJunkFilterTelemetry;
    }

    /**
     * The mode that applies to one group: enforce only drops in allowlisted
     * groups and degrades to shadow everywhere else.
     */
    public function junkFilterModeFor(string $groupName): string
    {
        return $this->effectiveMode($this->junkFilterMode, $groupName);
    }

    /** Same per-group degradation for the shape rules' own mode. */
    public function junkShapesModeFor(string $groupName): string
    {
        return $this->effectiveMode($this->junkShapesMode, $groupName);
    }

    /** Same per-group degradation for the invalid_poster_bigset rule's own mode. */
    public function junkInvalidPosterModeFor(string $groupName): string
    {
        return $this->effectiveMode($this->junkInvalidPosterMode, $groupName);
    }

    private function effectiveMode(string $mode, string $groupName): string
    {
        if ($mode === self::JUNK_FILTER_ENFORCE
            && ! isset($this->junkFilterEnforceGroups[strtolower(trim($groupName))])) {
            return self::JUNK_FILTER_SHADOW;
        }

        return $mode;
    }

    /** Blank or unknown => shadow. */
    private static function normalizeMode(mixed $mode): string
    {
        $mode = strtolower(trim(\is_scalar($mode) ? (string) $mode : ''));

        return \in_array($mode, [self::JUNK_FILTER_OFF, self::JUNK_FILTER_SHADOW, self::JUNK_FILTER_ENFORCE], true)
            ? $mode
            : self::JUNK_FILTER_SHADOW;
    }

    /** The parser is also built outside a booted app (plain unit tests). */
    private static function configValue(string $key, mixed $default): mixed
    {
        try {
            return config($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    /**
     * Reset counters for a new batch.
     */
    public function reset(): void
    {
        $this->notYEnc = 0;
        $this->blacklisted = 0;
        $this->invalidDate = 0;
        $this->obfuscationNormalized = 0;
        $this->junkFiltered = 0;
        $this->junkDropped = 0;
        $this->junkShapesFiltered = 0;
        $this->junkFilteredByRule = [];
    }

    /**
     * Parse and filter raw headers from NNTP.
     *
     * @param  array<int, array<string, mixed>>  $headers  Raw headers from NNTP
     * @param  string  $groupName  The newsgroup name
     * @param  bool  $partRepair  Whether this is a part repair scan
     * @param  list<int>|null  $missingParts  Missing part numbers if part repair
     * @return array<string, mixed> Filtered and parsed headers with article info
     */
    public function parse(
        array $headers,
        string $groupName,
        bool $partRepair = false,
        ?array $missingParts = null
    ): array {
        $parsed = [];
        $headersRepaired = [];
        $receivedNumbers = [];
        $normalizeObfuscated = $this->obfuscatedSubjectNormalizer->appliesTo($groupName);
        $missingPartLookup = $missingParts === null
            ? null
            : array_fill_keys(
                array_map(static fn (mixed $number): string => (string) $number, $missingParts),
                true
            );

        foreach ($headers as $header) {
            // Check if we got the article
            if (! isset($header['Number'])) {
                continue;
            }

            $receivedNumbers[] = $header['Number'];

            // For part repair, only process missing parts
            if ($partRepair && $missingPartLookup !== null) {
                if (! isset($missingPartLookup[(string) $header['Number']])) {
                    continue;
                }
            }

            if (NntpArticleDate::timestamp($header['Date'] ?? null) === null) {
                $this->invalidDate++;

                continue;
            }

            // Parse subject to get base name and part/total like "(12/45)"
            if (! preg_match('/^\s*(?!Usenet Index Post)(.+?)\s+\((\d+)\/(\d+)\)/', $header['Subject'], $matches)) {
                $this->notYEnc++;

                continue;
            }

            // Normalize to include yEnc if missing
            if (stripos($header['Subject'], 'yEnc') === false) {
                $matches[1] .= ' yEnc';
            }

            // Collapse per-article obfuscation tokens so every article of a
            // file shares one collection key and one binary hash.
            if ($normalizeObfuscated) {
                $normalized = $this->obfuscatedSubjectNormalizer->normalize($matches[1]);
                if ($normalized !== null) {
                    $matches[1] = $normalized['name'];
                    $header['collection_file_number'] = $normalized['file_number'];
                    $header['collection_total_files'] = $normalized['total_files'];
                    $this->obfuscationNormalized++;
                }
            }

            $header['matches'] = $matches;

            // Filter subject based on black/white list
            if ($this->blacklistService->isBlackListed($header, $groupName)) {
                $this->blacklisted++;

                continue;
            }

            // Ensure Bytes is set
            if (empty($header['Bytes'])) {
                $header['Bytes'] = $header[':bytes'] ?? 0;
            }

            $parsed[] = [
                'header' => $header,
                'repaired' => $partRepair,
            ];
            if ($partRepair) {
                $headersRepaired[] = $header['Number'];
            }
        }

        // Part repair fetches only missing articles: too few to judge, and
        // the purge still covers whatever slips through there.
        if (! $partRepair && $parsed !== []
            && ($this->junkFilterMode !== self::JUNK_FILTER_OFF
                || $this->junkShapesMode !== self::JUNK_FILTER_OFF
                || $this->junkInvalidPosterMode !== self::JUNK_FILTER_OFF)) {
            $parsed = $this->filterPerArticleObfuscation($parsed, $groupName);
        }

        return [
            'headers' => array_column($parsed, 'header'),
            'repaired' => $headersRepaired,
            'received' => $receivedNumbers,
            'notYEnc' => $this->notYEnc,
            'blacklisted' => $this->blacklisted,
            'invalidDate' => $this->invalidDate,
            'obfuscationNormalized' => $this->obfuscationNormalized,
            'junkFiltered' => $this->junkFiltered,
            'junkDropped' => $this->junkDropped,
            'junkFilterMode' => $this->junkFilterModeFor($groupName),
            'junkShapesFiltered' => $this->junkShapesFiltered,
            'junkShapesMode' => $this->junkShapesModeFor($groupName),
            'junkInvalidPosterMode' => $this->junkInvalidPosterModeFor($groupName),
            'junkFilteredByRule' => $this->junkFilteredByRule,
        ];
    }

    /**
     * Shadow: count and log what would be dropped, keep everything.
     * Enforce (allowlisted group only): drop it like a blacklisted header --
     * still in 'received', so the cursor advances past it and it is never
     * queued for part repair. Enforce in any other group acts as shadow.
     *
     * Rule poster_slot (PerArticleObfuscationDetector) follows
     * ingest_junk_filter_mode; the JunkShapeDetector rules follow their own
     * ingest_junk_filter_shapes_mode and only see what poster_slot left;
     * invalid_poster_bigset follows ingest_junk_filter_invalid_poster_mode and
     * only sees what both left.
     *
     * @param  list<array{header: array<string, mixed>, repaired: bool}>  $parsed
     * @return list<array{header: array<string, mixed>, repaired: bool}>
     */
    private function filterPerArticleObfuscation(array $parsed, string $groupName): array
    {
        $headers = array_column($parsed, 'header');
        $telemetryGroup = isset($this->junkFilterEnforceGroups[strtolower(trim($groupName))])
            ? strtolower(trim($groupName))
            : IngestJunkFilterTelemetry::OTHER_GROUP;
        $drop = [];

        $primary = $this->junkFilterMode === self::JUNK_FILTER_OFF
            ? ['flagged' => [], 'groups' => []]
            : $this->junkDetector->detect($headers);
        $this->junkFiltered = \count($primary['flagged']);
        if ($this->junkFiltered > 0) {
            $mode = $this->junkFilterModeFor($groupName);
            $enforce = $mode === self::JUNK_FILTER_ENFORCE;
            $this->junkFilteredByRule[IngestJunkFilterTelemetry::RULE_POSTER_SLOT] = $this->junkFiltered;
            $this->junkTelemetry->record($telemetryGroup, $mode, $this->junkFiltered);
            Log::info('ingest per-article junk filter', [
                'mode' => $mode,
                'group' => $groupName,
                'articles' => \count($parsed),
                $enforce ? 'dropped' : 'would_drop' => $this->junkFiltered,
                'keys' => \count($primary['groups']),
                'top' => \array_slice($primary['groups'], 0, 3, true),
            ]);
            if ($enforce) {
                $drop = $primary['flagged'];
            }
        }

        $skip = $primary['flagged'];
        $ruleSets = [
            [$this->junkShapesMode, $this->junkShapesModeFor($groupName), [JunkShapeDetector::RULE_SHA1_SUBJECT, JunkShapeDetector::RULE_ROTATING_SLOT]],
            [$this->junkInvalidPosterMode, $this->junkInvalidPosterModeFor($groupName), [JunkShapeDetector::RULE_INVALID_POSTER_BIGSET]],
        ];
        foreach ($ruleSets as [$configuredMode, $mode, $rules]) {
            if ($configuredMode === self::JUNK_FILTER_OFF) {
                continue;
            }
            $shapes = $this->junkShapeDetector->detect($headers, $skip, $rules);
            $flagged = \count($shapes['flagged']);
            if ($flagged === 0) {
                continue;
            }
            $this->junkShapesFiltered += $flagged;
            $skip += array_fill_keys(array_keys($shapes['flagged']), true);
            $enforce = $mode === self::JUNK_FILTER_ENFORCE;
            $byRule = array_count_values($shapes['flagged']);
            ksort($byRule);
            foreach ($byRule as $rule => $count) {
                $this->junkFilteredByRule[$rule] = $count;
                $this->junkTelemetry->record($telemetryGroup, $mode, $count, $rule);
            }
            Log::info('ingest junk shape filter', [
                'mode' => $mode,
                'group' => $groupName,
                'articles' => \count($parsed),
                $enforce ? 'dropped' : 'would_drop' => $flagged,
                'rules' => $byRule,
                'keys' => \count($shapes['groups']),
                'top' => \array_slice($shapes['groups'], 0, 3, true),
            ]);
            if ($enforce) {
                $drop += array_fill_keys(array_keys($shapes['flagged']), true);
            }
        }

        if ($drop === []) {
            return $parsed;
        }

        $this->junkDropped = \count($drop);

        return array_values(array_diff_key($parsed, $drop));
    }

    /**
     * Update blacklist last_activity for matched rules.
     */
    public function flushBlacklistUpdates(): void
    {
        $ids = $this->blacklistService->getAndClearIdsToUpdate();
        if (! empty($ids)) {
            $this->blacklistService->updateBlacklistUsage($ids); // @phpstan-ignore argument.type
        }
    }

    /**
     * Get count of non-yEnc headers filtered.
     */
    public function getNotYEncCount(): int
    {
        return $this->notYEnc;
    }

    /**
     * Get count of blacklisted headers.
     */
    public function getBlacklistedCount(): int
    {
        return $this->blacklisted;
    }

    /**
     * Articles flagged as per-article-obfuscated junk in the last batch
     * (dropped in enforce mode, only counted in shadow mode).
     */
    public function getJunkFilteredCount(): int
    {
        return $this->junkFiltered;
    }

    /**
     * Articles the shape rules (sha1_subject, rotating_slot,
     * invalid_poster_bigset) flagged in the
     * last batch, in either mode; not included in getJunkFilteredCount().
     */
    public function getJunkShapesFilteredCount(): int
    {
        return $this->junkShapesFiltered;
    }

    /**
     * Articles the junk filter removed from the last batch, all rules (0
     * unless enforce applied to its group).
     */
    public function getJunkDroppedCount(): int
    {
        return $this->junkDropped;
    }

    /**
     * Get count of headers whose obfuscation token was stripped.
     */
    public function getObfuscationNormalizedCount(): int
    {
        return $this->obfuscationNormalized;
    }

    /**
     * Extract highest and lowest article info from headers.
     *
     * @param  array<int, array<string, mixed>>  $headers
     * @return array<string, mixed>
     */
    public function getArticleRange(array $headers): array
    {
        $numbered = array_values(array_filter(
            $headers,
            static fn (array $header): bool => isset($header['Number']) && is_numeric($header['Number'])
        ));

        if ($numbered === []) {
            return [];
        }

        usort(
            $numbered,
            static fn (array $left, array $right): int => (int) $left['Number'] <=> (int) $right['Number']
        );

        $first = $numbered[0];
        $last = $numbered[array_key_last($numbered)];
        $firstDate = null;
        $lastDate = null;

        foreach ($numbered as $header) {
            if (NntpArticleDate::timestamp($header['Date'] ?? null) !== null) {
                $firstDate = $header['Date'];
                break;
            }
        }

        for ($index = \count($numbered) - 1; $index >= 0; $index--) {
            if (NntpArticleDate::timestamp($numbered[$index]['Date'] ?? null) !== null) {
                $lastDate = $numbered[$index]['Date'];
                break;
            }
        }

        $result = ['firstArticleNumber' => $first['Number']];
        if ($firstDate !== null) {
            $result['firstArticleDate'] = $firstDate;
        }
        $result['lastArticleNumber'] = $last['Number'];
        if ($lastDate !== null) {
            $result['lastArticleDate'] = $lastDate;
        }

        return $result;
    }
}
