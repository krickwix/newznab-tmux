<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SecondarySearchIndex;
use App\Facades\Search;
use App\Models\AnidbInfo;
use App\Models\AnidbTitle;
use App\Models\MovieInfo;
use App\Models\SteamApp;
use Illuminate\Support\Facades\Log;

/**
 * Push metadata rows into the search engine after query-builder writes.
 *
 * The metadata services write movieinfo, musicinfo, bookinfo, consoleinfo,
 * gamesinfo, steam_apps and anidb_* through query-builder calls (upsert,
 * insertGetId, insert, insertOrIgnore, updateOrInsert, where()->update()).
 * Those calls fire no Eloquent model events, so the model observers that
 * maintain movies_rt and the secondary indexes never run for them. The
 * services call these helpers after each write instead.
 *
 * Every method swallows and logs failures: a search-engine outage must not
 * fail metadata processing, and the rows can be backfilled later with
 * `php artisan nntmux:populate`.
 */
final class SearchIndexSync
{
    public static function movie(int $movieId): void
    {
        if ($movieId <= 0) {
            return;
        }

        try {
            Search::updateMovie($movieId);
        } catch (\Throwable $e) {
            Log::warning('SearchIndexSync: movie sync failed', [
                'movie_id' => $movieId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function movieByImdbId(string $imdbId): void
    {
        if ($imdbId === '') {
            return;
        }

        try {
            $movieId = MovieInfo::query()->where('imdbid', $imdbId)->value('id');
        } catch (\Throwable $e) {
            Log::warning('SearchIndexSync: movie lookup failed', [
                'imdbid' => $imdbId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($movieId !== null) {
            self::movie((int) $movieId);
        }
    }

    public static function secondary(SecondarySearchIndex $index, int $id): void
    {
        if ($id <= 0) {
            return;
        }

        try {
            Search::updateSecondary($index, $id);
        } catch (\Throwable $e) {
            Log::warning('SearchIndexSync: secondary sync failed', [
                'secondary' => $index->value,
                'id' => $id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Re-index every anidb_titles row of one anime (titles carry anidb_info fields).
     */
    public static function animeTitles(int $anidbId): void
    {
        if ($anidbId <= 0) {
            return;
        }

        try {
            $info = AnidbInfo::query()->where('anidbid', $anidbId)->first();
            foreach (AnidbTitle::query()->where('anidbid', $anidbId)->get() as $title) {
                $docId = SecondarySearchIndex::animeTitleDocumentId(
                    (int) $title->anidbid,
                    (string) $title->type,
                    (string) $title->lang,
                    (string) $title->title
                );
                Search::insertSecondary(
                    SecondarySearchIndex::Anime,
                    $docId,
                    SecondaryIndexDocuments::animeTitle($title, $info)
                );
            }
        } catch (\Throwable $e) {
            Log::warning('SearchIndexSync: anime titles sync failed', [
                'anidbid' => $anidbId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Index steam_apps rows by Steam appid (the row id is the document id).
     *
     * @param  list<int>  $appIds
     */
    public static function steamApps(array $appIds): void
    {
        if ($appIds === []) {
            return;
        }

        try {
            $documents = [];
            foreach (SteamApp::query()->whereIn('appid', $appIds)->get() as $app) {
                $id = (int) ($app->getAttribute('id') ?? 0);
                if ($id > 0) {
                    $documents[] = array_merge(['id' => $id], SecondaryIndexDocuments::steam($app));
                }
            }
            if ($documents !== []) {
                Search::bulkInsertSecondary(SecondarySearchIndex::Steam, $documents);
            }
        } catch (\Throwable $e) {
            Log::warning('SearchIndexSync: steam apps sync failed', [
                'count' => count($appIds),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
