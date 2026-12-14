<?php

declare(strict_types=1);

namespace Tests\Unit\Releases;

use App\Enums\CollectionFileCheckStatus;
use App\Services\ReleaseProcessingService;
use App\Support\Data\ProcessReleasesSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * NNTMUX_RELEASE_STAGE_PAGE_RANGE bounds the stage 0, 1 and 6 page joins by
 * the page's id range. These tests hold the stage decisions identical to the
 * IN-list path.
 */
final class ReleaseStagePageRangeTest extends TestCase
{
    private const array GROUPS = [3, 5, 7];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux.distributed_lock_store' => 'array',
        ]);
        DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', max(...), -1);
        DB::connection()->getPdo()->sqliteCreateFunction('CEIL', ceil(...), 1);
        $this->createSchema();
    }

    public function test_range_and_in_list_make_identical_stage_decisions_over_many_pages(): void
    {
        $off = $this->runFixture(false);
        $on = $this->runFixture(true);

        self::assertSame($off['collections'], $on['collections']);
        self::assertSame($off['cursors'], $on['cursors']);
        // Not vacuous: every promotion path fired.
        $moved = array_count_values(array_map(
            static fn (array $row): int => $row['filecheck'],
            array_filter($on['collections'], static fn (array $row): bool => $row['moved']),
        ));
        self::assertGreaterThan(0, $moved[CollectionFileCheckStatus::CompleteCollection->value] ?? 0);
        self::assertGreaterThan(0, $moved[CollectionFileCheckStatus::CompleteParts->value] ?? 0);
        self::assertGreaterThan(0, \count(array_filter($on['collections'], static fn (array $r): bool => $r['totalfiles_changed'])));
    }

    public function test_grouped_joins_use_the_range_and_the_switch_restores_the_in_list(): void
    {
        $this->seedFixture();

        self::assertSame(['between'], $this->joinBounds(true, 3));
        self::assertSame(['in'], $this->joinBounds(false, 3));
    }

    public function test_ungrouped_pass_keeps_the_in_list(): void
    {
        $this->seedFixture();
        $service = $this->service();
        $sql = [];
        DB::listen(static function ($query) use (&$sql): void {
            if (str_contains($query->sql, 'inner join "binaries"')) {
                $sql[] = $query->sql;
            }
        });

        config(['nntmux.release_stage_page_range' => true]);
        $this->invoke($service, 'runCollectionFileCheckStage1', 0);
        $this->invoke($service, 'runCollectionFileCheckStage6', ' ');

        self::assertNotEmpty($sql);
        foreach ($sql as $statement) {
            self::assertStringNotContainsString(' between ', $statement);
        }
    }

    public function test_a_row_leaving_the_stage_after_the_page_select_is_not_promoted(): void
    {
        foreach ([true, false] as $range) {
            $this->createSchema();
            config(['nntmux.release_stage_page_range' => $range]);
            for ($id = 1; $id <= 3; $id++) {
                $this->collection($id, 3, CollectionFileCheckStatus::Default->value, 1);
                $this->binaries($id, [[1, 1, 1]]);
            }
            $this->afterPageSelect(static fn () => DB::table('collections')->where('id', 2)->update(['filecheck' => 3]));

            $this->invoke($this->service(), 'runCollectionFileCheckStage1', 3);

            self::assertSame([1 => 1, 2 => 3, 3 => 1], $this->filechecks(), $range ? 'range' : 'in');
        }
    }

    public function test_a_row_joining_the_stage_inside_the_range_is_judged_by_the_same_predicate(): void
    {
        foreach ([true => [1 => 1, 2 => 1, 3 => 0, 4 => 0], false => [1 => 1, 2 => 0, 3 => 0, 4 => 0]] as $range => $firstPass) {
            $this->createSchema();
            Cache::store('array')->flush();
            config(['nntmux.release_stage_page_range' => $range]);
            // 2 and 4 are filecheck 3 at the page select, so the page is
            // [1, 3]; then both return to 0 with every file present.
            foreach ([1 => 0, 2 => 3, 3 => 0, 4 => 3] as $id => $filecheck) {
                $this->collection($id, 3, $filecheck, $id === 3 ? 3 : 2);
                $this->binaries($id, $id === 3 ? [[1, 1, 1]] : [[1, 1, 1], [2, 1, 1]]);
            }
            $this->afterPageSelect(static fn () => DB::table('collections')->whereIn('id', [2, 4])->update(['filecheck' => 0]));
            $service = $this->service();

            $this->invoke($service, 'runCollectionFileCheckStage1', 3);
            // The range judges 2 in this pass; the IN list after the wrap.
            // 4 lies above the page either way. 3 lacks a file.
            self::assertSame($firstPass, $this->filechecks(), $range ? 'range' : 'in');

            $this->invoke($service, 'runCollectionFileCheckStage1', 3);
            self::assertSame([1 => 1, 2 => 1, 3 => 0, 4 => 1], $this->filechecks(), $range ? 'range' : 'in');
        }
    }

    /** @return array{collections: array<int, array<string, mixed>>, cursors: array<string, mixed>} */
    private function runFixture(bool $range): array
    {
        $this->createSchema();
        Cache::store('array')->flush();
        config(['nntmux.release_stage_page_range' => $range, 'nntmux.release_stage_scan_window' => 7]);
        $before = $this->seedFixture();
        $service = $this->service();
        for ($round = 0; $round < 14; $round++) {
            foreach (self::GROUPS as $group) {
                $this->invoke($service, 'runCollectionFileCheckStage0', $group);
                $this->invoke($service, 'runCollectionFileCheckStage1', $group);
                $this->invoke($service, 'runCollectionFileCheckStage6', " AND c.groups_id = {$group} ");
            }
        }

        $collections = [];
        foreach (DB::table('collections')->orderBy('id')->get() as $row) {
            $collections[(int) $row->id] = [
                'filecheck' => (int) $row->filecheck,
                'totalfiles' => (int) $row->totalfiles,
                'moved' => (int) $row->filecheck !== $before[(int) $row->id]['filecheck'],
                'totalfiles_changed' => (int) $row->totalfiles !== $before[(int) $row->id]['totalfiles'],
            ];
        }
        $cursors = [];
        foreach (['stage0', 'stage1', 'stage6'] as $stage) {
            foreach (self::GROUPS as $group) {
                $cursors["{$stage}:{$group}"] = Cache::store('array')->get("nntmux:release-pump:{$stage}:{$group}");
            }
        }

        return ['collections' => $collections, 'cursors' => $cursors];
    }

    /**
     * Interleaved groups, every filecheck the stages read or skip, young and
     * old rows, missing files, incomplete parts and totalfiles 0.
     *
     * @return array<int, array{filecheck: int, totalfiles: int}>
     */
    private function seedFixture(): array
    {
        mt_srand(1404);
        $rows = [];
        for ($id = 1; $id <= 240; $id++) {
            $filecheck = [0, 0, 0, 1, 10, 3, 15][mt_rand(0, 6)];
            $totalfiles = [0, 1, 2, 3, 5, 6][mt_rand(0, 5)];
            $this->collection($id, self::GROUPS[mt_rand(0, 2)], $filecheck, $totalfiles, mt_rand(0, 4) === 0);
            $files = [];
            $count = mt_rand(0, 6);
            for ($file = 1; $file <= $count; $file++) {
                $total = mt_rand(0, 4);
                $files[] = [mt_rand(0, 5) === 0 ? 0 : $file, mt_rand(0, 3) === 0 ? max(0, $total - 1) : $total, $total];
            }
            $this->binaries($id, $files);
            $rows[$id] = ['filecheck' => $filecheck, 'totalfiles' => $totalfiles];
        }

        return $rows;
    }

    /** @return list<string> */
    private function joinBounds(bool $range, int $group): array
    {
        config(['nntmux.release_stage_page_range' => $range]);
        Cache::store('array')->flush();
        $service = $this->service();
        $bounds = [];
        DB::listen(static function ($query) use (&$bounds): void {
            if (str_contains($query->sql, 'inner join "binaries"') && ! str_starts_with($query->sql, 'update')) {
                $bounds[] = str_contains($query->sql, '"collections"."id" between ?') ? 'between'
                    : (str_contains($query->sql, '"collections"."id" in (') ? 'in' : 'none');
            }
        });
        $this->invoke($service, 'runCollectionFileCheckStage0', $group);
        $this->invoke($service, 'runCollectionFileCheckStage1', $group);
        $this->invoke($service, 'runCollectionFileCheckStage6', " AND c.groups_id = {$group} ");

        return array_values(array_unique($bounds));
    }

    private function afterPageSelect(callable $change): void
    {
        $done = false;
        DB::listen(static function ($query) use (&$done, $change): void {
            if (! $done && str_contains($query->sql, 'order by "id" asc limit')) {
                $done = true;
                $change();
            }
        });
    }

    /** @return array<int, int> */
    private function filechecks(): array
    {
        return DB::table('collections')->orderBy('id')->pluck('filecheck', 'id')->map(static fn ($v): int => (int) $v)->all();
    }

    private function collection(int $id, int $group, int $filecheck, int $totalfiles, bool $young = false): void
    {
        DB::table('collections')->insert([
            'id' => $id,
            'groups_id' => $group,
            'filecheck' => $filecheck,
            'totalfiles' => $totalfiles,
            'dateadded' => $young ? now()->subMinutes(10) : now()->subDay(),
        ]);
    }

    /** @param list<array{0: int, 1: int, 2: int}> $files filenumber, currentparts, totalparts */
    private function binaries(int $collectionId, array $files): void
    {
        foreach ($files as [$filenumber, $current, $total]) {
            DB::table('binaries')->insert([
                'collections_id' => $collectionId,
                'filenumber' => $filenumber,
                'currentparts' => $current,
                'totalparts' => $total,
                'partcheck' => 0,
            ]);
        }
    }

    private function service(): ReleaseProcessingService
    {
        $reflection = new ReflectionClass(ReleaseProcessingService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('cooperativeSlice')->setValue($service, true);
        $reflection->getProperty('workBatchSize')->setValue($service, 500);
        $reflection->getProperty('settings')->setValue(
            $service,
            new ProcessReleasesSettings(completion: 94, collectionDelayTime: 2),
        );

        return $service;
    }

    private function invoke(ReleaseProcessingService $service, string $method, mixed ...$args): void
    {
        (new ReflectionMethod($service, $method))->invoke($service, ...$args);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('binaries');
        Schema::dropIfExists('collections');
        Schema::create('collections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('groups_id');
            $table->unsignedTinyInteger('filecheck');
            $table->unsignedInteger('totalfiles');
            $table->dateTime('dateadded');
        });
        Schema::create('binaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('collections_id');
            $table->unsignedInteger('filenumber');
            $table->unsignedInteger('totalparts');
            $table->unsignedInteger('currentparts');
            $table->unsignedTinyInteger('partcheck');
        });
    }
}
