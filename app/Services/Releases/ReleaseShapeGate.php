<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Models\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pre-release shape gate: two independent rules over one bounded slice of
 * ready collection ids, each with its own mode and group allowlist.
 *
 * Rule hex_single (audit it7, R7-1). A collection matches when ALL hold:
 *  - totalfiles <= 1;
 *  - fromname is `<12 hex>@<12 hex>.invalid`;
 *  - subject is `[001/001] "<16 hex>.bin" yEnc`, optionally ` (1/1)`;
 *  - 0 < filesize < max bytes (default 1 MiB).
 *
 * Rule poster_rar (audit it9). A collection matches when its fromname is one
 * of the active poster classes (POSTER_CLASS_PATTERNS, exact and anchored)
 * AND its subject is an archive file (POSTER_SUBJECT_PATTERN). No size or
 * file-count bound: these are complete multi-file passworded rar sets.
 *
 * Mode off does nothing for that rule (no query). Mode shadow counts matches
 * and logs one line per pass with a bounded sample. Mode enforce also returns
 * the matched ids so the caller adds them to its existing rejected set
 * (deleteCollectionsAndDescendants); this class never deletes anything
 * itself. A match outside the rule's allowlist is only counted, as group
 * "other", mode "shadow", never rejected.
 *
 * Fail-open: any error is logged and nothing is rejected.
 */
class ReleaseShapeGate
{
    public const MODE_OFF = 'off';

    public const MODE_SHADOW = 'shadow';

    public const MODE_ENFORCE = 'enforce';

    public const DEFAULT_GROUPS = ['alt.binaries.boneless'];

    public const DEFAULT_MAX_BYTES = 1048576;

    public const POSTER_PATTERN = '/^[0-9a-f]{12}@[0-9a-f]{12}\.invalid$/';

    public const SUBJECT_PATTERN = '/^\[0*1\/0*1\] "[0-9a-f]{16}\.bin" yEnc(?: \(1\/1\))?$/';

    /**
     * Poster classes validated by audit it9 (0 kept releases all-time each).
     * A: one exact poster. B: `<8 mixhex> <<8 mixhex>@<8 mixhex>.<2-3 alnum>>`.
     * C: `<8 hex> <<12 hex>@<10 hex>.net>` (lower-case hex, only .net seen).
     *
     * @var array<string, string>
     */
    public const POSTER_CLASS_PATTERNS = [
        'A' => '/^house-of-usenet\.com@ngPost\.com\z/',
        'B' => '/^[0-9A-Fa-f]{8} <[0-9A-Fa-f]{8}@[0-9A-Fa-f]{8}\.[0-9A-Za-z]{2,3}>\z/',
        'C' => '/^[0-9a-f]{8} <[0-9a-f]{12}@[0-9a-f]{10}\.net>\z/',
    ];

    /** Archive subject: optional `[k/N] ` (or `[k/N] - `), quoted rar/7z/par2 name, yEnc. */
    public const POSTER_SUBJECT_PATTERN = '/^(?:\[\d{1,5}\/\d{1,5}\] (?:- )?)?"[^"]{1,240}\.(?:part\d{1,4}\.rar|rar|r\d{2,3}|7z\.\d{3}|par2|vol\d{1,4}\+\d{1,4}\.par2)" yEnc(?: \(\d{1,5}\/\d{1,5}\))?\z/';

    public const SAMPLE_SIZE = 5;

    private readonly string $mode;

    /** @var array<string, true> lower-case group names */
    private readonly array $groups;

    private readonly int $maxBytes;

    private readonly string $posterMode;

    /** @var array<string, true> lower-case group names */
    private readonly array $posterGroups;

    /** @var list<string> active poster classes (subset of A, B, C) */
    private readonly array $posterClasses;

    private readonly ReleaseShapeGateTelemetry $telemetry;

    /** @var array<int, string> groups_id => lower-case name */
    private array $groupNames = [];

    /**
     * @param  list<string>|null  $groups  null = config('nntmux.release_shape_gate_groups')
     * @param  list<string>|null  $posterGroups  null = config('nntmux.release_poster_gate_groups')
     * @param  list<string>|null  $posterClasses  null = config('nntmux.release_poster_gate_classes')
     */
    public function __construct(
        ?string $mode = null,
        ?array $groups = null,
        ?int $maxBytes = null,
        ?ReleaseShapeGateTelemetry $telemetry = null,
        ?string $posterMode = null,
        ?array $posterGroups = null,
        ?array $posterClasses = null,
    ) {
        $this->mode = self::normalizeMode($mode ?? (string) config('nntmux.release_shape_gate_mode', self::MODE_SHADOW));
        $this->groups = self::normalizeGroups($groups ?? (array) config('nntmux.release_shape_gate_groups', self::DEFAULT_GROUPS));
        $maxBytes ??= (int) config('nntmux.release_shape_gate_max_bytes', self::DEFAULT_MAX_BYTES);
        $this->maxBytes = $maxBytes > 0 ? $maxBytes : self::DEFAULT_MAX_BYTES;
        $this->posterMode = self::normalizeMode($posterMode ?? (string) config('nntmux.release_poster_gate_mode', self::MODE_SHADOW));
        $this->posterGroups = self::normalizeGroups($posterGroups ?? (array) config('nntmux.release_poster_gate_groups', self::DEFAULT_GROUPS));
        $this->posterClasses = self::normalizeClasses($posterClasses ?? (array) config('nntmux.release_poster_gate_classes', array_keys(self::POSTER_CLASS_PATTERNS)));
        $this->telemetry = $telemetry ?? new ReleaseShapeGateTelemetry;
    }

    public static function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));

        return \in_array($mode, [self::MODE_OFF, self::MODE_SHADOW, self::MODE_ENFORCE], true) ? $mode : self::MODE_SHADOW;
    }

    /**
     * Upper-cased known classes, in A, B, C order; unknown tokens are dropped.
     *
     * @param  array<mixed>  $classes
     * @return list<string>
     */
    public static function normalizeClasses(array $classes): array
    {
        $wanted = array_map(static fn (mixed $class): string => strtoupper(trim((string) $class)), $classes);

        return array_values(array_filter(
            array_keys(self::POSTER_CLASS_PATTERNS),
            static fn (string $class): bool => \in_array($class, $wanted, true),
        ));
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /** @return list<string> */
    public function groups(): array
    {
        return array_keys($this->groups);
    }

    public function posterMode(): string
    {
        return $this->posterMode;
    }

    /** @return list<string> */
    public function posterGroups(): array
    {
        return array_keys($this->posterGroups);
    }

    /** @return list<string> */
    public function posterClasses(): array
    {
        return $this->posterClasses;
    }

    /**
     * Pure hex_single predicate on one collection's fields (group allowlist excluded).
     */
    public function matchesShape(string $fromname, string $subject, int $totalfiles, int $filesize): bool
    {
        return $totalfiles <= 1
            && $filesize > 0
            && $filesize < $this->maxBytes
            && preg_match(self::POSTER_PATTERN, $fromname) === 1
            && preg_match(self::SUBJECT_PATTERN, $subject) === 1;
    }

    /**
     * Pure poster_rar predicate (group allowlist excluded): the matching
     * active class, or null.
     */
    public function matchPosterClass(string $fromname, string $subject): ?string
    {
        if ($this->posterClasses === [] || preg_match(self::POSTER_SUBJECT_PATTERN, $subject) !== 1) {
            return null;
        }
        foreach ($this->posterClasses as $class) {
            if (preg_match(self::POSTER_CLASS_PATTERNS[$class], $fromname) === 1) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Evaluate one bounded slice of collection ids.
     *
     * @param  list<int>  $collectionIds
     * @return list<int> ids to reject (non-empty only for a rule in enforce mode)
     */
    public function reject(array $collectionIds): array
    {
        if ($collectionIds === []) {
            return [];
        }

        $rejected = [];
        if ($this->mode !== self::MODE_OFF) {
            $rejected = $this->guarded(ReleaseShapeGateTelemetry::RULE_HEX_SINGLE, fn (): array => $this->evaluateHex($collectionIds));
        }
        if ($this->posterMode !== self::MODE_OFF && $this->posterClasses !== []) {
            $rejected = [...$rejected, ...$this->guarded(ReleaseShapeGateTelemetry::RULE_POSTER_RAR, fn (): array => $this->evaluatePoster($collectionIds))];
        }

        return array_values(array_unique($rejected));
    }

    /**
     * @param  callable(): list<int>  $evaluate
     * @return list<int>
     */
    private function guarded(string $rule, callable $evaluate): array
    {
        try {
            return $evaluate();
        } catch (Throwable $e) {
            Log::warning('release shape gate failed open', [
                'rule' => $rule,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param  list<int>  $collectionIds
     * @return list<int>
     */
    private function evaluateHex(array $collectionIds): array
    {
        $rows = Collection::query()
            ->whereIn('id', $collectionIds)
            ->where('totalfiles', '<=', 1)
            ->where('filesize', '>', 0)
            ->where('filesize', '<', $this->maxBytes)
            ->get(['id', 'groups_id', 'fromname', 'subject', 'totalfiles', 'filesize']);

        /** @var array<string, list<int>> $matched label group => ids */
        $matched = [];
        foreach ($rows as $row) {
            if (! $this->matchesShape(
                (string) $row->getAttribute('fromname'),
                (string) $row->getAttribute('subject'),
                (int) $row->getAttribute('totalfiles'),
                (int) $row->getAttribute('filesize'),
            )) {
                continue;
            }
            $label = $this->groupLabel((int) $row->getAttribute('groups_id'), $this->groups);
            $matched[$label][] = (int) $row->getAttribute('id');
        }

        return $this->settle(ReleaseShapeGateTelemetry::RULE_HEX_SINGLE, $this->mode, $matched);
    }

    /**
     * @param  list<int>  $collectionIds
     * @return list<int>
     */
    private function evaluatePoster(array $collectionIds): array
    {
        $rows = Collection::query()
            ->whereIn('id', $collectionIds)
            ->get(['id', 'groups_id', 'fromname', 'subject']);

        /** @var array<string, list<int>> $matched label group => ids */
        $matched = [];
        $sample = [];
        foreach ($rows as $row) {
            $fromname = (string) $row->getAttribute('fromname');
            $subject = (string) $row->getAttribute('subject');
            $class = $this->matchPosterClass($fromname, $subject);
            if ($class === null) {
                continue;
            }
            $id = (int) $row->getAttribute('id');
            $label = $this->groupLabel((int) $row->getAttribute('groups_id'), $this->posterGroups);
            $matched[$label][] = $id;
            if (\count($sample) < self::SAMPLE_SIZE) {
                $sample[] = [
                    'id' => $id,
                    'class' => $class,
                    'group' => $label,
                    'fromname' => mb_substr($fromname, 0, 80),
                    'subject' => mb_substr($subject, 0, 120),
                ];
            }
        }

        return $this->settle(ReleaseShapeGateTelemetry::RULE_POSTER_RAR, $this->posterMode, $matched, $sample);
    }

    /**
     * Count, log and pick the ids to reject for one rule.
     *
     * @param  array<string, list<int>>  $matched  label group => ids
     * @param  list<array<string, mixed>>  $sample
     * @return list<int>
     */
    private function settle(string $rule, string $ruleMode, array $matched, array $sample = []): array
    {
        if ($matched === []) {
            return [];
        }

        $rejected = [];
        $counts = [];
        foreach ($matched as $label => $ids) {
            $allowlisted = $label !== ReleaseShapeGateTelemetry::OTHER_GROUP;
            $mode = $allowlisted ? $ruleMode : self::MODE_SHADOW;
            $this->telemetry->record($label, $mode, \count($ids), $rule);
            $counts[$label] = [$mode => \count($ids)];
            if ($allowlisted && $ruleMode === self::MODE_ENFORCE) {
                array_push($rejected, ...$ids);
            }
        }

        $context = [
            'rule' => $rule,
            'mode' => $ruleMode,
            'matched' => $counts,
            'rejected' => \count($rejected),
        ];
        if ($sample !== []) {
            $context['sample'] = $sample;
        }
        Log::info('release shape gate', $context);

        return $rejected;
    }

    /**
     * @param  array<string, true>  $allowlist
     */
    private function groupLabel(int $groupId, array $allowlist): string
    {
        $name = $this->groupName($groupId);

        return isset($allowlist[$name]) ? $name : ReleaseShapeGateTelemetry::OTHER_GROUP;
    }

    private function groupName(int $groupId): string
    {
        if (! \array_key_exists($groupId, $this->groupNames)) {
            $this->groupNames[$groupId] = strtolower((string) DB::table('usenet_groups')->where('id', $groupId)->value('name'));
        }

        return $this->groupNames[$groupId];
    }

    /**
     * @param  array<mixed>  $groups
     * @return array<string, true>
     */
    private static function normalizeGroups(array $groups): array
    {
        $normalized = [];
        foreach ($groups as $group) {
            $group = strtolower(trim((string) $group));
            if ($group !== '') {
                $normalized[$group] = true;
            }
        }

        return $normalized;
    }
}
