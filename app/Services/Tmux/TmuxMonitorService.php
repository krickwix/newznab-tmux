<?php

declare(strict_types=1);

namespace App\Services\Tmux;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Release;
use App\Models\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Service for monitoring tmux operations and collecting statistics
 */
class TmuxMonitorService
{
    /** @var array<string, string> */
    private const array BACKFILL_CONTROL_SETTINGS = [
        'orchestrator_mode' => 'orchestrator_mode',
        'orchestrator_lease_until' => 'orchestrator_lease_until',
        'orchestrator_back_timer' => 'orchestrator_back_timer',
        'orchestrator_bf_paused' => 'orchestrator_bf_paused',
        'orchestrator_bf_permit' => 'orchestrator_bf_permit',
    ];

    /** @var array<string, string> */
    private const array CURRENT_FORWARD_CONTROL_SETTINGS = [
        'orchestrator_mode' => 'orchestrator_mode',
        'orchestrator_lease_until' => 'orchestrator_lease_until',
        'orchestrator_cf_permit' => 'orchestrator_cf_permit',
        'orchestrator_cf_group' => 'orchestrator_cf_group',
        'orchestrator_cf_first' => 'orchestrator_cf_first',
        'orchestrator_cf_last' => 'orchestrator_cf_last',
    ];

    /** @var array<string, string> */
    private const array NZB_CONTROL_SETTINGS = [
        'orchestrator_mode' => 'orchestrator_mode',
        'orchestrator_lease_until' => 'orchestrator_lease_until',
        'orchestrator_nzb_timer' => 'orchestrator_nzb_timer',
        'orchestrator_nzb_limit' => 'orchestrator_nzb_limit',
    ];

    /**
     * Rows a sleep-control read must find to be trusted. Everything else a
     * sleeping lane looks at is optional: `exit` and `releases_run` are
     * absent on installs that never toggled them, and a missing lane timer
     * simply means "keep the sleep already chosen".
     *
     * @var list<string>
     */
    private const array SLEEP_CONTROL_REQUIRED_SETTINGS = [
        'orchestrator_mode',
        'orchestrator_lease_until',
    ];

    /** @var array<string, int> */
    private const array SLEEP_CONTROL_OPTIONAL_DEFAULTS = [
        'exit' => 0,
        'releases_run' => 1,
    ];

    protected Tmux $tmux;

    protected MonitorStatisticsCache $statisticsCache;

    /**
     * @var array<string, mixed>
     */
    protected array $runVar = [];

    protected int $iterations = 1;

    protected bool $shouldContinue = true;

    public function __construct(?MonitorStatisticsCache $statisticsCache = null)
    {
        $this->tmux = new Tmux;
        $this->statisticsCache = $statisticsCache ?? new MonitorStatisticsCache;
    }

    /**
     * Initialize monitor with default values
     *
     * @return array<string, mixed>
     */
    public function initializeMonitor(): array
    {
        $this->runVar['paths']['misc'] = base_path().'/misc/';
        $this->runVar['paths']['cli'] = base_path().'/cli/';

        $this->runVar['constants'] = $this->tmux->getConstantSettings();
        $this->runVar['settings'] = $this->tmux->getMonitorSettings();
        $this->runVar['connections'] = $this->tmux->getConnectionsInfo($this->runVar['constants']);

        // Initialize timers
        $this->runVar['timers'] = $this->initializeTimers();

        // Initialize counts
        $this->runVar['counts'] = [
            'iterations' => 1,
            'now' => [],
            'start' => [],
            'diff' => [],
            'percent' => [],
        ];

        // Parse fix_crap setting into an array
        $fixCrapSetting = $this->runVar['settings']['fix_crap'] ?? '';
        $fixCrapTypes = ! empty($fixCrapSetting)
            ? (is_array($fixCrapSetting) ? $fixCrapSetting : explode(',', $fixCrapSetting))
            : [];
        $fixCrapTypes = array_filter($fixCrapTypes);

        $this->runVar['modsettings'] = [
            'fix_crap' => $fixCrapTypes,
            'fc' => [
                'num' => 0,
                'max' => count($fixCrapTypes),
                'time' => 'full',
                'firstrun' => true,
            ],
        ];

        return $this->runVar;
    }

    /**
     * Initialize all timers
     *
     * @return array<string, mixed>
     */
    protected function initializeTimers(): array
    {
        $now = time();

        return [
            'timer1' => $now,
            'timer2' => $now,
            'timer3' => $now,
            'timer4' => $now,
            'timer5' => $now,
            'query' => [
                'tmux_time' => 0,
                'split_time' => 0,
                'init_time' => 0,
                'proc1_time' => 0,
                'proc2_time' => 0,
                'proc3_time' => 0,
                'split1_time' => 0,
                'init1_time' => 0,
                'proc11_time' => 0,
                'proc21_time' => 0,
                'proc31_time' => 0,
                'tpg_time' => 0,
                'tpg1_time' => 0,
            ],
            'newOld' => [
                'newestrelname' => '',
                'oldestcollection' => 0,
                'newestpre' => 0,
                'newestrelease' => 0,
            ],
        ];
    }

    /**
     * Collect current statistics
     *
     * @return array<string, mixed>
     */
    public function collectStatistics(): array
    {
        // Refresh settings periodically
        $monitorDelay = (int) ($this->runVar['settings']['monitor'] ?? 60);
        $timeSinceLastRefresh = time() - ($this->runVar['timers']['timer2'] ?? 0);

        if ($this->iterations === 1 || $timeSinceLastRefresh >= $monitorDelay) {
            $this->refreshStatistics();
            $this->runVar['timers']['timer2'] = time();
        }

        // Update connection counts
        $this->updateConnectionCounts();

        // Set killswitches
        $this->setKillswitches();

        return $this->runVar;
    }

    /**
     * Refresh the monitor settings without the statistics pass.
     *
     * For lanes whose plan is decided from settings alone, the ~20 statement
     * statistics pass produced counts nothing would read. This is the part of
     * collectStatistics() those lanes actually needed: one indexed read of the
     * monitor settings, so a setting flipped in the UI still reaches them on
     * the next loop.
     *
     * @return array<string, mixed>
     */
    public function refreshMonitorSettings(): array
    {
        $this->runVar['settings'] = $this->tmux->getMonitorSettings();

        return $this->runVar;
    }

    /**
     * Refresh only the settings that make a one-shot backfill permit visible.
     *
     * The full monitor snapshot may be cached for up to a minute, while the
     * permitted adaptive worker may loop every 10 seconds. Keeping this query narrow lets a
     * worker observe a new permit on its next loop without repeatedly loading
     * the expensive category and backlog statistics.
     *
     * @return array<string, mixed>
     */
    public function refreshBackfillControlSettings(): array
    {
        $settings = Settings::query()
            ->whereIn('name', array_keys(self::BACKFILL_CONTROL_SETTINGS))
            ->get()
            ->mapWithKeys(static fn (Settings $setting): array => [
                self::BACKFILL_CONTROL_SETTINGS[$setting->name] => Settings::convertValue($setting->getRawOriginal('value')),
            ])
            ->toArray();

        $this->runVar['settings'] = array_replace($this->runVar['settings'] ?? [], $settings);

        return $this->runVar;
    }

    /**
     * Refresh only the controls needed to observe one exact current-forward permit.
     *
     * These settings are intentionally absent from the general tmux monitor view,
     * so the isolated worker must read them directly on every bounded loop.
     *
     * @return array<string, mixed>
     */
    public function refreshCurrentForwardControlSettings(): array
    {
        $settings = Settings::query()
            ->whereIn('name', array_keys(self::CURRENT_FORWARD_CONTROL_SETTINGS))
            ->get()
            ->mapWithKeys(static fn (Settings $setting): array => [
                self::CURRENT_FORWARD_CONTROL_SETTINGS[$setting->name] => Settings::convertValue($setting->getRawOriginal('value')),
            ])
            ->toArray();

        $this->runVar['settings'] = array_replace($this->runVar['settings'] ?? [], $settings);

        return $this->runVar;
    }

    /**
     * Refresh only the controls needed after a saturated NZB pass.
     *
     * @return array<string, mixed>
     */
    public function refreshNzbControlSettings(): array
    {
        $settings = Settings::query()
            ->whereIn('name', array_keys(self::NZB_CONTROL_SETTINGS))
            ->get()
            ->mapWithKeys(static fn (Settings $setting): array => [
                self::NZB_CONTROL_SETTINGS[$setting->name] => Settings::convertValue($setting->getRawOriginal('value')),
            ])
            ->toArray();

        $this->runVar['settings'] = array_replace($this->runVar['settings'] ?? [], $settings);
        $this->runVar['nzb_controls_fresh'] = count($settings) === count(self::NZB_CONTROL_SETTINGS);

        return $this->runVar;
    }

    /**
     * Refresh only the controls that can shorten or stop release-worker sleep.
     *
     * Freshness is judged on the orchestrator mode and lease rows alone. The
     * live settings table has no `releases_run` row, and requiring all five
     * keys kept this view permanently stale, so a 180 s fail-safe sleep was
     * never shortened once the lease came back.
     *
     * @return array<string, mixed>
     */
    public function refreshReleaseControlSettings(): array
    {
        $controls = $this->readSleepControlSettings(['releases_run', 'orchestrator_rel_timer']);

        $this->runVar['settings'] = array_replace($this->runVar['settings'] ?? [], $controls['settings']);
        $this->runVar['release_controls_fresh'] = $controls['fresh'];

        return $this->runVar;
    }

    /**
     * One indexed read of the controls a sleeping lane needs to decide
     * whether it may wake early.
     *
     * Only freshly read rows are returned -- never values merged from the
     * cached monitor view -- so a missing timer row cannot resurrect a stale
     * timer. Missing optional rows (`exit`, `releases_run`) take their
     * defaults when requested.
     *
     * @param  list<string>  $keys  lane-specific keys to read in addition to mode, lease and exit
     * @return array{fresh: bool, settings: array<string, mixed>}
     */
    public function readSleepControlSettings(array $keys): array
    {
        $names = array_values(array_unique(array_merge(
            self::SLEEP_CONTROL_REQUIRED_SETTINGS,
            ['exit'],
            $keys,
        )));

        $settings = Settings::query()
            ->whereIn('name', $names)
            ->get()
            ->mapWithKeys(static fn (Settings $setting): array => [
                $setting->name => Settings::convertValue($setting->getRawOriginal('value')),
            ])
            ->toArray();

        $fresh = true;
        foreach (self::SLEEP_CONTROL_REQUIRED_SETTINGS as $required) {
            if (! array_key_exists($required, $settings)) {
                $fresh = false;
            }
        }

        foreach (self::SLEEP_CONTROL_OPTIONAL_DEFAULTS as $name => $default) {
            if (in_array($name, $names, true) && ! array_key_exists($name, $settings)) {
                $settings[$name] = $default;
            }
        }

        return ['fresh' => $fresh, 'settings' => $settings];
    }

    /**
     * Refresh all statistics from database
     *
     * The ~20 statements below answer a question about the database, not
     * about this pod, so the answer is shared across the fleet rather than
     * recomputed per worker. See MonitorStatisticsCache. Only the
     * database-derived state travels; counts.start is a per-process
     * since-launch baseline, so the derived diff/percent values are
     * recalculated locally either way.
     */
    protected function refreshStatistics(): void
    {
        $shared = $this->statisticsCache->read();

        if ($shared !== null) {
            $this->runVar['settings'] = $shared['settings'];
            $this->runVar['counts']['now'] = $shared['counts'];
            $this->runVar['timers']['query'] = $shared['query_timers'];
            $this->runVar['timers']['newOld'] = $shared['new_old'];

            // Calculate diffs and percentages
            $this->calculateStatistics();

            return;
        }

        $timer = time();

        // Refresh settings
        $this->runVar['settings'] = $this->tmux->getMonitorSettings();
        $this->runVar['timers']['query']['tmux_time'] = time() - $timer;

        // Get category counts
        $this->getCategoryCounts();

        // Get process counts
        $complete = $this->getProcessCounts();

        // Get table counts
        $complete = $this->getTableCounts() && $complete;

        // Both of those swallow their own exceptions, so a failed pass leaves
        // $counts short rather than throwing. Short is the dangerous shape:
        // every key the job catalog cannot find reads as "no work" on its ?? 0
        // default, so publishing one pod's failed read would idle every
        // statistics-dependent lane for the whole TTL. Keep the short counts
        // locally -- that is the pre-existing single-pass behaviour -- but do
        // not hand them to the fleet.
        if ($complete) {
            $this->statisticsCache->write(
                (array) ($this->runVar['settings'] ?? []),
                (array) ($this->runVar['counts']['now'] ?? []),
                (array) ($this->runVar['timers']['query'] ?? []),
                (array) ($this->runVar['timers']['newOld'] ?? []),
            );
        }

        // Calculate diffs and percentages
        $this->calculateStatistics();
    }

    /**
     * Get counts by category
     */
    protected function getCategoryCounts(): void
    {
        $timer = time();

        $this->runVar['counts']['now']['tv'] = Release::query()
            ->whereBetween('categories_id', [Category::TV_ROOT, Category::TV_OTHER])
            ->count('id');

        $this->runVar['counts']['now']['movies'] = Release::query()
            ->whereBetween('categories_id', [Category::MOVIE_ROOT, Category::MOVIE_OTHER])
            ->count('id');

        $this->runVar['counts']['now']['audio'] = Release::query()
            ->whereBetween('categories_id', [Category::MUSIC_ROOT, Category::MUSIC_OTHER])
            ->count('id');

        $this->runVar['counts']['now']['books'] = Release::query()
            ->whereBetween('categories_id', [Category::BOOKS_ROOT, Category::BOOKS_UNKNOWN])
            ->count('id');

        $this->runVar['counts']['now']['console'] = Release::query()
            ->whereBetween('categories_id', [Category::GAME_ROOT, Category::GAME_OTHER])
            ->count('id');

        $this->runVar['counts']['now']['pc'] = Release::query()
            ->whereBetween('categories_id', [Category::PC_ROOT, Category::PC_PHONE_ANDROID])
            ->count('id');

        $this->runVar['counts']['now']['xxx'] = Release::query()
            ->whereBetween('categories_id', [Category::XXX_ROOT, Category::XXX_OTHER])
            ->count('id');

        $this->runVar['counts']['now']['misc'] = Release::query()
            ->whereBetween('categories_id', [Category::OTHER_ROOT, Category::OTHER_HASHED])
            ->count('id');

        $this->runVar['counts']['now']['other_hashed'] = Release::query()
            ->where('categories_id', Category::OTHER_HASHED)
            ->count('id');

        $this->runVar['timers']['query']['init_time'] = time() - $timer;
    }

    /**
     * Get process-related counts.
     *
     * @return bool False when the pass failed and $counts is therefore short.
     *              A short pass must not be published to the fleet: every
     *              missing key reads as "no work" and idles a lane.
     */
    protected function getProcessCounts(): bool
    {
        $timer = time();

        try {
            $dbName = config('nntmux.db_name');

            $proc1Query = $this->tmux->proc_query(1, $dbName, '');
            $proc1Result = DB::selectOne($proc1Query);

            if ($proc1Result) {
                foreach ((array) $proc1Result as $key => $value) {
                    $this->runVar['counts']['now'][$key] = $value;
                }
            }

            $this->runVar['timers']['query']['proc1_time'] = time() - $timer;

            // Process 2
            $timer2 = time();
            $maxSize = $this->runVar['settings']['maxsize_pp'] ?? '';
            $minSize = $this->runVar['settings']['minsize_pp'] ?? '';

            $proc2Query = $this->tmux->proc_query(2, $dbName, (string) $maxSize, (string) $minSize);
            $proc2Result = DB::selectOne($proc2Query);

            if ($proc2Result) {
                foreach ((array) $proc2Result as $key => $value) {
                    $this->runVar['counts']['now'][$key] = $value;
                }
            }

            $this->runVar['timers']['query']['proc2_time'] = time() - $timer2;

            return true;
        } catch (\Exception $e) {
            logger()->error('Error collecting process counts: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Get table row counts.
     *
     * @return bool False when the pass failed and $counts is therefore short.
     */
    protected function getTableCounts(): bool
    {
        $timer = time();

        try {
            $this->runVar['counts']['now']['collections_table'] = Collection::query()->count();

            // Get binaries/parts counts from information_schema or use approximation
            $dbName = config('nntmux.db_name');
            $tables = $this->tmux->cbpmTableQuery();

            $this->runVar['counts']['now']['binaries_table'] = 0;
            $this->runVar['counts']['now']['parts_table'] = 0;
            $this->runVar['counts']['now']['missed_parts_table'] = 0;

            foreach ($tables as $table) {
                $tableName = $table->name;
                $count = $this->getTableRowCount($tableName);

                if (str_contains($tableName, 'binaries')) {
                    $this->runVar['counts']['now']['binaries_table'] += $count;
                } elseif (str_contains($tableName, 'missed_parts')) {
                    $this->runVar['counts']['now']['missed_parts_table'] += $count;
                } elseif (str_contains($tableName, 'parts')) {
                    $this->runVar['counts']['now']['parts_table'] += $count;
                }
            }

            $this->runVar['timers']['query']['tpg_time'] = time() - $timer;

            // Get additional table counts (query 4)
            $timer4 = time();
            $proc4Query = $this->tmux->proc_query(4, $dbName, '');
            $proc4Result = DB::selectOne($proc4Query);

            if ($proc4Result) {
                foreach ((array) $proc4Result as $key => $value) {
                    $this->runVar['counts']['now'][$key] = $value;
                }
            }

            // Get newest/oldest data (query 6)
            $timer6 = time();
            $proc6Query = $this->tmux->proc_query(6, $dbName, '');
            $proc6Result = DB::selectOne($proc6Query);

            if ($proc6Result) {
                foreach ((array) $proc6Result as $key => $value) {
                    $this->runVar['timers']['newOld'][$key] = $value;
                }
            }

            return true;
        } catch (\Exception $e) {
            logger()->error('Error collecting table counts: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Get row count for a table
     */
    protected function getTableRowCount(string $tableName): int
    {
        try {
            $result = DB::selectOne(
                'SELECT TABLE_ROWS AS count FROM information_schema.TABLES
                 WHERE TABLE_NAME = ? AND TABLE_SCHEMA = DATABASE()',
                [$tableName]
            );

            return (int) ($result->count ?? 0);
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Calculate statistics (diffs, percentages, totals)
     */
    protected function calculateStatistics(): void
    {
        // Calculate total work
        $this->runVar['counts']['now']['total_work'] = 0;

        foreach ($this->runVar['counts']['now'] as $key => $value) {
            if (str_starts_with($key, 'process')) {
                $this->runVar['counts']['now']['total_work'] += $value;
            }
        }

        // Set initial start values on first iteration
        if ($this->iterations === 1) {
            $this->runVar['counts']['start'] = $this->runVar['counts']['now'];
        }

        // Calculate diffs
        foreach ($this->runVar['counts']['now'] as $key => $value) {
            $startValue = (int) ($this->runVar['counts']['start'][$key] ?? 0);
            $this->runVar['counts']['diff'][$key] = number_format((int) $value - $startValue);
        }

        // Calculate percentages for category counts (as % of total categorized releases)
        $categoryKeys = ['tv', 'movies', 'audio', 'books', 'console', 'pc', 'xxx', 'misc'];

        // Sum all category counts to get the true total
        $totalCategorized = 0;
        foreach ($categoryKeys as $key) {
            $totalCategorized += (int) ($this->runVar['counts']['now'][$key] ?? 0);
        }

        foreach ($categoryKeys as $key) {
            $value = (int) ($this->runVar['counts']['now'][$key] ?? 0);
            $this->runVar['counts']['percent'][$key] = $totalCategorized > 0
                ? sprintf('%02d', (int) floor(($value / $totalCategorized) * 100))
                : 0;
        }

        // Calculate percentages for PP Lists (matched / total for each type)
        // NFO: nfo / (nfo + processnfo) * 100
        $nfoMatched = $this->runVar['counts']['now']['nfo'] ?? 0;
        $nfoUnmatched = $this->runVar['counts']['now']['processnfo'] ?? 0;
        $nfoTotal = $nfoMatched + $nfoUnmatched;
        $this->runVar['counts']['percent']['nfo'] = $nfoTotal > 0
            ? sprintf('%02d', floor(($nfoMatched / $nfoTotal) * 100))
            : 0;

        // PreDB: predb_matched / predb * 100
        $predbMatched = $this->runVar['counts']['now']['predb_matched'] ?? 0;
        $predbTotal = $this->runVar['counts']['now']['predb'] ?? 1;
        $this->runVar['counts']['percent']['predb_matched'] = $predbTotal > 0
            ? sprintf('%02d', floor(($predbMatched / $predbTotal) * 100))
            : 0;

        // Renames: renamed / (renamed + processrenames) * 100
        $renamed = $this->runVar['counts']['now']['renamed'] ?? 0;
        $processrenames = $this->runVar['counts']['now']['processrenames'] ?? 0;
        $renameTotal = $renamed + $processrenames;
        $this->runVar['counts']['percent']['renamed'] = $renameTotal > 0
            ? sprintf('%02d', floor(($renamed / $renameTotal) * 100))
            : 0;
    }

    /**
     * Update connection counts
     */
    protected function updateConnectionCounts(): void
    {
        $this->runVar['conncounts'] = $this->tmux->getUSPConnections(
            'primary',
            $this->runVar['connections']
        );

        if ((int) ($this->runVar['constants']['alternate_nntp'] ?? 0) === 1) {
            $alternateConns = $this->tmux->getUSPConnections(
                'alternate',
                $this->runVar['connections']
            );
            $this->runVar['conncounts'] = array_merge($this->runVar['conncounts'], $alternateConns);
        }
    }

    /**
     * Set killswitches based on limits
     */
    protected function setKillswitches(): void
    {
        $ppKillLimit = (int) ($this->runVar['settings']['postprocess_kill'] ?? 0);
        $collKillLimit = (int) ($this->runVar['settings']['collections_kill'] ?? 0);

        $totalWork = (int) ($this->runVar['counts']['now']['total_work'] ?? 0);
        $collections = (int) ($this->runVar['counts']['now']['collections_table'] ?? 0);

        $this->runVar['killswitch']['pp'] = ($ppKillLimit > 0 && $ppKillLimit < $totalWork);
        $this->runVar['killswitch']['coll'] = ($collKillLimit > 0 && $collKillLimit < $collections);
    }

    /**
     * Update the monitor display
     */
    public function updateDisplay(): void
    {
        // This would output to terminal - implementation depends on TmuxOutput
        // For now, we'll just log basic info
        if ($this->iterations % 10 === 0) {
            logger()->info('Tmux Monitor', [
                'iteration' => $this->iterations,
                'total_work' => $this->runVar['counts']['now']['total_work'] ?? 0,
                'collections' => $this->runVar['counts']['now']['collections_table'] ?? 0,
            ]);
        }
    }

    /**
     * Increment iteration counter
     */
    public function incrementIteration(): void
    {
        $this->iterations++;
        $this->runVar['counts']['iterations'] = $this->iterations;
    }

    /**
     * Check if monitoring should continue
     */
    public function shouldContinue(): bool
    {
        $exitFlag = (int) Settings::settingValue('exit');

        if ($exitFlag === 0) {
            return true;
        }

        $this->shouldContinue = false;

        return false;
    }

    /**
     * Get current run variables
     *
     * @return array<string, mixed>
     */
    public function getRunVar(): array
    {
        return $this->runVar;
    }
}
