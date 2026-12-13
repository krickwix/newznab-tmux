<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Models\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pre-release shape gate for single-file hex junk (audit it7, R7-1).
 *
 * A collection matches when ALL of these hold:
 *  - its group is in the allowlist (default alt.binaries.boneless);
 *  - totalfiles <= 1;
 *  - fromname is `<12 hex>@<12 hex>.invalid`;
 *  - subject is `[001/001] "<16 hex>.bin" yEnc`, optionally ` (1/1)`;
 *  - 0 < filesize < max bytes (default 1 MiB).
 *
 * Mode off does nothing (no query). Mode shadow counts matches and logs one
 * line per pass. Mode enforce also returns the matched ids so the caller adds
 * them to its existing rejected set (deleteCollectionsAndDescendants); this
 * class never deletes anything itself. The same shape outside the allowlist
 * is only counted, as group "other", mode "shadow", never rejected.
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

    private readonly string $mode;

    /** @var array<string, true> lower-case group names */
    private readonly array $groups;

    private readonly int $maxBytes;

    private readonly ReleaseShapeGateTelemetry $telemetry;

    /** @var array<int, string> groups_id => lower-case name */
    private array $groupNames = [];

    /**
     * @param  list<string>|null  $groups  null = config('nntmux.release_shape_gate_groups')
     */
    public function __construct(
        ?string $mode = null,
        ?array $groups = null,
        ?int $maxBytes = null,
        ?ReleaseShapeGateTelemetry $telemetry = null,
    ) {
        $this->mode = self::normalizeMode($mode ?? (string) config('nntmux.release_shape_gate_mode', self::MODE_SHADOW));
        $groups ??= (array) config('nntmux.release_shape_gate_groups', self::DEFAULT_GROUPS);
        $normalized = [];
        foreach ($groups as $group) {
            $group = strtolower(trim((string) $group));
            if ($group !== '') {
                $normalized[$group] = true;
            }
        }
        $this->groups = $normalized;
        $maxBytes ??= (int) config('nntmux.release_shape_gate_max_bytes', self::DEFAULT_MAX_BYTES);
        $this->maxBytes = $maxBytes > 0 ? $maxBytes : self::DEFAULT_MAX_BYTES;
        $this->telemetry = $telemetry ?? new ReleaseShapeGateTelemetry;
    }

    public static function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));

        return \in_array($mode, [self::MODE_OFF, self::MODE_SHADOW, self::MODE_ENFORCE], true) ? $mode : self::MODE_SHADOW;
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

    /**
     * Pure predicate on one collection's fields (group allowlist excluded).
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
     * Evaluate one bounded slice of collection ids.
     *
     * @param  list<int>  $collectionIds
     * @return list<int> ids to reject (non-empty only in enforce mode)
     */
    public function reject(array $collectionIds): array
    {
        if ($this->mode === self::MODE_OFF || $collectionIds === []) {
            return [];
        }

        try {
            return $this->evaluate($collectionIds);
        } catch (Throwable $e) {
            Log::warning('release shape gate failed open', [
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
    private function evaluate(array $collectionIds): array
    {
        $rows = Collection::query()
            ->whereIn('id', $collectionIds)
            ->where('totalfiles', '<=', 1)
            ->where('filesize', '>', 0)
            ->where('filesize', '<', $this->maxBytes)
            ->get(['id', 'groups_id', 'fromname', 'subject', 'totalfiles', 'filesize']);
        if ($rows->isEmpty()) {
            return [];
        }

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
            $name = $this->groupName((int) $row->getAttribute('groups_id'));
            $label = isset($this->groups[$name]) ? $name : ReleaseShapeGateTelemetry::OTHER_GROUP;
            $matched[$label][] = (int) $row->getAttribute('id');
        }
        if ($matched === []) {
            return [];
        }

        $rejected = [];
        $counts = [];
        foreach ($matched as $label => $ids) {
            $allowlisted = $label !== ReleaseShapeGateTelemetry::OTHER_GROUP;
            $mode = $allowlisted ? $this->mode : self::MODE_SHADOW;
            $this->telemetry->record($label, $mode, \count($ids));
            $counts[$label] = [$mode => \count($ids)];
            if ($allowlisted && $this->mode === self::MODE_ENFORCE) {
                array_push($rejected, ...$ids);
            }
        }

        Log::info('release shape gate', [
            'mode' => $this->mode,
            'matched' => $counts,
            'rejected' => \count($rejected),
        ]);

        return $rejected;
    }

    private function groupName(int $groupId): string
    {
        if (! \array_key_exists($groupId, $this->groupNames)) {
            $this->groupNames[$groupId] = strtolower((string) DB::table('usenet_groups')->where('id', $groupId)->value('name'));
        }

        return $this->groupNames[$groupId];
    }
}
