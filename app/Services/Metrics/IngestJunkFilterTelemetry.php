<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Best-effort counter of articles the per-article junk filter acted on.
 *
 * mode=shadow counts articles that were flagged and kept; mode=enforce counts
 * articles that were dropped. The group label is bounded by the caller to the
 * enforce allowlist plus OTHER_GROUP, so a new newsgroup can never add a
 * series. The rule label is bounded to RULES; poster_slot keeps the original
 * key (and the original snapshot 'groups' shape), so existing counts carry
 * over. One INCRBY per rule per header batch that flagged anything; a Redis
 * outage only loses counts, never stops ingest.
 */
final class IngestJunkFilterTelemetry
{
    public const OTHER_GROUP = 'other';

    /** @var list<string> */
    public const MODES = ['shadow', 'enforce'];

    /** PerArticleObfuscationDetector (poster, [k/N] slot, parts). */
    public const RULE_POSTER_SLOT = 'poster_slot';

    /** @var list<string> poster_slot + JunkShapeDetector::RULES */
    public const RULES = [self::RULE_POSTER_SLOT, 'sha1_subject', 'rotating_slot', 'invalid_poster_bigset'];

    private const string KEY_PREFIX = 'metrics:ingest_junk_filter:articles:';

    public function record(string $group, string $mode, int $count, string $rule = self::RULE_POSTER_SLOT): bool
    {
        if ($count < 1 || ! \in_array($mode, self::MODES, true) || ! \in_array($rule, self::RULES, true) || ! $this->validGroup($group)) {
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
     * 'groups' is the poster_slot rule (original shape); 'rules' holds every
     * rule, poster_slot included: rule => group => mode => count.
     *
     * @param  list<string>  $groups
     * @return array{available: bool, groups: array<string, array<string, int>>, rules: array<string, array<string, array<string, int>>>}
     */
    public function snapshot(array $groups): array
    {
        $groups = array_values(array_filter(
            array_unique($groups),
            fn (string $group): bool => $this->validGroup($group),
        ));

        try {
            $keys = [];
            foreach (self::RULES as $rule) {
                foreach ($groups as $group) {
                    foreach (self::MODES as $mode) {
                        $keys[] = $this->key($group, $mode, $rule);
                    }
                }
            }
            $values = $keys === [] ? [] : $this->store()->many($keys);

            $rules = [];
            foreach (self::RULES as $rule) {
                foreach ($groups as $group) {
                    foreach (self::MODES as $mode) {
                        $rules[$rule][$group][$mode] = (int) ($values[$this->key($group, $mode, $rule)] ?? 0);
                    }
                }
            }

            return ['available' => true, 'groups' => $rules[self::RULE_POSTER_SLOT] ?? [], 'rules' => $rules];
        } catch (Throwable) {
            return ['available' => false, 'groups' => [], 'rules' => []];
        }
    }

    private function store(): Repository
    {
        return Cache::store((string) config('nntmux.distributed_lock_store', 'redis'));
    }

    private function key(string $group, string $mode, string $rule = self::RULE_POSTER_SLOT): string
    {
        $key = self::KEY_PREFIX.rawurlencode(strtolower($group)).':'.$mode;

        return $rule === self::RULE_POSTER_SLOT ? $key : $key.':'.$rule;
    }

    private function validGroup(string $group): bool
    {
        return \strlen($group) <= 255
            && preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $group) === 1;
    }
}
