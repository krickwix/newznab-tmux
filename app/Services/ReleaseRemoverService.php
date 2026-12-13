<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BlacklistConstants;
use App\Facades\Search;
use App\Models\Category;
use App\Models\Settings;
use App\Services\AdditionalProcessing\AdditionalCandidateQuery;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Nzb\NzbParserService;
use App\Services\Nzb\NzbService;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseManagementService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Handles removing of various unwanted releases.
 */
class ReleaseRemoverService
{
    private const int HASHED_REMOVAL_GRACE_MINUTES = 30;

    private const int UNRESOLVED_HASHED_GRACE_HOURS = 24;

    // Crap removal types
    private const string TYPE_BLACKLIST = 'blacklist';

    private const string TYPE_BLFILES = 'blfiles';

    private const string TYPE_EXECUTABLE = 'executable';

    private const string TYPE_GIBBERISH = 'gibberish';

    private const string TYPE_HASHED = 'hashed';

    private const string TYPE_HASHED_UNRESOLVED = 'hashed_unresolved';

    private const string TYPE_INSTALLBIN = 'installbin';

    private const string TYPE_PASSWORDED = 'passworded';

    private const string TYPE_PASSWORDURL = 'passwordurl';

    private const string TYPE_SAMPLE = 'sample';

    private const string TYPE_SCR = 'scr';

    private const string TYPE_SHORT = 'short';

    private const string TYPE_SIZE = 'size';

    private const string TYPE_NZB = 'nzb';

    private const string TYPE_CODEC = 'codec';

    private const string TYPE_WMV_ALL = 'wmv_all';

    private const string TYPE_PAR2ONLY = 'par2only';

    protected string $blacklistID = '';

    protected string $crapTime = '';

    protected bool $delete = false;

    protected int $deletedCount = 0;

    protected bool $echoCLI;

    protected string $error = '';

    protected bool $ignoreUserCheck = false;

    protected string $method = '';

    protected string $query = '';

    protected ReleaseManagementService $releaseManagement;

    /**
     * @var array<string, mixed>
     */
    protected array $result = [];

    private DistributedWorkerTelemetry $telemetry;

    private NzbService $nzb;

    private NzbParserService $nzbParser;

    private ReleaseImageService $releaseImage;

    private ?RemoveCrapWindow $window = null;

    /**
     * Map of removal types to their handler methods.
     *
     * @var array<string, mixed>
     */
    private array $removalHandlers;

    /** @var array<string, string|null> groupname pattern => clause, for this process */
    private array $groupIDsClauseCache = [];

    public function __construct(
        ?ReleaseManagementService $releaseManagement = null,
        ?NzbService $nzb = null,
        ?NzbParserService $nzbParser = null,
        ?ReleaseImageService $releaseImage = null,
        ?DistributedWorkerTelemetry $telemetry = null
    ) {
        $this->releaseManagement = $releaseManagement ?? app(ReleaseManagementService::class);
        $this->nzb = $nzb ?? app(NzbService::class);
        $this->nzbParser = $nzbParser ?? app(NzbParserService::class);
        $this->releaseImage = $releaseImage ?? new ReleaseImageService;
        $this->telemetry = $telemetry ?? app(DistributedWorkerTelemetry::class);
        $this->echoCLI = config('nntmux.echocli');

        $this->initRemovalHandlers();
    }

    /**
     * Initialise the removal handlers map.
     */
    private function initRemovalHandlers(): void
    {
        $this->removalHandlers = [
            self::TYPE_BLACKLIST => fn () => $this->removeBlacklist(),
            self::TYPE_BLFILES => fn () => $this->removeBlacklistFiles(),
            self::TYPE_EXECUTABLE => fn () => $this->removeExecutable(),
            self::TYPE_GIBBERISH => fn () => $this->removeGibberish(),
            self::TYPE_HASHED => fn () => $this->removeHashed(),
            self::TYPE_HASHED_UNRESOLVED => fn () => $this->removeUnresolvedHashed(),
            self::TYPE_INSTALLBIN => fn () => $this->removeInstallBin(),
            self::TYPE_PASSWORDED => fn () => $this->removePassworded(),
            self::TYPE_PASSWORDURL => fn () => $this->removePasswordURL(),
            self::TYPE_SAMPLE => fn () => $this->removeSample(),
            self::TYPE_SCR => fn () => $this->removeSCR(),
            self::TYPE_SHORT => fn () => $this->removeShort(),
            self::TYPE_SIZE => fn () => $this->removeSize(),
            self::TYPE_NZB => fn () => $this->removeSingleNZB(),
            self::TYPE_CODEC => fn () => $this->removeCodecPoster(),
            self::TYPE_WMV_ALL => fn () => $this->removeWMV(),
            self::TYPE_PAR2ONLY => fn () => $this->removePar2Only(),
        ];
    }

    /**
     * Remove releases using user criteria.
     *
     * @param  array<string, mixed>  $arguments  Array of criteria used to delete unwanted releases.
     *                                           Criteria format: columnName=modifier="content"
     *                                           Modifiers: equals, like, bigger, smaller
     *
     * @throws Exception
     */
    public function removeByCriteria(array $arguments): bool|string
    {
        $this->delete = true;
        $this->ignoreUserCheck = false;
        $timeStart = now();

        $this->query = 'SELECT id, guid, searchname FROM releases WHERE 1=1';

        foreach ($arguments as $arg) {
            $this->error = '';
            $string = $this->formatCriteriaQuery($arg);
            if ($string === false) {
                return $this->returnError();
            }
            $this->query .= $string;
        }
        $this->query = $this->cleanSpaces($this->query);

        if (! $this->checkUserResponse()) {
            return false;
        }

        if (! $this->checkSelectQuery()) {
            return $this->returnError();
        }

        $this->method = 'userCriteria';
        $this->deletedCount = 0;
        $this->deleteReleases();

        $this->logCompletion($timeStart);

        return true;
    }

    /**
     * Delete crap releases.
     *
     * @param  bool  $delete  Delete the release or just show the result?
     * @param  int|string  $time  Time in hours (to select old releases) or 'full' for no time limit.
     * @param  string  $type  Type of query to run (blacklist, executable, gibberish, etc.) or '' for all
     * @param  bool  $incremental  For the REGEXP-only types (see RemoveCrapWindow), check only releases
     *                             newer than the last pass, with a periodic full sweep of the window.
     *                             Ignored for other types, dry runs, --time=full and a single blacklist id.
     *
     * @throws Exception
     */
    public function removeCrap(bool $delete, int|string $time, string $type = '', int|string $blacklistID = '', bool $incremental = false): bool|string
    {
        $timeStart = now();
        $this->delete = $delete;
        $this->blacklistID = $this->formatBlacklistID($blacklistID);
        $type = strtolower(trim($type));
        $time = trim((string) $time);

        $window = null;
        $plan = null;
        if ($incremental
            && $delete
            && $this->blacklistID === ''
            && is_numeric($time)
            && in_array($type, RemoveCrapWindow::INCREMENTAL_TYPES, true)
        ) {
            $window = $this->window ?? new RemoveCrapWindow;
            $plan = $window->plan($type);

            if ($plan['mode'] === 'full' && $plan['extra_hours'] > 0) {
                // Widened so a release changed late in the window is still
                // re-checked by this sweep (see RemoveCrapWindow).
                $time = (string) ((int) ceil((float) $time) + $plan['extra_hours']);
            }
        }

        if (! $this->initCrapTime($time, $type)) {
            return $this->returnError();
        }

        $this->deletedCount = 0;

        if ($window !== null && $plan !== null && $plan['mode'] === 'incremental') {
            if ($plan['ceiling_id'] <= (int) $plan['after_id']) {
                cli()->primary('No releases since the last '.$type.' pass (id '.$plan['after_id'].'); skipping until the next full sweep.', true);
                $window->commit($type, $plan);
                $this->logCompletion($timeStart);

                return true;
            }

            cli()->primary('Incremental '.$type.' pass: releases with id > '.$plan['after_id'].'.', true);
            $this->crapTime .= ' AND r.id > '.(int) $plan['after_id'];
        } elseif ($plan !== null) {
            cli()->primary('Full '.$type.' sweep of the past '.$time.' hour(s).', true);
        }

        if (! $this->executeRemoval($type)) {
            return $this->returnError();
        }

        if ($window !== null && $plan !== null) {
            $window->commit($type, $plan);
        }

        $this->logCompletion($timeStart);

        return true;
    }

    /**
     * Test seam for the incremental window.
     */
    public function setWindow(RemoveCrapWindow $window): void
    {
        $this->window = $window;
    }

    /**
     * Format the blacklist ID for query use.
     */
    private function formatBlacklistID(int|string $blacklistID): string
    {
        if ($blacklistID !== '' && is_numeric($blacklistID)) {
            return sprintf('AND id = %d', $blacklistID);
        }

        return '';
    }

    /**
     * Initialise the crap time filter.
     */
    private function initCrapTime(string $time, string $type): bool
    {
        $this->crapTime = '';

        if ($time === 'full') {
            $this->logHeader('Removing '.($type === '' ? 'All crap releases ' : $type.' crap releases').' - no time limit.');

            return true;
        }

        if (! is_numeric($time)) {
            $this->error = 'Error, time must be a number or full.';

            return false;
        }

        $this->logHeader('Removing '.($type === '' ? 'All crap releases ' : $type.' crap releases').' from the past '.$time.' hour(s).');
        $this->crapTime = ' AND r.adddate > (NOW() - INTERVAL '.$time.' HOUR)';

        return true;
    }

    /**
     * Execute the removal based on type.
     */
    private function executeRemoval(string $type): bool
    {
        if ($type === '') {
            return $this->executeAllRemovals();
        }

        if (! isset($this->removalHandlers[$type])) {
            $this->error = 'Wrong type: '.$type;

            return false;
        }

        $this->runRemovalHandler($type);

        return true;
    }

    /**
     * Execute all removal types (excluding passwordurl and wmv_all).
     */
    private function executeAllRemovals(): bool
    {
        $defaultTypes = [
            self::TYPE_BLACKLIST,
            self::TYPE_BLFILES,
            self::TYPE_EXECUTABLE,
            self::TYPE_GIBBERISH,
            self::TYPE_HASHED,
            self::TYPE_INSTALLBIN,
            self::TYPE_PASSWORDED,
            self::TYPE_SAMPLE,
            self::TYPE_SCR,
            self::TYPE_SHORT,
            self::TYPE_SIZE,
            self::TYPE_NZB,
            self::TYPE_CODEC,
            self::TYPE_PAR2ONLY,
        ];

        foreach ($defaultTypes as $removalType) {
            $this->runRemovalHandler($removalType);
        }

        return true;
    }

    /**
     * Run one removal type and report what it deleted.
     *
     * The worker deleted ~6.7 releases a minute and reported none of it: with
     * no counter, a removal type that suddenly eats a thousand releases and a
     * removal type that has silently stopped matching anything look alike from
     * outside the pod. Every handler funnels its deletions through
     * deleteReleases(), which accumulates into $deletedCount, so the delta
     * across one handler is that type's contribution however many queries it
     * ran internally -- removeBlacklist() walks one query per regex, and
     * removePar2Only() makes a second pass over hashed NZBs.
     *
     * Reported twice: once under the type, once into a 'release' total, so an
     * operator can alert on the aggregate without summing eighteen series.
     */
    private function runRemovalHandler(string $type): void
    {
        $before = $this->deletedCount;

        $this->removalHandlers[$type]();

        $deleted = $this->deletedCount - $before;

        // A dry run matches rows and deletes nothing, and counting those as
        // deletions would make --delete and its absence indistinguishable.
        if (! $this->delete || $deleted < 1) {
            return;
        }

        $this->telemetry->recordItem('removecrap', $type, 'deleted', $deleted);
        $this->telemetry->recordItem('removecrap', 'release', 'deleted', $deleted);
    }

    /**
     * Log completion message.
     */
    private function logCompletion(Carbon $timeStart): void
    {
        if ($this->echoCLI) {
            cli()->headerOver(($this->delete ? 'Deleted ' : 'Would have deleted ').$this->deletedCount.' release(s). This script ran for ');
            cli()->header(now()->diffInSeconds($timeStart, true).' seconds', true);
        }
    }

    /**
     * Log a header message.
     */
    private function logHeader(string $message): void
    {
        if ($this->echoCLI) {
            cli()->header($message, true);
        }
    }

    /**
     * Execute a simple removal query with standard checks.
     *
     * @throws Exception
     */
    private function executeSimpleRemoval(string $method, string $query): bool
    {
        $this->method = $method;
        $this->query = $query;

        if (! $this->checkSelectQuery()) {
            return $this->returnError();
        }

        return $this->deleteReleases();
    }

    /**
     * Remove releases with 15 or more letters or numbers, nothing else.
     *
     * @throws Exception
     */
    protected function removeGibberish(): bool|string
    {
        return $this->executeSimpleRemoval('Gibberish', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.nfostatus = 0
            AND r.iscategorized = 1
            AND r.rarinnerfilecount = 0
            AND r.categories_id NOT IN (%d)
            AND r.searchname REGEXP '^[a-zA-Z0-9]{15,}$'
            %s",
            Category::OTHER_HASHED,
            $this->crapTime
        ));
    }

    /**
     * Remove releases with 25 or more letters/numbers, probably hashed.
     *
     * @throws Exception
     */
    protected function removeHashed(): bool|string
    {
        return $this->executeSimpleRemoval('Hashed', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.nfostatus = 0
            AND r.iscategorized = 1
            AND r.rarinnerfilecount = 0
            AND r.categories_id NOT IN (%d, %d)
            AND r.searchname REGEXP '[a-zA-Z0-9]{25,}'
            AND r.adddate < %s
            %s",
            Category::OTHER_MISC,
            Category::OTHER_HASHED,
            escapeString(Carbon::now()->subMinutes(self::HASHED_REMOVAL_GRACE_MINUTES)->format('Y-m-d H:i:s')),
            $this->crapTime
        ));
    }

    /**
     * Remove Other > Hashed releases that no rename pass resolved.
     *
     * A release qualifies once additional processing has run on it, or never
     * will (no NZB, or a size outside the postprocess bounds), and it is still
     * hashed a day after it was added. --time is ignored: the removecrap
     * worker passes a 4-hour window, which never holds a release that old.
     * Opt-in only, so it is not part of the "all" set.
     *
     * The post-processing arms are all negative: they ask whether additional
     * processing has run or can never run. A release that is still queued for
     * it -- passwordstatus = -1 and nzbstatus = 1, with a size inside the
     * bounds -- matches none of them and is therefore immortal, however long
     * it has waited. 6,196 of the 11,799 cat-20 releases on live are more than
     * a week old and every one of them is in exactly that state.
     *
     * NNTMUX_REMOVE_UNRESOLVED_HASHED_MAX_AGE_HOURS (0 = off) adds the
     * backstop the owner's 2026-10-08 policy implies: past that age, an
     * unresolved hashed release goes regardless of where post-processing
     * thinks it is. Deletion still runs through deleteReleases() and
     * deleteSingleWithService(), so NZB files, images and child rows are
     * cleaned up the same way as for every other removal type.
     *
     * NNTMUX_REMOVE_UNRESOLVED_HASHED_MAX_PER_PASS bounds how much of that
     * backlog one pass takes, which matters on the first run after the
     * backstop is enabled.
     *
     * @throws Exception
     */
    protected function removeUnresolvedHashed(): bool|string
    {
        $notCandidate = ['r.passwordstatus <> -1', 'r.nzbstatus <> 1'];
        $minSizeMB = AdditionalCandidateQuery::minSizeMB();
        if ($minSizeMB > 0) {
            $notCandidate[] = 'r.size <= '.($minSizeMB * 1048576);
        }
        $maxSizeGB = AdditionalCandidateQuery::maxSizeGB();
        if ($maxSizeGB > 0) {
            $notCandidate[] = 'r.size >= '.($maxSizeGB * 1073741824);
        }

        $eligible = sprintf(
            '(r.adddate < %s AND (%s))',
            escapeString(Carbon::now()->subHours(self::UNRESOLVED_HASHED_GRACE_HOURS)->format('Y-m-d H:i:s')),
            implode(' OR ', $notCandidate)
        );

        $maxAgeHours = $this->unresolvedHashedMaxAgeHours();
        if ($maxAgeHours > 0) {
            $eligible .= sprintf(
                ' OR r.adddate < %s',
                escapeString(Carbon::now()->subHours($maxAgeHours)->format('Y-m-d H:i:s'))
            );
        }

        // Bounded per pass so the first run after enabling the backstop is not
        // one unbounded delete of every release that qualifies. The lane runs
        // roughly every 67 s, so a few hundred a pass drains thousands within
        // the hour with per-pass work an operator can predict, and each pass
        // picks up where the last left off because deleted rows do not come
        // back. 0 keeps the historical unbounded select.
        $perPass = $this->unresolvedHashedMaxPerPass();

        return $this->executeSimpleRemoval('HashedUnresolved', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.categories_id = %d
            AND (%s)
            ORDER BY r.id%s',
            Category::OTHER_HASHED,
            $eligible,
            $perPass > 0 ? ' LIMIT '.$perPass : ''
        ));
    }

    /**
     * Releases the unresolved-hashed removal may delete in one pass, 0 for no
     * limit.
     */
    private function unresolvedHashedMaxPerPass(): int
    {
        return max(0, (int) config('nntmux.remove_unresolved_hashed_max_per_pass', 0));
    }

    /**
     * Age at which an unresolved hashed release is dropped whatever
     * post-processing thinks. 0 keeps the post-processing arms as the only
     * grounds for removal, which is the historical behaviour.
     */
    private function unresolvedHashedMaxAgeHours(): int
    {
        return max(0, (int) config('nntmux.remove_unresolved_hashed_max_age_hours', 0));
    }

    /**
     * Remove releases with 5 or less letters/numbers.
     *
     * @throws Exception
     */
    protected function removeShort(): bool|string
    {
        return $this->executeSimpleRemoval('Short', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.nfostatus = 0
            AND r.iscategorized = 1
            AND r.rarinnerfilecount = 0
            AND r.categories_id NOT IN (%d)
            AND r.searchname REGEXP '^[a-zA-Z0-9]{0,5}$'
            %s",
            Category::OTHER_MISC,
            $this->crapTime
        ));
    }

    /**
     * Remove releases with an exe file not in other misc or pc apps/games.
     *
     * @throws Exception
     */
    protected function removeExecutable(): bool|string
    {
        return $this->executeSimpleRemoval('Executable', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            JOIN release_files rf ON r.id = rf.releases_id
            WHERE rf.name LIKE %s
            AND r.categories_id NOT IN (%d, %d, %d, %d) %s',
            escapeString('%.exe'),
            Category::PC_0DAY,
            Category::PC_GAMES,
            Category::OTHER_MISC,
            Category::OTHER_HASHED,
            $this->crapTime
        ));
    }

    /**
     * Remove releases with an install.bin file.
     *
     * @throws Exception
     */
    protected function removeInstallBin(): bool|string
    {
        return $this->executeSimpleRemoval('Install.bin', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            JOIN release_files rf ON r.id = rf.releases_id
            WHERE rf.name LIKE %s %s',
            escapeString('%install.bin%'),
            $this->crapTime
        ));
    }

    /**
     * Remove releases with a password.url file.
     *
     * @throws Exception
     */
    protected function removePasswordURL(): bool|string
    {
        return $this->executeSimpleRemoval('Password.url', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            JOIN release_files rf ON r.id = rf.releases_id
            WHERE rf.name LIKE %s %s',
            escapeString('%password.url%'),
            $this->crapTime
        ));
    }

    /**
     * Remove releases with password in the search name.
     *
     * @throws Exception
     */
    protected function removePassworded(): bool|string
    {
        return $this->executeSimpleRemoval('Passworded', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE (
                r.passwordstatus = %d
                OR EXISTS (
                    SELECT 1
                    FROM release_files rf
                    WHERE rf.releases_id = r.id
                    AND rf.passworded = %d
                )
                OR (
                    r.searchname LIKE %s
            AND r.searchname NOT LIKE %s
            AND r.searchname NOT LIKE %s
            AND r.searchname NOT LIKE %s
            AND r.searchname NOT LIKE %s
            AND r.searchname NOT LIKE %s
            AND r.searchname NOT LIKE %s
                    AND r.categories_id NOT IN (%d, %d, %d, %d, %d, %d, %d, %d, %d)
                )
            ) %s',
            ReleaseBrowseService::PASSWD_RAR,
            ReleaseBrowseService::PASSWD_RAR,
            escapeString('%passwor%'),
            escapeString('%advanced%'),
            escapeString('%no password%'),
            escapeString('%not password%'),
            escapeString('%recovery%'),
            escapeString('%reset%'),
            escapeString('%unlocker%'),
            Category::PC_GAMES,
            Category::PC_0DAY,
            Category::PC_ISO,
            Category::PC_MAC,
            Category::PC_PHONE_ANDROID,
            Category::PC_PHONE_IOS,
            Category::PC_PHONE_OTHER,
            Category::OTHER_MISC,
            Category::OTHER_HASHED,
            $this->crapTime
        ));
    }

    /**
     * Remove releases smaller than site minimum file size with 1 part not in MP3/books/misc section.
     *
     * @throws Exception
     */
    protected function removeSize(): bool|string
    {
        $minSize = (int) Settings::settingValue('minsizetoformrelease');
        if ($minSize === 0) {
            $minSize = 2097152; // Default to 2MB if not set
        }

        return $this->executeSimpleRemoval('Size', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.totalpart = 1
            AND r.size < %d
            AND r.categories_id NOT IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d) %s',
            $minSize,
            Category::MUSIC_MP3,
            Category::BOOKS_COMICS,
            Category::BOOKS_EBOOK,
            Category::BOOKS_FOREIGN,
            Category::BOOKS_MAGAZINES,
            Category::BOOKS_TECHNICAL,
            Category::BOOKS_UNKNOWN,
            Category::PC_0DAY,
            Category::PC_GAMES,
            Category::OTHER_MISC,
            Category::OTHER_HASHED,
            $this->crapTime
        ));
    }

    /**
     * Remove releases that are just a single nzb file.
     *
     * @throws Exception
     */
    protected function removeSingleNZB(): bool|string
    {
        return $this->executeSimpleRemoval('.nzb', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            JOIN release_files rf ON r.id = rf.releases_id
            WHERE r.totalpart = 1
            AND rf.name LIKE %s %s',
            escapeString('%.nzb%'),
            $this->crapTime
        ));
    }

    /**
     * Remove releases with more than 1 part, less than 40MB, sample in name. TV/Movie sections.
     *
     * @throws Exception
     */
    protected function removeSample(): bool|string
    {
        return $this->executeSimpleRemoval('Sample', sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.totalpart > 1
            AND r.size < 40000000
            AND r.name LIKE %s
            AND r.categories_id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d) %s',
            escapeString('%sample%'),
            Category::TV_ANIME,
            Category::TV_DOCU,
            Category::TV_FOREIGN,
            Category::TV_HD,
            Category::TV_OTHER,
            Category::TV_SD,
            Category::TV_SPORT,
            Category::TV_WEBDL,
            Category::MOVIE_3D,
            Category::MOVIE_BLURAY,
            Category::MOVIE_DVD,
            Category::MOVIE_FOREIGN,
            Category::MOVIE_HD,
            Category::MOVIE_OTHER,
            Category::MOVIE_SD,
            $this->crapTime
        ));
    }

    /**
     * Remove releases with a scr file in the filename/subject.
     *
     * @throws Exception
     */
    protected function removeSCR(): bool|string
    {
        return $this->executeSimpleRemoval('.scr', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            JOIN release_files rf ON r.id = rf.releases_id
            WHERE (rf.name REGEXP '[.]scr[$ \"]' OR r.name REGEXP '[.]scr[$ \"]')
            %s",
            $this->crapTime
        ));
    }

    /**
     * Get group IDs clause for a regex group name pattern.
     *
     * @return string|null Group IDs clause or null if no groups found
     */
    private function getGroupIDsClause(string $groupname): ?string
    {
        if (strtolower($groupname) === 'alt.binaries.*') {
            return '';
        }

        // Many blacklist rules share one groupname pattern (9 of 19 on prod
        // use `alt\.binaries\..*`); each lookup REGEXP-scans all ~111k
        // usenet_groups rows, so resolve each pattern once per run.
        if (\array_key_exists($groupname, $this->groupIDsClauseCache)) {
            return $this->groupIDsClauseCache[$groupname];
        }

        $groupIDs = DB::select(
            'SELECT id FROM usenet_groups WHERE name REGEXP '.escapeString($groupname)
        );

        $clause = empty($groupIDs)
            ? null
            : ' AND r.groups_id IN ('.collect($groupIDs)->pluck('id')->implode(',').') ';

        return $this->groupIDsClauseCache[$groupname] = $clause;
    }

    /**
     * Perform search using configured search engine.
     *
     * @return array<string, mixed>
     */
    private function performSearch(string $regexMatch): array
    {
        return Search::searchReleases($regexMatch, 100);
    }

    /**
     * Remove releases using the site blacklist regexes.
     *
     * @throws Exception
     */
    protected function removeBlacklist(): bool
    {
        $status = (empty($this->blacklistID) || $this->delete)
            ? sprintf('AND status = %d', BlacklistConstants::BLACKLIST_ENABLED)
            : '';

        $regexList = DB::select(sprintf(
            'SELECT regex, id, groupname, msgcol
            FROM binaryblacklist
            WHERE optype = %d
            AND msgcol IN (%d, %d) %s %s
            ORDER BY id ASC',
            BlacklistConstants::OPTYPE_BLACKLIST,
            BlacklistConstants::BLACKLIST_FIELD_SUBJECT,
            BlacklistConstants::BLACKLIST_FIELD_FROM,
            $this->blacklistID,
            $status
        ));

        if (empty($regexList)) {
            cli()->error("No regular expressions were selected for blacklist removal. Make sure you have activated REGEXPs in Site Edit and you're specifying a valid ID.", true);

            return true;
        }

        foreach ($regexList as $regex) {
            $this->processBlacklistRegex($regex);
        }

        return true;
    }

    /**
     * Process a single blacklist regex.
     *
     * @throws Exception
     */
    private function processBlacklistRegex(object $regex): void
    {
        $dbRegex = escapeString($regex->regex);
        $regexMatch = ($this->crapTime === '') ? $this->extractSrchFromRegx($dbRegex) : '';

        [$regexSQL, $opTypeName] = $this->buildBlacklistRegexSQL((int) $regex->msgcol, $dbRegex);

        if ($regexSQL === '') {
            return;
        }

        $groupID = $this->getGroupIDsClause($regex->groupname);
        if ($groupID === null) {
            return;
        }

        $this->method = 'Blacklist ['.$regex->id.']';
        $this->logBlacklistOperation($opTypeName, $regexMatch);

        $searchResult = ($opTypeName === 'Subject') ? $this->performSearch($regexMatch) : '';

        $this->query = sprintf(
            'SELECT r.guid, r.searchname, r.id FROM releases r %s %s %s %s',
            $regexSQL,
            // $regexSQL already opened the WHERE clause, so this must extend it.
            ! empty($searchResult) ? ' AND r.id IN ('.implode(',', $searchResult).')' : '',
            $groupID,
            $this->crapTime
        );

        if ($this->checkSelectQuery()) {
            $this->deleteReleases();
        }
    }

    /**
     * Build the regex SQL and operation type name for blacklist.
     *
     * @return list<string>
     */
    private function buildBlacklistRegexSQL(int $msgcol, string $dbRegex): array
    {
        return match ($msgcol) {
            BlacklistConstants::BLACKLIST_FIELD_SUBJECT => [sprintf('WHERE r.searchname REGEXP %s', $dbRegex), 'Subject'],
            BlacklistConstants::BLACKLIST_FIELD_FROM => ['WHERE r.fromname REGEXP '.$dbRegex, 'Poster'],
            default => ['', ''],
        };
    }

    /**
     * Log blacklist operation details.
     */
    private function logBlacklistOperation(string $opTypeName, string $regexMatch): void
    {
        cli()->header(sprintf(
            'Finding crap releases for %s: Using only REGEXP method against release %s.%s',
            $this->method,
            $opTypeName,
            PHP_EOL
        ), true);
    }

    /**
     * Remove releases using the site blacklist regexes against file names.
     *
     * @throws Exception
     */
    protected function removeBlacklistFiles(): bool
    {
        $allRegex = DB::select(sprintf(
            'SELECT regex, id, groupname
            FROM binaryblacklist
            WHERE status = %d
            AND optype = %d
            AND msgcol = %d
            ORDER BY id ASC',
            BlacklistConstants::BLACKLIST_ENABLED,
            BlacklistConstants::OPTYPE_BLACKLIST,
            BlacklistConstants::BLACKLIST_FIELD_SUBJECT
        ));

        if (empty($allRegex)) {
            return true;
        }

        foreach ($allRegex as $regex) {
            $this->processBlacklistFilesRegex($regex);
        }

        return true;
    }

    /**
     * Process a single blacklist files regex.
     *
     * @throws Exception
     */
    private function processBlacklistFilesRegex(object $regex): void
    {
        $regexSQL = sprintf(
            'JOIN release_files rf ON r.id = rf.releases_id WHERE rf.name REGEXP %s',
            escapeString($regex->regex)
        );

        $groupID = $this->getGroupIDsClause($regex->groupname);
        if ($groupID === null) {
            return;
        }

        $this->method = 'Blacklist Files '.$regex->id;

        cli()->header(sprintf(
            'Finding crap releases for %s: Using only REGEXP method against release filenames.%s',
            $this->method,
            PHP_EOL
        ), true);

        $this->query = sprintf(
            'SELECT DISTINCT r.id, r.guid, r.searchname FROM releases r %s %s %s',
            $regexSQL,
            $groupID,
            $this->crapTime
        );

        if ($this->checkSelectQuery()) {
            $this->deleteReleases();
        }
    }

    /**
     * Remove releases that contain .wmv file, aka that spam poster.
     * Thanks to dizant from nZEDb forums for the sql query.
     *
     * @throws Exception
     */
    protected function removeWMV(): bool|string
    {
        return $this->executeSimpleRemoval('WMV_ALL', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            LEFT JOIN release_files rf ON (r.id = rf.releases_id)
            WHERE r.categories_id BETWEEN %d AND %d
            AND rf.name REGEXP 'x264.*\\.wmv$' %s
            GROUP BY r.id",
            Category::TV_ROOT,
            Category::TV_OTHER,
            $this->crapTime
        ));
    }

    /**
     * Remove releases that contain .wmv files and Codec\Setup.exe files, aka that spam poster.
     * Thanks to dizant from nZEDb forums for parts of the sql query.
     *
     * @throws Exception
     */
    protected function removeCodecPoster(): bool|string
    {
        $categories = $this->buildCategoryList([
            Category::MOVIE_3D,
            Category::MOVIE_BLURAY,
            Category::MOVIE_DVD,
            Category::MOVIE_FOREIGN,
            Category::MOVIE_HD,
            Category::MOVIE_OTHER,
            Category::MOVIE_SD,
            Category::XXX_WMV,
            Category::XXX_X264,
            Category::XXX_XVID,
            Category::XXX_OTHER,
        ]);

        $videoRegex = '\.*((DVDrip|BRRip)[. ].*[. ](R[56]|HQ)|720p[ .](DVDrip|HQ)|Webrip.*[. ](R[56]|Xvid|AC3|US)'
            .'|720p.*[. ]WEB-DL[. ]Xvid[. ]AC3[. ]US|HDRip.*[. ]Xvid[. ]DD5).*[. ]avi$';

        return $this->executeSimpleRemoval('Codec', "
            SELECT r.guid, r.searchname, r.id
            FROM releases r
            LEFT JOIN release_files rf ON r.id = rf.releases_id
            WHERE r.categories_id IN ({$categories})
            AND ((r.imdbid IS NOT NULL AND r.imdbid NOT IN ('', '0')) OR r.categories_id BETWEEN ".Category::XXX_ROOT.' AND '.Category::XXX_OTHER.")
            AND r.nfostatus = 1
            AND r.haspreview = 0
            AND r.jpgstatus = 0
            AND r.predb_id = 0
            AND r.videostatus = 0
            AND (
                rf.name REGEXP 'XviD-[a-z]{3}\\.(avi|mkv|wmv)$'
                OR rf.name REGEXP 'x264.*\\.(wmv|avi)$'
                OR rf.name REGEXP '{$videoRegex}'
                OR rf.name LIKE '%\\Codec%Setup.exe%'
                OR rf.name LIKE '%\\Codec%Installer.exe%'
                OR rf.name LIKE '%\\Codec.exe%'
                OR rf.name LIKE '%If_you_get_error.txt%'
                OR rf.name LIKE '%read me if the movie not playing.txt%'
                OR rf.name LIKE '%Lisez moi si le film ne demarre pas.txt%'
                OR rf.name LIKE '%lees me als de film niet spelen.txt%'
                OR rf.name LIKE '%Lesen Sie mir wenn der Film nicht abgespielt.txt%'
                OR rf.name LIKE '%Lesen Sie mir, wenn der Film nicht starten.txt%'
            )
            {$this->crapTime}
            GROUP BY r.id");
    }

    /**
     * Remove releases that contain only PAR2 files (no actual content files).
     *
     * These releases are useless since PAR2 files are only repair/verification
     * data and cannot be used without the original content files.
     *
     * Three detection strategies are used:
     * 1. The searchname contains a .par2 filename AND has associated
     *    release_files, all of which are PAR2 files. The character class after
     *    .par2 includes underscore because the searchname sanitizer replaces
     *    quotes and special chars with underscores (e.g. .par2" becomes .par2_).
     *    Note: We intentionally do NOT match on r.name (raw Usenet subject)
     *    because many legitimate releases list a .par2 index file in the subject
     *    even though the actual content is video/audio/etc.
     * 2. All associated release_files have names containing .par2 (rare edge case
     *    where par2 metadata was stored during post-processing).
     * 3. Hashed, unrenamed releases whose actual NZB subjects contain only PAR2
     *    files. These can otherwise evade release_files checks when PAR2 metadata
     *    lists obfuscated RAR filenames even though no RAR subjects exist in the
     *    NZB itself.
     *
     * @throws Exception
     */
    protected function removePar2Only(): bool|string
    {
        // Strategy 1: searchname contains a par2 filename pattern and has
        // release_files, but none are non-par2. Matches .par2 (index) and .vol123+45.par2 (volumes)
        // followed by a delimiter char or end of string.
        // IMPORTANT: We use [.] and [+] instead of \. and \+ because MySQL's SQL
        // string parser silently strips backslashes before unrecognized escape chars
        // (e.g. \. → . , \+ → +) before the regex engine sees them.
        // The delimiter class []" _[)(>] includes: ] " space _ [ ) ( > where ]
        // must be first in the class per regex syntax.
        $this->executeSimpleRemoval('Par2Only', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.searchname REGEXP '[.](vol[0-9]+[+][0-9]+[.]par2|par2)([]\" _[)(>]|$)'
            AND EXISTS (
                SELECT 1 FROM release_files rf_any
                WHERE rf_any.releases_id = r.id
            )
            AND r.id NOT IN (
                SELECT rf.releases_id FROM release_files rf
                WHERE rf.name NOT REGEXP '[.]par2'
            )
            %s",
            $this->crapTime
        ));

        // Strategy 2: All release_files are .par2
        $this->executeSimpleRemoval('Par2Only_Files', sprintf(
            "SELECT r.guid, r.searchname, r.id
            FROM releases r
            INNER JOIN release_files rf ON r.id = rf.releases_id
            WHERE r.searchname NOT REGEXP '[.](vol[0-9]+[+][0-9]+[.]par2|par2)([]\" _[)(>]|$)' %s
            GROUP BY r.id, r.guid, r.searchname
            HAVING COUNT(*) = SUM(CASE WHEN rf.name REGEXP '[.]par2' THEN 1 ELSE 0 END)",
            $this->crapTime
        ));

        return $this->removePar2OnlyHashedNzbs();
    }

    /**
     * Delete hashed releases where the persisted NZB contains only PAR2 subjects.
     *
     * @throws Exception
     */
    private function removePar2OnlyHashedNzbs(): bool
    {
        $this->method = 'Par2Only_HashedNzb';
        $this->result = [];

        $candidates = DB::select($this->cleanSpaces(sprintf(
            'SELECT r.guid, r.searchname, r.id
            FROM releases r
            WHERE r.categories_id = %d
            AND r.isrenamed = 0
            %s
            ORDER BY r.id',
            Category::OTHER_HASHED,
            $this->crapTime
        )));

        foreach ($candidates as $release) {
            $contents = $this->nzb->readNzbContents($release->guid);
            $fileList = $this->nzbParser->parseNzbFileList($contents ?: '', ['no-file-key' => true]);

            if ($this->nzbParser->isPar2OnlyFileList($fileList)) {
                $this->result[] = $release;
            }
        }

        if ($this->result === []) {
            return true;
        }

        return $this->deleteReleases();
    }

    /**
     * Build a comma-separated list of category IDs.
     *
     * @param  array<int|string, mixed>  $categories
     */
    private function buildCategoryList(array $categories): string
    {
        return implode(', ', $categories);
    }

    /**
     * Delete releases from the database.
     *
     * @throws Exception
     */
    protected function deleteReleases(): bool
    {
        $deletedCount = 0;
        foreach ($this->result as $release) {
            if ($this->delete) {
                $this->releaseManagement->deleteSingleWithService([
                    'g' => $release->guid,
                    'i' => $release->id,
                    'reason' => $this->method,
                ], $this->nzb, $this->releaseImage);
                if ($this->echoCLI) {
                    cli()->primary('Deleting: '.$this->method.': '.$release->searchname, true);
                }
            } elseif ($this->echoCLI) {
                cli()->primary('Would be deleting: '.$this->method.': '.$release->searchname, true);
            }
            $deletedCount++;
        }

        $this->deletedCount += $deletedCount;

        return true;
    }

    /**
     * Verify if the query has any results.
     *
     * @return bool False on failure, true on success after setting a count of found releases.
     */
    protected function checkSelectQuery(): bool
    {
        $result = DB::select($this->cleanSpaces($this->query));
        if (empty($result)) {
            $this->error = '';
            if ($this->method === 'userCriteria') {
                $this->error = 'No releases were found to delete, try changing your criteria.';
            }

            return false;
        }
        $this->result = $result;

        return true;
    }

    /**
     * Go through user arguments and format part of the query.
     *
     * @param  string  $argument  User argument (format: column=modifier=value)
     * @return string|false
     */
    protected function formatCriteriaQuery(string $argument): bool|string
    {
        if ($argument === 'ignore') {
            $this->ignoreUserCheck = true;

            return '';
        }

        $this->error = 'Invalid argument supplied: '.$argument.PHP_EOL;
        $args = explode('=', $argument);

        if (\count($args) !== 3) {
            return false;
        }

        $column = $this->cleanSpaces($args[0]);
        $modifier = $this->cleanSpaces($args[1]);
        $value = $this->cleanSpaces($args[2]);

        return $this->buildCriteriaClause($column, $modifier, $value);
    }

    /**
     * Build a criteria clause based on column, modifier and value.
     */
    private function buildCriteriaClause(string $column, string $modifier, string $value): bool|string
    {
        // Simple equals columns
        $simpleEqualsColumns = ['categories_id', 'nzbstatus', 'videos_id'];
        if (in_array($column, $simpleEqualsColumns) && $modifier === 'equals') {
            return " AND {$column} = {$value}";
        }

        // Columns that support equals, bigger, smaller
        $numericColumns = ['totalpart', 'size'];
        if (in_array($column, $numericColumns)) {
            if ($column === 'size' && ! is_numeric($value)) {
                return false;
            }

            return $this->buildNumericClause($column, $modifier, $value);
        }

        // Date columns (note: bigger means older, smaller means newer)
        $dateColumns = ['adddate', 'postdate'];
        if (in_array($column, $dateColumns)) {
            if (! is_numeric($value)) {
                return false;
            }

            return $this->buildDateClause($column, $modifier, $value);
        }

        // String columns with equals/like support
        $stringColumns = ['fromname', 'name', 'searchname'];
        if (in_array($column, $stringColumns)) {
            return $this->buildStringClause($column, $modifier, $value);
        }

        // Special cases
        return match ($column) {
            'imdbid' => $this->buildImdbClause($modifier, $value),
            'guid' => $modifier === 'equals' ? ' AND guid = '.escapeString($value) : false,
            'groupname' => $this->buildGroupClause($modifier, $value),
            'completion' => $this->buildCompletionClause($modifier, $value),
            default => false,
        };
    }

    /**
     * Build numeric comparison clause.
     */
    private function buildNumericClause(string $column, string $modifier, string $value): bool|string
    {
        return match ($modifier) {
            'equals' => " AND {$column} = {$value}",
            'bigger' => " AND {$column} > {$value}",
            'smaller' => " AND {$column} < {$value}",
            default => false,
        };
    }

    /**
     * Build date comparison clause.
     */
    private function buildDateClause(string $column, string $modifier, string $value): bool|string
    {
        return match ($modifier) {
            'bigger' => " AND {$column} < NOW() - INTERVAL {$value} HOUR",
            'smaller' => " AND {$column} > NOW() - INTERVAL {$value} HOUR",
            default => false,
        };
    }

    /**
     * Build string comparison clause.
     */
    private function buildStringClause(string $column, string $modifier, string $value): bool|string
    {
        return match ($modifier) {
            'equals' => " AND {$column} = ".escapeString($value),
            'like' => " AND {$column} ".$this->formatLike($value, $column),
            default => false,
        };
    }

    /**
     * Build imdbid clause.
     */
    private function buildImdbClause(string $modifier, string $value): bool|string
    {
        if ($modifier !== 'equals') {
            return false;
        }

        return $value === 'NULL' ? ' AND imdbid IS NULL ' : ' AND imdbid = '.$value;
    }

    /**
     * Build group clause.
     */
    private function buildGroupClause(string $modifier, string $value): bool|string
    {
        if ($modifier === 'equals') {
            $group = DB::select('SELECT id FROM usenet_groups WHERE name = '.escapeString($value));
            if (empty($group)) {
                $this->error = 'This group was not found in your database: '.$value.PHP_EOL;

                return false;
            }

            return ' AND groups_id = '.$group[0]->id;
        }

        if ($modifier === 'like') {
            $groups = DB::select('SELECT id FROM usenet_groups WHERE name '.$this->formatLike($value, 'name'));
            if (empty($groups)) {
                $this->error = 'No groups were found with this pattern in your database: '.$value.PHP_EOL;

                return false;
            }

            $ids = collect($groups)->pluck('id')->implode(',');

            return ' AND groups_id IN ('.$ids.')';
        }

        return false;
    }

    /**
     * Build completion clause.
     */
    private function buildCompletionClause(string $modifier, string $value): bool|string
    {
        if (! is_numeric($value) || $modifier !== 'smaller') {
            return false;
        }

        return ' AND completion > 0 AND completion < '.$value;
    }

    /**
     * Check if the user wants to run the current query.
     */
    protected function checkUserResponse(): bool
    {
        if ($this->ignoreUserCheck) {
            return true;
        }

        cli()->primary(
            'This is the query we have formatted using your criteria, you can run it in SQL to see if you like the results:'.
            PHP_EOL.$this->query.';'.PHP_EOL.
            'If you are satisfied, type yes and press enter. Anything else will exit.',
            true
        );

        $userInput = trim(fgets(fopen('php://stdin', 'rtb')));
        if ($userInput !== 'yes') {
            cli()->primary('You typed: "'.$userInput.'", the program will exit.', true);

            return false;
        }

        return true;
    }

    /**
     * Remove multiple spaces and trim leading spaces.
     */
    protected function cleanSpaces(string $string): string
    {
        return trim(preg_replace('/\s{2,}/', ' ', $string));
    }

    /**
     * Format a "like" string. ie: "name LIKE '%test%' AND name LIKE '%123%'.
     */
    protected function formatLike(string $string, string $column): string
    {
        $parts = explode(' ', $string);
        if (\count($parts) > 1) {
            $string = implode("%' AND {$column} LIKE '%", array_unique($parts));
        }

        return " LIKE '%".$string."%' ";
    }

    /**
     * Log error and return false.
     */
    protected function returnError(): bool
    {
        if ($this->echoCLI && $this->error !== '') {
            cli()->error($this->error, true);
        }

        return false;
    }

    /**
     * Extract search terms from a regex pattern for fulltext search optimization.
     *
     * @return array<string, mixed>
     */
    protected function extractSrchFromRegx(string $dbRegex = ''): array|string
    {
        $patterns = [
            ['offset' => 2, 'length' => 17, 'match' => 'brazilian|chinese', 'search' => 'brazilian', 'useLastParen' => false],
            ['offset' => 7, 'length' => 11, 'match' => 'bl|cz|de|es', 'search' => 'bl|cz', 'useLastParen' => false, 'wrapQuotes' => true],
            ['offset' => 8, 'length' => 5, 'match' => '19|20', 'search' => 'bl|cz', 'useLastParen' => true, 'wrapQuotes' => true],
            ['offset' => 7, 'length' => 14, 'match' => 'chinese.subbed', 'search' => 'chinese', 'useLastParen' => true, 'cleanChars' => true],
            ['offset' => 8, 'length' => 2, 'match' => '4u', 'search' => '4u', 'useLastParen' => false, 'replace4u' => true],
            ['offset' => 8, 'length' => 5, 'match' => 'bd|dl', 'search' => 'bd|dl', 'useLastParen' => true, 'replaceBdDl' => true],
            ['offset' => 7, 'length' => 9, 'match' => 'imageset|', 'search' => 'imageset', 'useLastParen' => false],
            ['offset' => 1, 'length' => 9, 'match' => 'hdnectar|', 'stripQuotes' => true],
            ['offset' => 1, 'length' => 10, 'match' => 'Passworded', 'stripQuotes' => true],
        ];

        foreach ($patterns as $pattern) {
            if (substr($dbRegex, $pattern['offset'], $pattern['length']) !== $pattern['match']) {
                continue;
            }

            // Handle simple quote stripping patterns
            if (! empty($pattern['stripQuotes'])) {
                return str_replace('\'', '', $dbRegex);
            }

            $searchPos = strpos($dbRegex, $pattern['search']);
            if ($searchPos === false) {
                continue;
            }

            $parenPos = ! empty($pattern['useLastParen'])
                ? strrpos($dbRegex, ')')
                : strpos($dbRegex, ')');

            $extracted = substr($dbRegex, $searchPos, $parenPos - $searchPos);

            // Apply specific transformations
            if (! empty($pattern['wrapQuotes'])) {
                return '"'.str_replace('|', '" "', $extracted).'"';
            }

            if (! empty($pattern['cleanChars'])) {
                return str_replace(
                    ['-', '(', ')', '.', '?', 'nl  subed|bed|s'],
                    ['', '', '', ' ', '', 'nlsubs|nlsubbed|nlsubed'],
                    $extracted
                );
            }

            if (! empty($pattern['replace4u'])) {
                return str_replace(['4u.nl', 'nov[ a]*rip'], ['"4u" "nl"', 'nova'], $extracted);
            }

            if (! empty($pattern['replaceBdDl'])) {
                return str_replace(['bd|dl)mux', '\\', ']', '['], ['bdmux|dlmux', '', '', ''], $extracted);
            }

            return $extracted;
        }

        return '';
    }
}
