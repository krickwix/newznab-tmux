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

    /** Articles the junk filter actually removed from this batch (enforce, allowlisted group). */
    private int $junkDropped = 0;

    public const JUNK_FILTER_OFF = 'off';

    public const JUNK_FILTER_SHADOW = 'shadow';

    public const JUNK_FILTER_ENFORCE = 'enforce';

    private string $junkFilterMode;

    private PerArticleObfuscationDetector $junkDetector;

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
     */
    public function __construct(
        ?BlacklistService $blacklistService = null,
        ?ObfuscatedSubjectNormalizer $obfuscatedSubjectNormalizer = null,
        ?string $junkFilterMode = null,
        ?int $junkFilterMinNames = null,
        ?array $junkFilterEnforceGroups = null,
        ?IngestJunkFilterTelemetry $junkTelemetry = null,
    ) {
        $this->blacklistService = $blacklistService ?? new BlacklistService;
        $this->obfuscatedSubjectNormalizer = $obfuscatedSubjectNormalizer ?? new ObfuscatedSubjectNormalizer;

        $mode = strtolower(trim((string) ($junkFilterMode ?? self::configValue('nntmux.ingest_junk_filter_mode', self::JUNK_FILTER_SHADOW))));
        $this->junkFilterMode = \in_array($mode, [self::JUNK_FILTER_OFF, self::JUNK_FILTER_SHADOW, self::JUNK_FILTER_ENFORCE], true)
            ? $mode
            : self::JUNK_FILTER_SHADOW;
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
        if ($this->junkFilterMode === self::JUNK_FILTER_ENFORCE
            && ! isset($this->junkFilterEnforceGroups[strtolower(trim($groupName))])) {
            return self::JUNK_FILTER_SHADOW;
        }

        return $this->junkFilterMode;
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
        if (! $partRepair && $this->junkFilterMode !== self::JUNK_FILTER_OFF && $parsed !== []) {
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
        ];
    }

    /**
     * Shadow: count and log what would be dropped, keep everything.
     * Enforce (allowlisted group only): drop it like a blacklisted header --
     * still in 'received', so the cursor advances past it and it is never
     * queued for part repair. Enforce in any other group acts as shadow.
     *
     * @param  list<array{header: array<string, mixed>, repaired: bool}>  $parsed
     * @return list<array{header: array<string, mixed>, repaired: bool}>
     */
    private function filterPerArticleObfuscation(array $parsed, string $groupName): array
    {
        $result = $this->junkDetector->detect(array_column($parsed, 'header'));
        $this->junkFiltered = \count($result['flagged']);
        if ($this->junkFiltered === 0) {
            return $parsed;
        }

        $mode = $this->junkFilterModeFor($groupName);
        $enforce = $mode === self::JUNK_FILTER_ENFORCE;
        $this->junkTelemetry->record(
            isset($this->junkFilterEnforceGroups[strtolower(trim($groupName))])
                ? strtolower(trim($groupName))
                : IngestJunkFilterTelemetry::OTHER_GROUP,
            $mode,
            $this->junkFiltered,
        );
        Log::info('ingest per-article junk filter', [
            'mode' => $mode,
            'group' => $groupName,
            'articles' => \count($parsed),
            $enforce ? 'dropped' : 'would_drop' => $this->junkFiltered,
            'keys' => \count($result['groups']),
            'top' => \array_slice($result['groups'], 0, 3, true),
        ]);

        if (! $enforce) {
            return $parsed;
        }

        $this->junkDropped = $this->junkFiltered;

        return array_values(array_diff_key($parsed, $result['flagged']));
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
     * Articles the junk filter removed from the last batch (0 unless enforce
     * applied to its group).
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
