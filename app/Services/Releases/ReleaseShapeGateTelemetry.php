<?php

declare(strict_types=1);

namespace App\Services\Releases;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Best-effort counter of collections the pre-release shape gate matched.
 *
 * mode=shadow counts matches that were kept; mode=enforce counts matches
 * that were rejected. The group label is bounded by the caller to the gate
 * allowlist plus OTHER_GROUP (always mode=shadow), so a new newsgroup can
 * never add a series. The rule label is one of RULES. One INCRBY per label
 * set per pass that matched; a Redis outage only loses counts, never stops
 * release processing. hex_single keeps its pre-rule Redis keys so its
 * counts carry over.
 */
final class ReleaseShapeGateTelemetry
{
    public const OTHER_GROUP = 'other';

    /** @var list<string> */
    public const MODES = ['shadow', 'enforce'];

    public const RULE_HEX_SINGLE = 'hex_single';

    public const RULE_POSTER_RAR = 'poster_rar';

    /** @var list<string> */
    public const RULES = [self::RULE_HEX_SINGLE, self::RULE_POSTER_RAR];

    private const string KEY_PREFIX = 'metrics:release_shape_gate:collections:';

    public function record(string $group, string $mode, int $count, string $rule = self::RULE_HEX_SINGLE): bool
    {
        if ($count < 1
            || ! \in_array($mode, self::MODES, true)
            || ! \in_array($rule, self::RULES, true)
            || ! $this->validGroup($group)) {
            return false;
        }

        try {
            $store = $this->store();
            $key = $this->key($group, $mode, $rule);
            if ($store->increment($key, $count) === false) {
                $store->forever($key, $count);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $groups
     * @return array{available: bool, groups: array<string, array<string, int>>}
     */
    public function snapshot(array $groups, string $rule = self::RULE_HEX_SINGLE): array
    {
        if (! \in_array($rule, self::RULES, true)) {
            return ['available' => false, 'groups' => []];
        }

        $groups = array_values(array_filter(
            array_unique(array_map('strtolower', $groups)),
            fn (string $group): bool => $this->validGroup($group),
        ));

        try {
            $keys = [];
            foreach ($groups as $group) {
                foreach (self::MODES as $mode) {
                    $keys[] = $this->key($group, $mode, $rule);
                }
            }
            $values = $keys === [] ? [] : $this->store()->many($keys);

            $snapshot = [];
            foreach ($groups as $group) {
                foreach (self::MODES as $mode) {
                    $snapshot[$group][$mode] = (int) ($values[$this->key($group, $mode, $rule)] ?? 0);
                }
            }

            return ['available' => true, 'groups' => $snapshot];
        } catch (Throwable) {
            return ['available' => false, 'groups' => []];
        }
    }

    private function store(): Repository
    {
        return Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
    }

    private function key(string $group, string $mode, string $rule): string
    {
        $prefix = $rule === self::RULE_HEX_SINGLE ? self::KEY_PREFIX : self::KEY_PREFIX.'rule:'.$rule.':';

        return $prefix.rawurlencode(strtolower($group)).':'.$mode;
    }

    private function validGroup(string $group): bool
    {
        return \strlen($group) <= 255
            && preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $group) === 1;
    }
}
