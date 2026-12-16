<?php

$currentForwardProviderReserve = (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_PROVIDER_RESERVE', 20_000);
if ($currentForwardProviderReserve < 19_000 || $currentForwardProviderReserve > 20_000) {
    $currentForwardProviderReserve = 20_000;
}

return [
    'db_name' => env('DB_DATABASE', 'nntmux'),
    'items_per_page' => env('ITEMS_PER_PAGE', 50),
    'items_per_cover_page' => env('ITEMS_PER_COVER_PAGE', 20),
    'max_pager_results' => env('MAX_PAGER_RESULTS', 125000),
    'echocli' => env('ECHOCLI', true),
    'rename_par2' => env('RENAME_PAR2', true),
    'rename_music_mediainfo' => env('RENAME_MUSIC_MEDIAINFO', true),
    // An empty value (e.g. CACHE_EXPIRY_LONG= rendered by envsubst for an unset
    // variable) falls back to the default instead of casting to 0, which would
    // make every Cache::put() a no-op.
    'cache_expiry_short' => filter_var(env('CACHE_EXPIRY_SHORT'), FILTER_VALIDATE_INT, ['options' => ['default' => 5, 'min_range' => 0]]),
    'cache_expiry_medium' => filter_var(env('CACHE_EXPIRY_MEDIUM'), FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 0]]),
    'cache_expiry_long' => filter_var(env('CACHE_EXPIRY_LONG'), FILTER_VALIDATE_INT, ['options' => ['default' => 15, 'min_range' => 0]]),
    'admin_username' => env('ADMIN_USER', 'admin'),
    'admin_password' => env('ADMIN_PASS', 'admin'),
    'admin_email' => env('ADMIN_EMAIL', 'admin@example.com'),
    'crc_token' => env('CRC_TOKEN', null),
    'multiprocessing_max_child_time' => env('NN_MULTIPROCESSING_MAX_CHILD_TIME', 1800),
    'concurrency_timeout' => env('NN_CONCURRENCY_TIMEOUT'),
    'stream_fork_output' => env('STREAM_FORK_OUTPUT', false),
    'inline_nzb_creation' => (bool) env('NNTMUX_INLINE_NZB_CREATION', true),
    // Post-processing fan-out: true groups the GUID buckets into at most
    // N (thread count) `postprocess:guid` children, each walking its buckets
    // serially; false spawns one child per bucket (the pre-batching path).
    'postprocess_batched_guids' => filter_var(env('NNTMUX_POSTPROCESS_BATCHED_GUIDS', true), FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE]) ?? true,
    // Split posting-identity sweep: page the candidate scan by collection id
    // (an index range, no sort) and fetch each page's binaries by
    // collections_id. false restores the lazyById-over-the-join scan, which
    // re-sorts the group's whole candidate set for every 1000-row page.
    'split_sweep_keyset' => filter_var(env('NNTMUX_SPLIT_SWEEP_KEYSET', true), FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE]) ?? true,
    'build_version' => env('NNTMUX_BUILD_VERSION', 'unknown'),
    'distributed_nzb_limit' => (int) env('NNTMUX_DISTRIBUTED_NZB_LIMIT', 1),
    // Hard ceiling on the releases one dedicated NZB worker cycle may attempt,
    // 0 for no cap (the historical behaviour). distributed_nzb_limit above is
    // not a ceiling: with a fresh orchestrator lease the lane takes
    // orchestrator_nzb_limit clamped to 5..20 instead, which on live is 100,
    // so a lane configured for 1 release per cycle ran 20. This cap is applied
    // last, under both branches, and the orchestrator cannot raise it.
    'distributed_nzb_limit_max' => max(0, (int) env('NNTMUX_DISTRIBUTED_NZB_LIMIT_MAX', 0)),
    // Judge NZB-creation eligibility by the same completion rule release
    // creation used to accept the release (stage 4's
    // GREATEST(1, CEIL(totalfiles * completionpercent / 100)) complete
    // binaries per collection) instead of rejecting any release with a single
    // short binary. Defaults to the historical, stricter rule.
    //
    // Enabling it makes ~4,178 releases writable that have been stuck at
    // nzbstatus = 0 for weeks, and writing an NZB deletes that release's
    // collections inline. Measure the drain in rows, not releases: this
    // backlog holds 341,049 binaries and 66,345,770 parts across 4,819
    // collections, about 71 binaries and 13,768 parts per release, roughly
    // 200x a normal one. At distributed_nzb_limit = 20 that is ~275k parts
    // rows deleted per run every ~21 s, about 13k rows/s sustained for an
    // hour. distributed_nzb_limit is the throttle; set that lane to 1 for the
    // first rollout (~24 h drain, ~700 rows/s) before raising it.
    'nzb_align_release_completion' => (bool) env('NNTMUX_NZB_ALIGN_RELEASE_COMPLETION', false),
    // Age in hours past which releases:remove-crap --type=hashed_unresolved
    // deletes an Other > Hashed release regardless of where post-processing
    // thinks it is. 0 keeps the post-processing arms as the only grounds for
    // removal, which leaves a release still queued for additional processing
    // (passwordstatus = -1, nzbstatus = 1, size inside the bounds) immortal.
    // Enabling this is a one-off bulk deletion on its first run: 6,196 of the
    // 11,799 cat-20 releases on live are over a week old. They are deleted one
    // at a time through the normal release-deletion service, not in bulk SQL.
    'remove_unresolved_hashed_max_age_hours' => max(0, (int) env('NNTMUX_REMOVE_UNRESOLVED_HASHED_MAX_AGE_HOURS', 0)),
    // Releases the unresolved-hashed removal may delete in one pass, 0 for no
    // limit. The lane runs roughly every 67 s, so 200 drains ~6,200 in about
    // 35 minutes with bounded per-pass work instead of one unbounded delete on
    // the first run after the age backstop above is enabled.
    'remove_unresolved_hashed_max_per_pass' => max(0, (int) env('NNTMUX_REMOVE_UNRESOLVED_HASHED_MAX_PER_PASS', 0)),
    // Minutes between full --time window sweeps for the REGEXP-only removecrap
    // types (blacklist, blfiles, codec) when the lane runs them incrementally.
    // In between, each pass checks only releases newer than the previous one
    // instead of re-running ~19 REGEXPs over the whole 4 h window every minute.
    // Blank env => default; 0 always sweeps the full window, as before.
    'removecrap_full_sweep_minutes' => filter_var(env('NNTMUX_REMOVECRAP_FULL_SWEEP_MINUTES'), FILTER_VALIDATE_INT, ['options' => ['default' => 60, 'min_range' => 0]]),
    // Offer the NZB lane's batch slots to real releases (more than one part,
    // or at least 1 MiB) before tiny single-part ones, keeping the lane's
    // order inside each class. Tiny releases only wait while real ones are
    // eligible. false restores the plain ID order. Blank env => true.
    'nzb_priority_real_first' => in_array(env('NNTMUX_NZB_PRIORITY_REAL_FIRST'), [null, ''], true)
        ? true
        : (filter_var(env('NNTMUX_NZB_PRIORITY_REAL_FIRST'), FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE]) ?? true),
    'distributed_nzb_sleep' => (int) env('NNTMUX_DISTRIBUTED_NZB_SLEEP', 60),
    'distributed_nzb_scan_cap' => (int) env('NNTMUX_DISTRIBUTED_NZB_SCAN_CAP', 10000),
    'distributed_nzb_lock_seconds' => (int) env('NNTMUX_DISTRIBUTED_NZB_LOCK_SECONDS', 7200),
    'distributed_nzb_terminal_stale_hours' => max(168, (int) env('NNTMUX_DISTRIBUTED_NZB_TERMINAL_STALE_HOURS', 168)),
    'distributed_nzb_terminal_stale_enabled' => filter_var(env('NNTMUX_DISTRIBUTED_NZB_TERMINAL_STALE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'distributed_release_pump_deadline_seconds' => min(30, max(5, (int) env('NNTMUX_DISTRIBUTED_RELEASE_PUMP_DEADLINE_SECONDS', 25))),
    'distributed_release_pump_batch_size' => min(500, max(25, (int) env('NNTMUX_DISTRIBUTED_RELEASE_PUMP_BATCH_SIZE', 200))),
    // How a releases pass runs its per-group pumps. "inprocess" runs them one
    // after another inside the already-booted worker; "spawn" starts one
    // `php artisan releases:process <gid>` child per group (each child pays
    // ~0.63 CPU-s of Laravel bootstrap, ~58 % of the lane's CPU on v319).
    // Anything else, including a blank value, means "inprocess".
    'releases_runner_mode' => strtolower(trim((string) env('NNTMUX_RELEASES_RUNNER_MODE', ''))) === 'spawn' ? 'spawn' : 'inprocess',
    // Collections scanned per stage per cooperative release slice; the stage
    // cursor advances by rows scanned so non-qualifying rows are not re-read.
    'release_stage_scan_window' => min(20_000, max(100, (int) env('NNTMUX_RELEASE_STAGE_SCAN_WINDOW', 2000))),
    // Stage 0, 1 and 6 page joins of one group bound the page by its id range
    // instead of a 10k-id IN list (MariaDB turns that into a temp table). The
    // join repeats the page's own filters, so the range selects the same rows.
    // false restores the IN list.
    'release_stage_page_range' => filter_var(env('NNTMUX_RELEASE_STAGE_PAGE_RANGE', true), FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE]) ?? true,
    // Collections whose only binary holds one part of a file of at least
    // min_parts parts are deleted this many hours after they were first seen.
    // 0 disables.
    'release_hopeless_singleton_age_hours' => max(0, (int) env('NNTMUX_RELEASE_HOPELESS_SINGLETON_AGE_HOURS', 0)),
    'release_hopeless_singleton_min_parts' => max(2, (int) env('NNTMUX_RELEASE_HOPELESS_SINGLETON_MIN_PARTS', 50)),
    // The dedicated hopeless-purge lane applies the same test with its own,
    // shorter age, in pages of `window` collections until its deadline. Busy
    // obfuscated groups (boneless) outrun the release stage by two orders of
    // magnitude. 0 disables the lane.
    'hopeless_purge_age_minutes' => max(0, (int) env('NNTMUX_HOPELESS_PURGE_AGE_MINUTES', 0)),
    'hopeless_purge_window' => min(50_000, max(100, (int) env('NNTMUX_HOPELESS_PURGE_WINDOW', 20_000))),
    'hopeless_purge_deadline_seconds' => min(3000, max(10, (int) env('NNTMUX_HOPELESS_PURGE_DEADLINE_SECONDS', 240))),
    'hopeless_purge_sleep_seconds' => max(1, (int) env('NNTMUX_HOPELESS_PURGE_SLEEP_SECONDS', 30)),
    // Lower part threshold the lane uses for collections that only matched
    // the generic regex (no group regex). 0 keeps min_parts for them too.
    'hopeless_purge_generic_min_parts' => max(0, (int) env('NNTMUX_HOPELESS_PURGE_GENERIC_MIN_PARTS', 0)),
    // "i/N" runs this replica as shard i of N (ids with id % N = i), with its
    // own cursor and worker lock. Empty runs one unsharded lane.
    'hopeless_purge_shard' => trim((string) env('NNTMUX_HOPELESS_PURGE_SHARD', '')),
    // Passes between full sweeps scan only the ids above the lane's
    // high-water mark. A full sweep over every id still runs on the first
    // pass in each process and then every this many minutes, for the rare
    // collection that turns hopeless after it was scanned. 0 = every pass is
    // a full sweep (the old behaviour). Blank env keeps the default.
    'hopeless_purge_full_sweep_minutes' => max(0, (int) filter_var(
        env('NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES'),
        FILTER_VALIDATE_INT,
        ['options' => ['default' => 60]]
    )),
    // Already-processed rows each name-fixing lane re-checks per run (methods 18
    // and 21), swept behind a cursor. 0 disables revisits.
    'namefix_subject_revisit_limit' => min(5000, max(0, (int) env('NNTMUX_NAMEFIX_SUBJECT_REVISIT_LIMIT', 50))),
    // After a revisit sweep wraps, the lane rests this long before sweeping again,
    // so a revisit set smaller than the budget is not re-read every cycle. 0 disables.
    'namefix_revisit_min_sweep_seconds' => max(0, (int) env('NNTMUX_NAMEFIX_REVISIT_MIN_SWEEP_SECONDS', 3600)),
    'distributed_release_sweep_groups' => min(10, max(1, (int) env('NNTMUX_DISTRIBUTED_RELEASE_SWEEP_GROUPS', 1))),
    // In-process releases lane: a group with no collection at filecheck 2, 3,
    // 15 or 16 (an indexed EXISTS, under 1 ms) whose last full pump pass
    // created nothing and finished inside its deadline is skipped until
    // idle_full_pass_seconds have passed since that pass. The full pass (scan
    // windows, stage 6 forced completion, stuck/retention cleanup) still runs
    // for every group at least that often. Off, or 0 seconds, runs every
    // selected group on every pass (the old behaviour). Blank env keeps the
    // defaults.
    'releases_idle_probe' => (static fn (mixed $value): bool => is_bool($value)
        ? $value
        : (trim((string) $value) === '' ? true : (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true))
    )(env('NNTMUX_RELEASES_IDLE_PROBE')),
    'releases_idle_full_pass_seconds' => min(3600, max(0, (int) filter_var(
        env('NNTMUX_RELEASES_IDLE_FULL_PASS_SECONDS'),
        FILTER_VALIDATE_INT,
        ['options' => ['default' => 60]]
    ))),
    // Seconds the release lane caches its active/backfill group id list. The
    // readiness query then reads those groups by id instead of scanning all
    // of usenet_groups every pass. A newly enabled group joins the lane up to
    // this much later. 0 runs the original full-scan query. Blank env keeps
    // the default.
    'releases_candidate_groups_cache_seconds' => min(3600, max(0, (int) filter_var(
        env('NNTMUX_RELEASES_CANDIDATE_GROUPS_CACHE_SECONDS'),
        FILTER_VALIDATE_INT,
        ['options' => ['default' => 120]]
    ))),
    // Smallest remaining range the backfill lane will work. It is also the
    // floor the orchestrator's candidate query and permit gate must respect:
    // granting a permit the lane would skip leaves orchestrator_bf_permit set
    // and wedges backfill, because a new grant needs it back at 0.
    'safe_backfill_min_articles' => max(1, (int) env('NNTMUX_SAFE_BACKFILL_MIN_ARTICLES', 100)),
    // How long a settled backfill range receipt is kept. complete() reads a
    // generation's receipts seconds after the claim, so this window is purely
    // forensic: long enough to inspect a failed generation, short enough that
    // the table cannot grow without bound at 35 rows per 350k permit.
    'backfill_receipt_retention_days' => min(365, max(1, (int) env('NNTMUX_BACKFILL_RECEIPT_RETENTION_DAYS', 14))),
    // Responsive inter-pass sleep (releases, binaries, nzb-backlog, backfill):
    // the sleep is cut into slices; after each one the lane re-reads its
    // orchestrator timer and lease (one indexed settings SELECT) and wakes
    // once it has slept the newly published timer. Blank env => default.
    'distributed_control_sleep_slice_seconds' => filter_var(env('NNTMUX_DISTRIBUTED_CONTROL_SLEEP_SLICE_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 5, 'min_range' => 1, 'max_range' => 60]]),
    // Comma list of lanes that keep a plain, uninterruptible sleep.
    'distributed_responsive_sleep_disabled_lanes' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_DISTRIBUTED_RESPONSIVE_SLEEP_DISABLED_LANES', '')),
    ))),
    'split_collection_reconcile_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_RECONCILE_GROUPS', '')),
    )))),
    // The reconciler can only merge collections that still exist, so the
    // partretentionhours cleanup is the real bound on this window; the ceiling
    // just has to stay above it so the lookback can track retention.
    'split_collection_reconcile_lookback_hours' => min(336, max(24, (int) env('NNTMUX_SPLIT_COLLECTION_RECONCILE_LOOKBACK_HOURS', 24))),
    'split_collection_reconcile_max_pairs_per_pass' => min(500, max(1, (int) env('NNTMUX_SPLIT_COLLECTION_RECONCILE_MAX_PAIRS_PER_PASS', 20))),
    'split_collection_reconcile_max_source_collections_per_pass' => min(2000, max(1, (int) env('NNTMUX_SPLIT_COLLECTION_RECONCILE_MAX_SOURCE_COLLECTIONS_PER_PASS', 100))),
    'split_collection_reconcile_cursor_store' => env('NNTMUX_SPLIT_COLLECTION_RECONCILE_CURSOR_STORE', 'array'),
    'split_collection_max_fanout_files' => min(200, max(2, (int) env('NNTMUX_SPLIT_COLLECTION_MAX_FANOUT_FILES', 20))),
    'split_collection_dynamic_pair_gap_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_DYNAMIC_PAIR_GAP_GROUPS', '')),
    )))),
    'split_collection_multi_payload_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_MULTI_PAYLOAD_GROUPS', '')),
    )))),
    'split_collection_max_multi_payload_files' => min(200, max(2, (int) env('NNTMUX_SPLIT_COLLECTION_MAX_MULTI_PAYLOAD_FILES', 40))),
    'split_collection_terminal_pair_repair_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_TERMINAL_PAIR_REPAIR_GROUPS', '')),
    )))),
    'split_collection_terminal_pair_repair_roots' => array_values(array_unique(array_filter(array_map(
        'intval',
        explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_TERMINAL_PAIR_REPAIR_ROOTS', '')),
    ), static fn (int $rootId): bool => $rootId > 0))),
    'split_collection_xref_gap_overrides' => array_reduce(
        array_filter(array_map('trim', explode(',', (string) env('NNTMUX_SPLIT_COLLECTION_XREF_GAP_OVERRIDES', '')))),
        static function (array $overrides, string $entry): array {
            if (preg_match('/^([^:\s,]+):([1-9][0-9]*)$/', $entry, $match) === 1) {
                $overrides[$match[1]] = min(20000, max(1, (int) $match[2]));
            }

            return $overrides;
        },
        [],
    ),
    // group:hours. A listed group's incomplete, unreleased collections expire
    // after these hours instead of partretentionhours. Only a value below
    // partretentionhours has any effect. Keep split-reconcile groups off this
    // list: their cohorts need the full window to merge.
    'collection_retention_hours_overrides' => array_reduce(
        array_filter(array_map('trim', explode(',', (string) env('NNTMUX_COLLECTION_RETENTION_HOURS_OVERRIDES', '')))),
        static function (array $overrides, string $entry): array {
            if (preg_match('/^([^:\s,]+):([1-9][0-9]*)$/', $entry, $match) === 1) {
                $overrides[$match[1]] = min(8760, (int) $match[2]);
            }

            return $overrides;
        },
        [],
    ),
    'orchestrator' => [
        // Hard per-statement bound for everything PipelineSnapshotRepository::capture()
        // issues, in seconds. 0 disables it.
        //
        // On 2026-11-29 the pipeline statement ran 3,801 s on live and nothing
        // threw, so nothing failed closed: the orchestrator sat in capture()
        // holding the leader lock while its own lease expired and every lane
        // dropped to its fail-safe timer. A capture that errors was already
        // handled; a capture that neither returns nor fails was not. This
        // turns the second into the first.
        'snapshot_statement_timeout_seconds' => max(0, (int) env('NNTMUX_ORCHESTRATOR_SNAPSHOT_STATEMENT_TIMEOUT_SECONDS', 20)),
        // Consecutive snapshot statement timeouts before the orchestrator
        // stops skipping cycles and fails closed. One timeout means only that
        // the pipeline could not be measured in time, which is not evidence
        // anything is wrong -- and failClosed() zeroes the lease and revokes
        // every permit, which costs the lanes far more than a skipped cycle.
        // The lease is ~600 s and the cycle ~24 s, so 5 escalates in about two
        // minutes, well inside it.
        'snapshot_timeout_fail_closed_streak' => max(1, (int) env('NNTMUX_ORCHESTRATOR_SNAPSHOT_TIMEOUT_FAIL_CLOSED_STREAK', 5)),
        // Warn when a capture takes at least this long, in seconds. 0 silences
        // it. The point is the trend: on 2026-11-29 this statement went from
        // 2 s to 3,801 s with no capture-duration metric to notice it.
        'snapshot_capture_warn_seconds' => max(0, (int) env('NNTMUX_ORCHESTRATOR_SNAPSHOT_CAPTURE_WARN_SECONDS', 5)),
        'leader_lock_seconds' => min(600, max(120, (int) env('NNTMUX_ORCHESTRATOR_LEADER_LOCK_SECONDS', 120))),
        'lock_store' => env('NNTMUX_ORCHESTRATOR_LOCK_STORE', 'redis'),
        'state_store' => env('NNTMUX_ORCHESTRATOR_STATE_STORE', 'redis'),
        // The snapshot's eligible-NZB figure. Every decision reads only > 0 /
        // === 0, so it is decided by an early-exit existence scan each cycle,
        // and the exact count (~200 queries over the 10k pending window) is
        // refreshed for the log and the metric at most every TTL seconds,
        // cached in state_store. false restores the exact count every cycle.
        'eligible_early_exit' => filter_var(env('NNTMUX_ORCHESTRATOR_ELIGIBLE_EARLY_EXIT', true), FILTER_VALIDATE_BOOL),
        'eligible_count_ttl_seconds' => max(1, (int) env('NNTMUX_ORCHESTRATOR_ELIGIBLE_COUNT_TTL_SECONDS', 120)),
        // Cache first (it10): a cached positive count is answered without the
        // existence probe while a positive probe younger than this backs it
        // (capped at the count TTL). A cached 0 is still re-probed every
        // cycle, and an underfilled nzb lane pass drops the marker so a
        // drained frontier is seen on the next cycle. 0 = probe every cycle.
        'eligible_positive_ttl_seconds' => max(0, (int) env('NNTMUX_ORCHESTRATOR_ELIGIBLE_POSITIVE_TTL_SECONDS', 60)),
        'auto_backfill' => filter_var(env('NNTMUX_ORCHESTRATOR_AUTO_BACKFILL', false), FILTER_VALIDATE_BOOL),
        'require_backfill_permit' => in_array(
            strtolower((string) env('NNTMUX_ORCHESTRATOR_REQUIRE_BACKFILL_PERMIT', 'false')),
            ['1', 'true', 'yes', 'on'],
            true,
        ),
        'auto_current_forward' => filter_var(env('NNTMUX_ORCHESTRATOR_AUTO_CURRENT_FORWARD', false), FILTER_VALIDATE_BOOL),
        'current_forward_refresh_enabled' => filter_var(env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_REFRESH_ENABLED', false), FILTER_VALIDATE_BOOL),
        'current_forward_refresh_sources' => (string) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_REFRESH_SOURCES', ''),
        'current_forward_ledger_issuance_enabled' => filter_var(env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_LEDGER_ISSUANCE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'current_forward_audit_max_age_seconds' => min(3600, max(600, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_AUDIT_MAX_AGE_SECONDS', 900))),
        'current_forward_provider_reserve' => $currentForwardProviderReserve,
        'current_forward_settlement_grace_seconds' => min(600, max(30, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_SETTLEMENT_GRACE_SECONDS', 120))),
        'current_forward_zero_output_grace_seconds' => min(1800, max(300, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_ZERO_OUTPUT_GRACE_SECONDS', 600))),
        'current_forward_incomplete_grace_seconds' => min(3600, max(600, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_INCOMPLETE_GRACE_SECONDS', 900))),
        'current_forward_continuation_enabled' => filter_var(env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_ENABLED', false), FILTER_VALIDATE_BOOL),
        'current_forward_terminal_max_retries' => min(1, max(0, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_TERMINAL_MAX_RETRIES', 1))),
        'current_forward_continuation_max_windows' => min(3, max(2, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_MAX_WINDOWS', 3))),
        'current_forward_continuation_max_parts' => min(30_000, max(10_000, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_MAX_PARTS', 30_000))),
        'current_forward_continuation_max_binaries' => min(1_500, max(1, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_MAX_BINARIES', 1_500))),
        'current_forward_continuation_max_collections' => min(300, max(1, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_MAX_COLLECTIONS', 300))),
        'current_forward_continuation_projected_binaries' => min(1_500, max(1, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_PROJECTED_BINARIES', 500))),
        'current_forward_continuation_projected_collections' => min(300, max(1, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_PROJECTED_COLLECTIONS', 100))),
        'current_forward_continuation_deadline_seconds' => min(7200, max(900, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_DEADLINE_SECONDS', 7200))),
        'current_forward_continuation_min_progress_parts' => min(1_000, max(100, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CONTINUATION_MIN_PROGRESS_PARTS', 100))),
        'permit_observation_seconds' => max(300, (int) env('NNTMUX_ORCHESTRATOR_PERMIT_OBSERVATION_SECONDS', 1200)),
        'permit_claim_grace_seconds' => max(120, (int) env('NNTMUX_ORCHESTRATOR_PERMIT_CLAIM_GRACE_SECONDS', 120)),
        'backfill_probe_groups' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'NNTMUX_ORCHESTRATOR_BACKFILL_PROBE_GROUPS',
                'alt.binaries.tv,alt.binaries.appletv.movies,alt.binaries.movies.dvd,alt.binaries.movies.xvid,alt.binaries.sounds.lossless.metal,alt.binaries.sounds.lossless,alt.binaries.dvd.classics,alt.binaries.dvd.criterion,alt.binaries.dvd-freak,alt.binaries.dvd-r,alt.binaries.dvd'
            ))
        ))),
        // Scheduled backfill windows (UTC "HH:MM-HH:MM", comma separated).
        // Inside a window the paused groups get no forward fetch, are not
        // counted as unfetched and are never the backfill target, and
        // collections_low (when > 0) replaces the collections low marks.
        // Must be set on the orchestrator and on the binaries worker alike.
        'backfill_window' => [
            'schedule' => (string) env('NNTMUX_BACKFILL_WINDOW_SCHEDULE', ''),
            'paused_groups' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('NNTMUX_BACKFILL_WINDOW_PAUSED_GROUPS', ''))
            ))),
            'collections_low' => max(0, (int) env('NNTMUX_BACKFILL_WINDOW_COLLECTIONS_LOW', 0)),
            // The open window pauses only when backfill can use it (a permit
            // in flight or a non-empty candidate pool outside the paused
            // groups); the orchestrator publishes that per cycle and the
            // binaries lane pauses only on a fresh signal. Blank or anything
            // but false/0/off/no means on; false = clock-only rollback.
            'require_target' => (static fn (mixed $value): bool => is_bool($value)
                ? $value
                : ! in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true))(env('NNTMUX_BACKFILL_WINDOW_REQUIRE_TARGET', true)),
            // Once on, hold the pause this long unless the pool is empty for
            // release_empty_cycles consecutive orchestrator cycles.
            'min_pause_seconds' => max(0, filter_var(env('NNTMUX_BACKFILL_WINDOW_MIN_PAUSE_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 600]])),
            'release_empty_cycles' => max(1, filter_var(env('NNTMUX_BACKFILL_WINDOW_RELEASE_EMPTY_CYCLES'), FILTER_VALIDATE_INT, ['options' => ['default' => 5]])),
            // Lifetime of the published pause signal; a stale signal means no
            // pause.
            'signal_ttl_seconds' => max(30, filter_var(env('NNTMUX_BACKFILL_WINDOW_SIGNAL_TTL_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 180]])),
        ],
        // Forward-only groups (comma separated, any case). They are never
        // counted as unfetched and never the backfill target, at any hour,
        // but their forward fetch is NOT paused. A group far behind the
        // server would otherwise hold current_groups false all day.
        'backfill_ignore_forward_groups' => array_values(array_filter(array_map(
            static fn (string $group): string => strtolower(trim($group)),
            explode(',', (string) env('NNTMUX_BACKFILL_IGNORE_FORWARD_GROUPS', ''))
        ))),
        // Per-article obfuscated groups (comma separated, any case) whose young
        // collections are purge-bound, not backlog. Pending collections in these
        // groups younger than in_flight_collection_minutes are left out of every
        // collection count the gates and pressure read. Set the minutes to
        // NNTMUX_HOPELESS_PURGE_AGE_MINUTES + 2 (one purge pass; equal to the
        // purge age, bursts crossing the boundary read as a collections
        // sawtooth). Either one empty or 0 disables it.
        'in_flight_collection_groups' => array_values(array_filter(array_map(
            static fn (string $group): string => strtolower(trim($group)),
            explode(',', (string) env('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_GROUPS', ''))
        ))),
        'in_flight_collection_minutes' => min(120, max(0, (int) env('NNTMUX_ORCHESTRATOR_IN_FLIGHT_COLLECTION_MINUTES', 0))),
        // Also take the in-flight pool out of the schedulable binaries figure
        // (one pending binary per in-flight collection). Blank or anything
        // but false/0/off/no means on; false is the no-image rollback.
        'in_flight_binaries_excluded' => (static fn (mixed $value): bool => is_bool($value)
            ? $value
            : ! in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true))(env('NNTMUX_ORCHESTRATOR_IN_FLIGHT_BINARIES_EXCLUDED', true)),
        // Admit backfill at neutral pressure when the target's safe quantity
        // (sized from its own learned growth) is at least one 10k task.
        // How far (articles) an active group may trail the server and still
        // count as current, for current_groups and backfill candidacy.
        'current_group_max_lag' => (int) env('NNTMUX_ORCHESTRATOR_CURRENT_GROUP_MAX_LAG', 10_000),
        'backfill_neutral_pressure_admission' => (bool) env('NNTMUX_ORCHESTRATOR_BACKFILL_NEUTRAL_PRESSURE_ADMISSION', false),
        'backfill_stop_cursors' => (string) env('NNTMUX_ORCHESTRATOR_BACKFILL_STOP_CURSORS', ''),
        'current_forward_windows' => (string) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_WINDOWS', ''),
        'current_forward_claim_timeout_seconds' => min(3600, max(300, (int) env('NNTMUX_ORCHESTRATOR_CURRENT_FORWARD_CLAIM_TIMEOUT_SECONDS', 900))),
        'backfill_yield_ttl_seconds' => max(3600, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_YIELD_TTL_SECONDS', 86400)),
        'backfill_cohort_postdate_tolerance_seconds' => min(86400, max(0, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_COHORT_POSTDATE_TOLERANCE_SECONDS', 3600))),
        'backfill_min_payload_bytes' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_MIN_PAYLOAD_BYTES', 104_857_600)),
        'backfill_tv_date_range_groups' => array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) env('NNTMUX_ORCHESTRATOR_BACKFILL_TV_DATE_RANGE_GROUPS', '')),
        )))),
        'backfill_tv_complete_series_groups' => array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) env('NNTMUX_ORCHESTRATOR_BACKFILL_TV_COMPLETE_SERIES_GROUPS', '')),
        )))),
        'backfill_tv_series_pack_groups' => array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) env('NNTMUX_ORCHESTRATOR_BACKFILL_TV_SERIES_PACK_GROUPS', '')),
        )))),
        'backfill_min_target_byte_share' => min(1.0, max(0.0, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_MIN_TARGET_BYTE_SHARE', 1.0))),
        'backfill_max_non_target_releases' => min(10, max(0, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_MAX_NON_TARGET_RELEASES', 0))),
        'backfill_max_non_target_bytes' => max(0, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_MAX_NON_TARGET_BYTES', 0)),
        'backfill_exploit_attempts_before_explore' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_EXPLOIT_ATTEMPTS_BEFORE_EXPLORE', 3)),
        'backfill_fair_share_newest_cursor' => filter_var(env('NNTMUX_ORCHESTRATOR_BACKFILL_FAIR_SHARE_NEWEST_CURSOR', false), FILTER_VALIDATE_BOOL),
        'backfill_fill_groups' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_FILL_GROUPS', 1)),
        'backfill_fill_threads' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_FILL_THREADS', 1)),
        'backfill_fill_quantity' => max(10000, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_FILL_QUANTITY', 10000)),
        'backfill_days_override' => env('NNTMUX_ORCHESTRATOR_BACKFILL_DAYS'),
        // Operator override: every worker timer at zero, backfill always
        // permitted, no admission or fail-safe gating. Defaults OFF and is not
        // reachable from the adaptive ladder -- see ControlProfile::FreeRun.
        'free_run' => filter_var(env('NNTMUX_ORCHESTRATOR_FREE_RUN', false), FILTER_VALIDATE_BOOL),
        // free_adaptive (pinned only): free_run, but the idle-lane backfill
        // permit waits an adaptive delay after the previous one finishes. See
        // FreeAdaptiveBackfillGovernor; an inconsistent set falls back to the
        // defaults as a whole (FreeAdaptiveConfig).
        'free_adaptive' => [
            'initial_delay_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_INITIAL_DELAY_SECONDS', 120),
            'min_delay_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_MIN_DELAY_SECONDS', 0),
            'max_delay_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_MAX_DELAY_SECONDS', 3600),
            'increase_factor' => (float) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_INCREASE_FACTOR', 1.5),
            'increase_step_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_INCREASE_STEP_SECONDS', 30),
            'decrease_factor' => (float) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_DECREASE_FACTOR', 0.8),
            'snap_to_min_below_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_SNAP_TO_MIN_BELOW_SECONDS', 10),
            'grow_threshold' => (float) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_GROW_THRESHOLD', 1.0),
            'shrink_threshold' => (float) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_SHRINK_THRESHOLD', 0.9),
            'horizon_minutes' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_HORIZON_MINUTES', 10),
            'min_samples' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_MIN_SAMPLES', 3),
            'settle_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_SETTLE_SECONDS', 300),
            'stale_seconds' => (int) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_STALE_SECONDS', 180),
            'stages' => (string) env('NNTMUX_ORCHESTRATOR_FREE_ADAPTIVE_STAGES', 'parts,binaries,collections'),
        ],
        'free_run_nzb_batch_size' => max(1, (int) env('NNTMUX_ORCHESTRATOR_FREE_RUN_NZB_BATCH_SIZE', 100)),
        'backfill_context_max_chain_windows' => min(4, max(2, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_CONTEXT_MAX_CHAIN_WINDOWS', 3))),
        'backfill_aggressive_explore_below_yield' => max(0.0, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_AGGRESSIVE_EXPLORE_BELOW_YIELD', 0.0)),
        'backfill_scale_min_yield' => max(0.0, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_SCALE_MIN_YIELD', 1.0)),
        'backfill_scale_min_attempts' => max(2, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_SCALE_MIN_ATTEMPTS', 2)),
        'backfill_target_nzbs_per_permit' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_TARGET_NZBS_PER_PERMIT', 60)),
        'backfill_zero_output_grace_seconds' => min(1200, max(300, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_ZERO_OUTPUT_GRACE_SECONDS', 300))),
        'backfill_incomplete_release_grace_seconds' => min(1200, max(600, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_INCOMPLETE_RELEASE_GRACE_SECONDS', 600))),
        'backfill_productive_settlement_grace_seconds' => min(300, max(30, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_PRODUCTIVE_SETTLEMENT_GRACE_SECONDS', 120))),
        'backfill_delayed_attribution_seconds' => min(21_600, max(300, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_DELAYED_ATTRIBUTION_SECONDS', 9_000))),
        // Let another group take a backfill permit while earlier permits are
        // still waiting for their delayed attribution. Each attribution is
        // scoped to its own group and cursor range, so they do not mix. Off,
        // any pending attribution blocks every other group.
        'backfill_parallel_attribution' => (bool) env('NNTMUX_ORCHESTRATOR_BACKFILL_PARALLEL_ATTRIBUTION', false),
        // Longest a delayed attribution may stay pending, counted from its
        // first queueing and including chain extensions. Once reached it is
        // settled on the output so far, without waiting for its cohort to
        // drain or for pressure, database waits and eligible NZBs to clear.
        // 0 disables the cap.
        'backfill_delayed_attribution_max_hold_seconds' => min(86_400, max(0, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_DELAYED_ATTRIBUTION_MAX_HOLD_SECONDS', 0))),
        'backfill_max_quantity' => max(10000, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_MAX_QUANTITY', 200000)),
        'backfill_headroom_fraction' => min(0.5, max(0.01, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_HEADROOM_FRACTION', 0.10))),
        'backfill_growth_per_10k' => [
            'parts' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_PARTS_PER_10K', 10000)),
            'binaries' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_BINARIES_PER_10K', 500)),
            'collections' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_COLLECTIONS_PER_10K', 100)),
            'releases' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_RELEASES_PER_10K', 100)),
            'nzbs' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_NZBS_PER_10K', 100)),
        ],
        'backfill_growth_learning_min_samples' => max(12, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_GROWTH_LEARNING_MIN_SAMPLES', 12)),
        'backfill_growth_learning_safety_multiplier' => min(4.0, max(1.25, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_GROWTH_LEARNING_SAFETY_MULTIPLIER', 2.0))),
        'backfill_growth_learning_prior_floor_fraction' => min(1.0, max(0.10, (float) env('NNTMUX_ORCHESTRATOR_BACKFILL_GROWTH_LEARNING_PRIOR_FLOOR_FRACTION', 0.25))),
        'backfill_growth_learning_latest_sample_seconds' => min(86400, max(300, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_GROWTH_LEARNING_LATEST_SAMPLE_SECONDS', 7200))),
        'backfill_target_lock_retry_seconds' => min(86400, max(300, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_TARGET_LOCK_RETRY_SECONDS', 21600))),
        // Articles left untouched above the provider's own low-water mark on an
        // orchestrator-managed permit. This used to be a hardcoded 10k in the
        // planner, the permit gate, the observation and the backfill lane, and
        // it stranded every group that walked down to provider_first + 10000:
        // the candidate query wanted more than 10k remaining, the selector
        // wanted 20k, and the permit quantity was floored to 0. Twelve groups
        // sat there with frozen 2008-2025 cursor dates. 0 lets a group finish
        // on its provider floor; raise it only to re-create that reserve, and
        // never above the lane's own `safe_backfill_min_articles` floor.
        'backfill_provider_reserve_articles' => max(0, (int) env('NNTMUX_ORCHESTRATOR_BACKFILL_PROVIDER_RESERVE_ARTICLES', 0)),
        'prometheus_url' => env('NNTMUX_ORCHESTRATOR_PROMETHEUS_URL', 'http://monitoring-kube-prometheus-prometheus.monitoring.svc.cluster.local:9090'),
        'prometheus_retry_attempts' => min(5, max(1, (int) env('NNTMUX_ORCHESTRATOR_PROMETHEUS_RETRY_ATTEMPTS', 3))),
        'prometheus_sample_max_age_seconds' => min(600, max(30, (int) env('NNTMUX_ORCHESTRATOR_PROMETHEUS_SAMPLE_MAX_AGE_SECONDS', 120))),
        // A failed Prometheus fetch reuses the last fresh safety sample for this
        // long before falling to fail_safe. 0 disables the hold.
        'safety_sample_hold_seconds' => min(600, max(0, (int) env('NNTMUX_ORCHESTRATOR_SAFETY_SAMPLE_HOLD_SECONDS', 120))),
        'snapshot_max_age_seconds' => min(600, max(60, (int) env('NNTMUX_ORCHESTRATOR_SNAPSHOT_MAX_AGE_SECONDS', 180))),
        'qualified_supply_starvation_enabled' => filter_var(env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_STARVATION_ENABLED', false), FILTER_VALIDATE_BOOL),
        'qualified_supply_starvation_dwell_seconds' => min(7200, max(300, (int) env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_STARVATION_DWELL_SECONDS', 900))),
        'qualified_supply_recovery_samples' => min(10, max(1, (int) env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_RECOVERY_SAMPLES', 2))),
        'qualified_supply_growth_min_per_minute' => max(0.0, (float) env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_GROWTH_MIN_PER_MINUTE', 1.0)),
        // Cold-start probe permit: when supply is starved but every other health
        // gate is green (not high pressure, low pressure, admission safe, no
        // locks, gates passed, no in-flight transition), grant ONE bounded
        // backfill permit per cooldown window to seed qualified output and break
        // the self-referential starvation deadlock. 0 disables the cold-start.
        'qualified_supply_cold_start_cooldown_seconds' => max(0, (int) env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_COLD_START_COOLDOWN_SECONDS', 900)),
        // Consecutive ineffective backfill permits before a target group is
        // locked. A cold/incomplete backlog needs several passes per group to
        // complete collections before any release is attributed, so the old
        // hard limit of 2 locked every group prematurely. Default raised to 6.
        'ineffective_backfill_limit' => min(50, max(1, (int) env('NNTMUX_ORCHESTRATOR_INEFFECTIVE_BACKFILL_LIMIT', 6))),
        'qualified_supply_binaries_sleep_seconds' => min(1800, max(60, (int) env('NNTMUX_ORCHESTRATOR_QUALIFIED_SUPPLY_BINARIES_SLEEP_SECONDS', 300))),
        // Header-ingestion sleep per input-pressure tier in the adaptive
        // profiles: guard at >= 0.85 of a high watermark, throttle at >= 0.70,
        // steady at >= 0.30. Lower tiers are clamped to the tier above.
        'adaptive_binaries_sleep_seconds' => [
            'guard' => min(1800, max(5, (int) env('NNTMUX_ORCHESTRATOR_ADAPTIVE_BINARIES_GUARD_SLEEP_SECONDS', 160))),
            'throttle' => min(1800, max(5, (int) env('NNTMUX_ORCHESTRATOR_ADAPTIVE_BINARIES_THROTTLE_SLEEP_SECONDS', 60))),
            'steady' => min(1800, max(5, (int) env('NNTMUX_ORCHESTRATOR_ADAPTIVE_BINARIES_STEADY_SLEEP_SECONDS', 40))),
        ],
        // NZB poll interval when no NZB is eligible; with eligible NZBs the
        // adaptive profiles always poll every 20s.
        'adaptive_nzb_idle_sleep_seconds' => min(600, max(5, (int) env('NNTMUX_ORCHESTRATOR_ADAPTIVE_NZB_IDLE_SLEEP_SECONDS', 60))),
        'database_memory_limit_bytes' => (int) env('NNTMUX_ORCHESTRATOR_DB_MEMORY_LIMIT_BYTES', 4456448000),
        'database_cpu_limit_cores' => (float) env('NNTMUX_ORCHESTRATOR_DB_CPU_LIMIT_CORES', 3),
        'database_row_lock_window_seconds' => min(600, max(60, (int) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_WINDOW_SECONDS', 120))),
        'database_row_lock_admission_block_rate' => min(1000.0, max(0.1, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_ADMISSION_BLOCK_RATE', 4.0))),
        'database_row_lock_admission_reopen_rate' => min(1000.0, max(0.0, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_ADMISSION_REOPEN_RATE', 3.0))),
        'database_row_lock_hard_rate' => min(2000.0, max(0.1, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_HARD_RATE', 6.0))),
        'database_row_lock_burst_waits' => min(10_000, max(1, (int) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_BURST_WAITS', 12))),
        'database_row_lock_burst_seconds' => min(120, max(10, (int) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_BURST_SECONDS', 60))),
        'database_row_lock_instant_hard_rate' => min(600.0, max(1.0, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_INSTANT_HARD_RATE', 30.0))),
        // What the row-lock fail-safe triggers measure. 'count' (default):
        // waits per minute, as before. 'time': seconds spent waiting per
        // second (Innodb_row_lock_time), so thousands of 6-10 ms FK waits
        // no longer read as a lock storm while a real convoy (0.6 s/s over
        // 15 min on 2026-11-26) still does. Admission block/reopen keep
        // reading the count either way.
        'database_row_lock_signal' => env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_SIGNAL', 'count') === 'time' ? 'time' : 'count',
        // 'time' signal: instant and window hard loads (seconds waited per
        // second) and the soft burst (seconds waited within burst_seconds).
        'database_row_lock_time_instant_hard_load' => min(64.0, max(0.05, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_TIME_INSTANT_HARD_LOAD', 1.0))),
        'database_row_lock_time_window_hard_load' => min(64.0, max(0.05, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_TIME_WINDOW_HARD_LOAD', 0.5))),
        'database_row_lock_time_burst_seconds' => min(3600.0, max(1.0, (float) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_TIME_BURST_SECONDS', 30.0))),
        'database_row_lock_hard_cooldown_seconds' => min(3600, max(60, (int) env('NNTMUX_ORCHESTRATOR_DB_ROW_LOCK_HARD_COOLDOWN_SECONDS', 600))),
        // New InnoDB deadlocks since the previous sample that count as a hard
        // breach. 1 keeps the historical any-deadlock behaviour.
        'database_deadlock_hard_count' => min(1000, max(1, (int) env('NNTMUX_ORCHESTRATOR_DB_DEADLOCK_HARD_COUNT', 1))),
        // Consecutive snapshots a deadlock-delta or row-lock-burst breach must
        // hold before it publishes fail_safe (it blocks backfill admission at
        // once either way). Current-wait and row-lock rate breaches, and the
        // memory/CPU/storage gates, stay immediate. 1 = previous behaviour.
        // Trailing window nntmux_orchestrator_release_yield_per_minute is
        // measured over. Releases land in batches, so a one-cycle delta read
        // 0 on most samples.
        'release_yield_window_seconds' => min(3600, max(60, (int) filter_var(env('NNTMUX_ORCHESTRATOR_RELEASE_YIELD_WINDOW_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 600]]))),
        'database_soft_breach_consecutive' => min(10, max(1, (int) filter_var(env('NNTMUX_ORCHESTRATOR_DB_SOFT_BREACH_CONSECUTIVE'), FILTER_VALIDATE_INT, ['options' => ['default' => 2]]))),
        'database_current_wait_hard_seconds' => min(300, max(15, (int) env('NNTMUX_ORCHESTRATOR_DB_CURRENT_WAIT_HARD_SECONDS', 30))),
        'database_profile_stable_seconds' => min(600, max(30, (int) env('NNTMUX_ORCHESTRATOR_DB_PROFILE_STABLE_SECONDS', 120))),
        // it10 snapshot rewrite: the inactive-group branch driven from the
        // distinct group ids in collections, and collections_backlog folded
        // into the sc pass. Same numbers; false restores the previous form.
        'snapshot_v2' => filter_var(env('NNTMUX_ORCHESTRATOR_SNAPSHOT_V2', true), FILTER_VALIDATE_BOOL),
        // it13: with no body-recovery criteria, take the ordinary oldest
        // collection age from the pipeline statement's sc pass instead of a
        // second scan of the same rows. false restores the standalone query.
        'reuse_oldest_collection_age' => filter_var(env('NNTMUX_ORCHESTRATOR_REUSE_OLDEST_COLLECTION_AGE', true), FILTER_VALIDATE_BOOL),
        // Form of the snapshot's oldest_binary_age term: 'walk' (ordered range
        // walk, ~3 ms) or 'legacy' (v317 single-pass MIN join, ~2 s). Blank or
        // anything else means walk. legacy is the no-image rollback.
        'oldest_binary_age_mode' => strtolower(trim((string) env('NNTMUX_ORCHESTRATOR_OLDEST_BINARY_AGE_MODE', 'walk'))) === 'legacy' ? 'legacy' : 'walk',
        'pressure_projection_horizon_minutes' => max(1, (int) env('NNTMUX_ORCHESTRATOR_PRESSURE_HORIZON_MINUTES', 120)),
        // The adaptive binaries timer projects backlog growth with a SLOW
        // per-cycle EWMA kept beside the fast (alpha 0.3) one, over its own
        // horizon. The fast EWMA has a ~1 min time constant: a single binaries
        // or backfill run's insert burst x 120 min projected a breach on 46% of
        // fill cycles and held header ingest at the guard timer (replay of 6 h
        // of live decisions: mean planned sleep 95 s; alpha 0.05 over 60 min:
        // 45 s; over 30 min: 32 s). Only the header timer reads these two keys;
        // backfill admission (PipelinePressureClassifier) keeps
        // pressure_projection_horizon_minutes. Since projection_mode below
        // defaults to delta, the slow EWMA is only the projection_mode=ewma
        // rollback; alpha 0.3 + horizon 120 there restores the pre-#104
        // header timer exactly.
        'projection_ewma_alpha' => min(1.0, max(0.001, (float) filter_var(env('NNTMUX_ORCHESTRATOR_PROJECTION_EWMA_ALPHA'), FILTER_VALIDATE_FLOAT, ['options' => ['default' => 0.05]]))),
        // Growth every pressure signal (the adaptive header timer AND the
        // global high/low classifier) projects with. 'delta' (default): the
        // level change from the newest snapshot at least
        // projection_window_minutes old, blind to the 1-3 min ingest bursts
        // both EWMAs passed through (v319: header timer at 160 s on 49% of
        // cycles, pressure=high on 79%, while the real backlog was flat).
        // 'ewma' restores the previous behaviour exactly (slow EWMA above for
        // the header timer, fast EWMA for the classifier). Blank or anything
        // else means delta.
        'projection_mode' => strtolower(trim((string) env('NNTMUX_ORCHESTRATOR_PROJECTION_MODE', 'delta'))) === 'ewma' ? 'ewma' : 'delta',
        'projection_window_minutes' => min(240, max(1, (int) filter_var(env('NNTMUX_ORCHESTRATOR_PROJECTION_WINDOW_MINUTES'), FILTER_VALIDATE_INT, ['options' => ['default' => 15]]))),
        'adaptive_projection_horizon_minutes' => min(1440, max(1, (int) filter_var(env('NNTMUX_ORCHESTRATOR_ADAPTIVE_PROJECTION_HORIZON_MINUTES'), FILTER_VALIDATE_INT, ['options' => ['default' => 60]]))),
        'body_recovery_source_regex_ids' => array_values(array_map(
            'intval',
            array_filter(array_map('trim', explode(',', (string) env('NNTMUX_ORCHESTRATOR_BODY_RECOVERY_SOURCE_REGEX_IDS', '-20'))), static fn (string $value): bool => $value !== '')
        )),
        'body_recovery_source_groups' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NNTMUX_ORCHESTRATOR_BODY_RECOVERY_SOURCE_GROUPS', 'alt.binaries.lossless'))
        ))),
        'body_recovery_source_max_current_parts' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BODY_RECOVERY_SOURCE_MAX_CURRENT_PARTS', 2)),
        'body_recovery_source_min_total_parts' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BODY_RECOVERY_SOURCE_MIN_TOTAL_PARTS', 10)),
        'body_recovery_source_cutoff_hours' => max(1, (int) env('NNTMUX_ORCHESTRATOR_BODY_RECOVERY_SOURCE_CUTOFF_HOURS', 2)),
        'storage_floor_bytes' => (int) env('NNTMUX_ORCHESTRATOR_STORAGE_FLOOR_BYTES', 18500000000),
        'high_watermarks' => [
            'parts' => (int) env('NNTMUX_ORCHESTRATOR_PARTS_HIGH', 300000000),
            'binaries' => (int) env('NNTMUX_ORCHESTRATOR_BINARIES_HIGH', 1000000),
            'collections' => (int) env('NNTMUX_ORCHESTRATOR_COLLECTIONS_HIGH', 20000),
            'collections_total' => (int) env('NNTMUX_ORCHESTRATOR_COLLECTIONS_TOTAL_HIGH', 80000),
            'recovery_sources' => (int) env('NNTMUX_ORCHESTRATOR_RECOVERY_SOURCES_HIGH', 60000),
            'releases' => (int) env('NNTMUX_ORCHESTRATOR_RELEASES_HIGH', 20000),
            'nzbs' => (int) env('NNTMUX_ORCHESTRATOR_NZBS_HIGH', 12000),
        ],
        'low_watermarks' => [
            'collections_total' => (int) env('NNTMUX_ORCHESTRATOR_COLLECTIONS_TOTAL_LOW', 48000),
            'recovery_sources' => (int) env('NNTMUX_ORCHESTRATOR_RECOVERY_SOURCES_LOW', 36000),
        ],
        'age_slo_seconds' => [
            'binaries' => (int) env('NNTMUX_ORCHESTRATOR_BINARIES_AGE_SLO', 172800),
            'collections' => (int) env('NNTMUX_ORCHESTRATOR_COLLECTIONS_AGE_SLO', 172800),
            'releases' => (int) env('NNTMUX_ORCHESTRATOR_RELEASES_AGE_SLO', 86400),
            'nzbs' => (int) env('NNTMUX_ORCHESTRATOR_NZBS_AGE_SLO', 86400),
        ],
        'promql' => [
            'storage_available' => env('NNTMUX_ORCHESTRATOR_STORAGE_PROMQL', 'kubelet_volume_stats_available_bytes{namespace="media",persistentvolumeclaim="data-nntmux-mariadb-0"}'),
            'database_memory' => env('NNTMUX_ORCHESTRATOR_DB_MEMORY_PROMQL', 'container_memory_working_set_bytes{namespace="media",pod="nntmux-mariadb-0",container!="",container!="POD"}'),
            'database_cpu' => env('NNTMUX_ORCHESTRATOR_DB_CPU_PROMQL', 'sum(rate(container_cpu_usage_seconds_total{namespace="media",pod="nntmux-mariadb-0",container!="",container!="POD"}[5m]))'),
        ],
        'promql_freshness' => [
            'storage_available' => env('NNTMUX_ORCHESTRATOR_STORAGE_FRESHNESS_PROMQL', 'max(timestamp(kubelet_volume_stats_available_bytes{namespace="media",persistentvolumeclaim="data-nntmux-mariadb-0"}))'),
            'database_memory' => env('NNTMUX_ORCHESTRATOR_DB_MEMORY_FRESHNESS_PROMQL', 'max(timestamp(container_memory_working_set_bytes{namespace="media",pod="nntmux-mariadb-0",container!="",container!="POD"}))'),
            'database_cpu' => env('NNTMUX_ORCHESTRATOR_DB_CPU_FRESHNESS_PROMQL', 'max(timestamp(container_cpu_usage_seconds_total{namespace="media",pod="nntmux-mariadb-0",container!="",container!="POD"}))'),
        ],
    ],
    'distributed_lock_seconds' => (int) env('NNTMUX_DISTRIBUTED_LOCK_SECONDS', 900),
    'distributed_current_forward_max_run_seconds' => min(600, max(60, (int) env('NNTMUX_DISTRIBUTED_CURRENT_FORWARD_MAX_RUN_SECONDS', 600))),
    'distributed_long_lock_seconds' => (int) env('NNTMUX_DISTRIBUTED_LONG_LOCK_SECONDS', 3600),
    'distributed_lock_store' => env('NNTMUX_DISTRIBUTED_LOCK_STORE', 'redis'),
    // How long a group's in-flight and failed article ranges are remembered,
    // in seconds. A cycle fans ~20 get_range children over one window and each
    // advances usenet_groups.last_record with a monotonic max, so without this
    // a child that succeeded further along carries the cursor past a range
    // another child never read -- stored nowhere, queued for repair nowhere.
    // 0 disables the guard entirely and restores that behaviour.
    'binaries_article_range_floor_seconds' => max(0, (int) env('NNTMUX_BINARIES_ARTICLE_RANGE_FLOOR_SECONDS', 0)),

    // Start a cycle's get_range windows a stride apart (0, 3, 6, ...) instead
    // of side by side, so concurrent children rarely share a binary. Needs the
    // range floor above, which queues every window before dispatch.
    'binaries_interleave_ranges' => (bool) env('NNTMUX_BINARIES_INTERLEAVE_RANGES', true),
    // Failed fetches of the SAME range before it is written off, reported as
    // nntmux_worker_items_total{worker="binaries",item="article_range",result="written_off"}
    // and logged by article number. Bounded on purpose: a range that can never
    // be fetched must not wedge the group behind it forever.
    'binaries_article_range_max_attempts' => max(1, (int) env('NNTMUX_BINARIES_ARTICLE_RANGE_MAX_ATTEMPTS', 3)),
    // Seconds a child waits for a group's range lock before giving up. A lost
    // claim leaves its range unprotected, so it is reported as
    // nntmux_worker_items_total{worker="binaries",item="article_range",result="lock_timeout"}
    // and logged rather than dropped silently.
    'binaries_article_range_lock_wait_seconds' => max(1, (int) env('NNTMUX_BINARIES_ARTICLE_RANGE_LOCK_WAIT_SECONDS', 5)),
    // Run every small group's header update (the update_group_headers
    // entries of a safe-binaries cycle) in ONE artisan child instead of one
    // child per group. ~20 small groups x ~0.3 CPU-s of artisan boot each
    // was ~0.1 core of pure boot. Blank or anything but false/0/off/no means
    // on; false restores one child per group.
    'binaries_small_groups_batched' => (static fn (mixed $value): bool => is_bool($value)
        ? $value
        : ! in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true))(env('NNTMUX_BINARIES_SMALL_GROUPS_BATCHED', true)),
    // Seconds the batched child may spend before it leaves the remaining
    // small groups for the next cycle (logged), so one slow group cannot
    // stretch the cycle. 0 = no limit. Blank => 45.
    'binaries_small_groups_batch_budget_seconds' => max(0, filter_var(env('NNTMUX_BINARIES_SMALL_GROUPS_BATCH_BUDGET_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 45]])),
    // Seconds a tmux monitor statistics snapshot may be reused from the shared
    // cache. Every distributed worker that gates on release/collection counts
    // recomputes the same ~20 statements on its own schedule, so one pod's
    // snapshot answers for all of them. 0 disables sharing and each process
    // computes its own, as before.
    'distributed_statistics_cache_seconds' => max(0, (int) env('NNTMUX_DISTRIBUTED_STATISTICS_CACHE_SECONDS', 20)),
    // Seconds a rendered Prometheus exposition may be served again before the
    // exporter recomputes it. The scrape interval is 30 s and a full render is
    // ~7% of MariaDB's busy time on its own, growing with the backlog, so the
    // default reuses each body for two scrapes. These are dashboard and alert
    // gauges, not gate inputs; render() publishes
    // nntmux_metric_cache_age_seconds so a reused body is never mistaken for a
    // fresh one. 0 recomputes on every scrape, as before.
    'metrics_render_cache_seconds' => max(0, (int) env('NNTMUX_METRICS_RENDER_CACHE_SECONDS', 60)),
    // Seconds the exporter reuses slow-moving, expensive gauges (the srrdb
    // predb_crcs counters: ~2.5 s of MariaDB per computation) independently of
    // the render cache above. Blank env => default; 0 recomputes them on every
    // render, as before.
    'metrics_slow_gauge_cache_seconds' => filter_var(env('NNTMUX_METRICS_SLOW_GAUGE_CACHE_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 900, 'min_range' => 0]]),
    'allow_large_cbp_fk_restore' => (bool) env('NNTMUX_ALLOW_LARGE_CBP_FK_RESTORE', false),
    'purge_inactive_users' => env('PURGE_INACTIVE_USERS', false),
    'purge_inactive_users_days' => env('PURGE_INACTIVE_USERS_DAYS', 180),
    'mysql_search_fallback' => env('MYSQL_SEARCH_FALLBACK', false), // Disable MySQL LIKE fallback when Manticore/Elasticsearch return no results

    /*
    |--------------------------------------------------------------------------
    | Release dedupe (import-time)
    |--------------------------------------------------------------------------
    |
    | Size tolerance for matching an existing release when deduping imports
    | (collections / NZB). Default 0.05 = ±5% on total bytes (par2/RAR drift).
    |
    */
    'release_dedupe_size_tolerance' => (float) env('RELEASE_DEDUPE_SIZE_TOLERANCE', 0.05),
    'btcpay_webhook_secret' => env('BTCPAY_SECRET'),
    'tmp_unrar_path' => env('TEMP_UNRAR_PATH', storage_path('tmp/unrar/')),
    'tmp_unzip_path' => env('TEMP_UNZIP_PATH', storage_path('tmp/unzip/')),
    'nzb_import_folder' => env('NZB_IMPORT_FOLDER'),
    'nzb_upload_folder' => env('NZB_UPLOAD_FOLDER'),
    'redis_fast_degrade' => (bool) env('REDIS_FAST_DEGRADE', true),
    'redis_tcp_check_seconds' => (float) env('REDIS_TCP_CHECK_SECONDS', 0.2),
    'body_preamble_deobfuscate_groups' => env('NNTMUX_BODY_PREAMBLE_DEOBFUSCATE_GROUPS', ''),
    'obfuscated_brace_token_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_OBFUSCATED_BRACE_TOKEN_GROUPS', '')),
    )))),
    // Groups for which HeaderStorageService reports how many headers were keyed
    // on a PART count mistaken for a file count. Reporting only -- it does not
    // change ingest. Sizing data for the keying change; see
    // docs/design/2026-08-04-ingest-collection-keying.md.
    'ingest_partcount_key_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_INGEST_PARTCOUNT_KEY_GROUPS', '')),
    )))),
    // Groups where ingest ACTS on that classification: a part counter that
    // leaked in through extractFileNumberAndTotal()'s raw-subject fallback is
    // kept out of the collection key and out of collections.totalfiles, and the
    // binary ordinal is allocated densely per collection instead.
    // See docs/design/2026-08-04-ingest-collection-keying.md.
    //
    // This is a separate key from ingest_partcount_key_groups on purpose. That
    // one gates a log line and is already deployed fleet-wide as `all`; this one
    // gates WRITES. Empty (= off) by default, and there is deliberately NO `all`
    // sentinel -- the rollout is group by group, starting with
    // alt.binaries.cinemageddon.
    'ingest_collection_keying_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_INGEST_COLLECTION_KEYING_GROUPS', '')),
    )))),

    // Per-article-obfuscated junk filter in HeaderParser (PerArticleObfuscationDetector):
    // off | shadow (count + one log line per batch, drop nothing) | enforce (drop
    // like a blacklisted header).
    // HeaderParser maps blank or unknown values to shadow.
    'ingest_junk_filter_mode' => strtolower(trim((string) env('NNTMUX_INGEST_JUNK_FILTER_MODE', 'shadow'))),
    // Singleton names one (poster, [k/N], total parts) group needs before it is flagged.
    'ingest_junk_filter_min_names' => filter_var(env('NNTMUX_INGEST_JUNK_FILTER_MIN_NAMES'), FILTER_VALIDATE_INT, ['options' => ['default' => 5, 'min_range' => 2]]),
    // Comma list of groups where mode=enforce really drops; every other group
    // stays shadow (count + log, keep). Blank or unset => alt.binaries.boneless.
    // These names are also the only `group` labels of
    // nntmux_ingest_junk_filtered_total (everything else is group="other").
    'ingest_junk_filter_enforce_groups' => array_values(array_unique(array_filter(array_map(
        static fn (string $group): string => strtolower(trim($group)),
        explode(',', trim((string) env('NNTMUX_INGEST_JUNK_FILTER_ENFORCE_GROUPS')) ?: 'alt.binaries.boneless'),
    )))),
    // Shape rules (JunkShapeDetector: sha1_subject, rotating_slot) have their
    // own mode so they can shadow while the poster_slot rule above enforces:
    // off | shadow | enforce, blank or unknown => shadow. Enforce uses the same
    // group allowlist. Counted as nntmux_ingest_junk_filtered_total{rule=...}.
    'ingest_junk_filter_shapes_mode' => strtolower(trim((string) env('NNTMUX_INGEST_JUNK_FILTER_SHAPES_MODE', 'shadow'))),
    // Singleton names a shape key needs before it is flagged (floor 2) ...
    'ingest_junk_filter_shapes_min_names' => filter_var(env('NNTMUX_INGEST_JUNK_FILTER_SHAPES_MIN_NAMES'), FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 2]]),
    // ... and the share of the key's articles they must be (clamped 0.5..1).
    'ingest_junk_filter_shapes_min_singleton_ratio' => filter_var(env('NNTMUX_INGEST_JUNK_FILTER_SHAPES_MIN_SINGLETON_RATIO'), FILTER_VALIDATE_FLOAT, ['options' => ['default' => 0.9, 'min_range' => 0.5, 'max_range' => 1.0]]),
    // Shape rule invalid_poster_bigset (a.b.multimedia.aviation flood: random
    // token subject, `<16hex> <32hex@invalid.invalid>` poster, big part total)
    // has its own mode so it shadows even where the shape rules enforce:
    // off | shadow | enforce, blank or unknown => shadow; same group allowlist,
    // same min names / ratio as the shape rules.
    'ingest_junk_filter_invalid_poster_mode' => strtolower(trim((string) env('NNTMUX_INGEST_JUNK_FILTER_INVALID_POSTER_MODE', 'shadow'))),
    // Smallest yEnc part total the rule looks at (floor 2). Prod posts: 39-7490.
    'ingest_junk_filter_invalid_poster_min_parts' => filter_var(env('NNTMUX_INGEST_JUNK_FILTER_INVALID_POSTER_MIN_PARTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 100, 'min_range' => 2]]),

    // Pre-release shape gate (ReleaseShapeGate, in filterReadyCollectionIds):
    // single-file `[001/001] "<16hex>.bin" yEnc` collections from a
    // `<12hex>@<12hex>.invalid` poster, under max_bytes, in an allowlisted group.
    // off | shadow (count + one log line per pass, keep) | enforce (reject via
    // the existing bounded-filter delete). Blank or unknown => shadow.
    'release_shape_gate_mode' => strtolower(trim((string) env('NNTMUX_RELEASE_SHAPE_GATE_MODE', 'shadow'))),
    // Comma list of groups the gate applies to. Blank or unset =>
    // alt.binaries.boneless. These names are also the only `group` labels of
    // nntmux_release_shape_gate_total (everything else is group="other").
    'release_shape_gate_groups' => array_values(array_unique(array_filter(array_map(
        static fn (string $group): string => strtolower(trim($group)),
        explode(',', trim((string) env('NNTMUX_RELEASE_SHAPE_GATE_GROUPS')) ?: 'alt.binaries.boneless'),
    )))),
    // Collections at or above this size never match (bytes, floor 1).
    'release_shape_gate_max_bytes' => filter_var(env('NNTMUX_RELEASE_SHAPE_GATE_MAX_BYTES'), FILTER_VALIDATE_INT, ['options' => ['default' => 1048576, 'min_range' => 1]]),

    // Second, independent ReleaseShapeGate rule `poster_rar` (audit it9):
    // archive-subject collections from the poster classes in
    // ReleaseShapeGate::POSTER_CLASS_PATTERNS, any size or file count.
    // off | shadow (count + one log line with a bounded sample, keep) |
    // enforce (reject via the existing bounded-filter delete). Blank or
    // unknown => shadow. Counted as rule="poster_rar".
    'release_poster_gate_mode' => strtolower(trim((string) env('NNTMUX_RELEASE_POSTER_GATE_MODE', 'shadow'))),
    // Comma list of groups the poster rule applies to. Blank or unset =>
    // alt.binaries.boneless. Also its only `group` labels (else "other").
    'release_poster_gate_groups' => array_values(array_unique(array_filter(array_map(
        static fn (string $group): string => strtolower(trim($group)),
        explode(',', trim((string) env('NNTMUX_RELEASE_POSTER_GATE_GROUPS')) ?: 'alt.binaries.boneless'),
    )))),
    // Comma list of active poster classes (A, B, C; case-insensitive).
    // Blank or unset => all three. Unknown tokens are ignored, so a value
    // with no known class (e.g. "none") disables every class.
    'release_poster_gate_classes' => array_values(array_unique(array_filter(array_map(
        static fn (string $class): string => strtoupper(trim($class)),
        explode(',', trim((string) env('NNTMUX_RELEASE_POSTER_GATE_CLASSES')) ?: 'A,B,C'),
    )))),

    // Post-commit binaries part recount (BinaryHandler::syncPartCounts). Rows
    // another transaction holds are deferred (DeferredPartRecounts), retried
    // wait-free on later recounts, and only force-updated with a blocking
    // statement once deferred this long, under a short lock wait timeout.
    'ingest_recount_defer_max_seconds' => filter_var(env('NNTMUX_BINARIES_RECOUNT_DEFER_MAX_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 300, 'min_range' => 0]]),
    'ingest_recount_force_lock_wait_seconds' => filter_var(env('NNTMUX_BINARIES_RECOUNT_FORCE_LOCK_WAIT_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 3, 'min_range' => 1, 'max_range' => 50]]),
    // Pre-insert binary lookup by (collections_id, filenumber) only for rows
    // the hash lookup did not resolve (BinaryHandler, it13). false restores
    // the lookup of every row.
    'binaries_filenumber_lookup_unresolved_only' => filter_var(env('NNTMUX_BINARIES_FILENUMBER_LOOKUP_UNRESOLVED_ONLY', true), FILTER_VALIDATE_BOOL),
    // MariaDB/MySQL: the bulk binaries INSERT ... ON DUPLICATE KEY UPDATE
    // returns each row's id (INSERT ... RETURNING, MariaDB 10.5+), so the
    // post-insert file-number SELECT is skipped (BinaryHandler, it14). false
    // restores the post-insert SELECT.
    'binaries_insert_returning' => filter_var(env('NNTMUX_BINARIES_INSERT_RETURNING', true), FILTER_VALIDATE_BOOL),
    // free_run it8: binaries id lookups as one (collections_id, col) row IN per
    // 500 values instead of a UNION ALL of per-collection SELECTs. false rolls back.
    'binaries_lookup_row_in' => filter_var(env('NNTMUX_BINARIES_LOOKUP_ROW_IN', true), FILTER_VALIDATE_BOOL),
    // Ids per wait-free recount transaction: bounds how long parts inserts of
    // other chunks can wait on the rows it holds.
    'ingest_recount_batch_size' => filter_var(env('NNTMUX_BINARIES_RECOUNT_BATCH_SIZE'), FILTER_VALIDATE_INT, ['options' => ['default' => 200, 'min_range' => 1, 'max_range' => 500]]),
    // Deferred ids retried, and overdue ids forced, per recount call.
    'ingest_recount_retry_limit' => filter_var(env('NNTMUX_BINARIES_RECOUNT_RETRY_LIMIT'), FILTER_VALIDATE_INT, ['options' => ['default' => 500, 'min_range' => 0]]),
    'ingest_recount_force_limit' => filter_var(env('NNTMUX_BINARIES_RECOUNT_FORCE_LIMIT'), FILTER_VALIDATE_INT, ['options' => ['default' => 20, 'min_range' => 0]]),
    // Incremental recount of large binaries (IncrementalPartRecounts): a
    // binary whose stored currentparts is >= min_parts gets the batch's
    // inserted-row count added instead of a COUNT(*) over all its parts,
    // capped one below its completion bar, with an exact count at least
    // every exact_seconds. Off by default: false keeps the exact recount.
    'ingest_recount_incremental' => filter_var(env('NNTMUX_RECOUNT_INCREMENTAL', false), FILTER_VALIDATE_BOOL),
    'ingest_recount_incremental_min_parts' => filter_var(env('NNTMUX_RECOUNT_INCREMENTAL_MIN_PARTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 1000, 'min_range' => 1]]),
    'ingest_recount_incremental_exact_seconds' => filter_var(env('NNTMUX_RECOUNT_INCREMENTAL_EXACT_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['default' => 300, 'min_range' => 1]]),

    // Temporary companion to the above (design section 4): on a key miss, look
    // up the LEGACY `name . partCount` key and adopt that collection, so a
    // posting that was mid-flight when the flag flipped keeps landing where its
    // siblings already are.
    //
    // OFF by default. An adopted collection keeps its old, wrong totalfiles, so
    // feeding it the rest of a large posting can take it past the stage 1 gate
    // and release it short. Without adoption the in-flight fragment stalls where
    // it already stalls today and the hourly sweep merges it. See
    // IngestCollectionKeying::legacyAdoptionEnabled().
    'ingest_collection_keying_legacy_adoption' => (bool) env('NNTMUX_INGEST_COLLECTION_KEYING_LEGACY_ADOPTION', false),

    'obfuscated_hash_set_groups' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('NNTMUX_OBFUSCATED_HASH_SET_GROUPS', '')),
    )))),
    'body_preamble_deobfuscate_limit' => (int) env('NNTMUX_BODY_PREAMBLE_DEOBFUSCATE_LIMIT', 0),
    'body_preamble_line_limit' => (int) env('NNTMUX_BODY_PREAMBLE_LINE_LIMIT', 8),
    'body_preamble_deobfuscate_max_seconds' => (float) env('NNTMUX_BODY_PREAMBLE_DEOBFUSCATE_MAX_SECONDS', 0),
    'categorization' => [
        'log' => (bool) env('NNTMUX_CATEGORIZATION_LOG', false),
    ],
];
