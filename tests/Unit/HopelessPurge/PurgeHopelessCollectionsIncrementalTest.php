<?php

declare(strict_types=1);

namespace Tests\Unit\HopelessPurge;

use App\Console\Commands\PurgeHopelessCollections;
use App\Enums\CollectionFileCheckStatus;
use App\Support\HopelessPurgeShard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The hopeless-purge lane scans only new ids between full sweeps.
 */
final class PurgeHopelessCollectionsIncrementalTest extends TestCase
{
    private const string KEY = PurgeHopelessCollections::CURSOR_KEY.':0';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'nntmux.distributed_lock_store' => 'array',
            'nntmux.release_hopeless_singleton_min_parts' => 50,
            'nntmux.hopeless_purge_full_sweep_minutes' => 60,
            'nntmux.hopeless_purge_shard' => '',
        ]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        $this->createTables();
        PurgeHopelessCollections::resetProcessState();
    }

    protected function tearDown(): void
    {
        PurgeHopelessCollections::resetProcessState();
        parent::tearDown();
    }

    public function test_first_pass_in_a_process_is_a_full_sweep_even_with_a_mark(): void
    {
        $this->seedRange(1, 6, hopeless: false);
        $this->seedRange(7, 8, hopeless: true);
        $store = Cache::store('array');
        $store->forever(self::KEY.PurgeHopelessCollections::HIGH_WATER_SUFFIX, 8);
        $store->forever(self::KEY.PurgeHopelessCollections::FULL_SWEEP_AT_SUFFIX, now()->getTimestamp());
        $store->forever(self::KEY, 5);

        $this->purge()
            ->expectsOutputToContain('Scanned 8 collections, deleted 2 hopeless (age >= 120 min); cursor 0 of 8. mode=full_sweep_done high_water=8')
            ->assertSuccessful();

        $this->assertSame([1, 2, 3, 4, 5, 6], $this->ids());
        $this->assertSame(0, (int) $store->get(self::KEY));
    }

    public function test_incremental_pass_scans_only_the_new_range_and_advances_the_mark(): void
    {
        $this->seedRange(1, 6, hopeless: false);
        $this->purge()->expectsOutputToContain('mode=full_sweep_done high_water=6')->assertSuccessful();

        // A collection that turns hopeless below the mark is left to the next full sweep.
        $this->seedRange(7, 9, hopeless: true);
        $this->seedRange(10, 10, hopeless: false);
        DB::table('parts')->where('binaries_id', 20)->where('number', '>', 20_001)->delete();
        DB::table('binaries')->where('id', 20)->update(['currentparts' => 1]);

        $this->purge()
            ->expectsOutputToContain('Scanned 4 collections, deleted 3 hopeless (age >= 120 min); cursor 10 of 10. mode=incremental high_water=10')
            ->assertSuccessful();
        $this->assertSame([1, 2, 3, 4, 5, 6, 10], $this->ids());
        $this->assertSame(10, $this->mark());

        $this->purge()
            ->expectsOutputToContain('Scanned 0 collections, deleted 0 hopeless (age >= 120 min); cursor 10 of 10. mode=incremental high_water=10')
            ->assertSuccessful();
    }

    public function test_full_sweep_runs_again_after_the_configured_interval(): void
    {
        $this->seedRange(1, 4, hopeless: false);
        $this->purge()->assertSuccessful();
        $this->purge()->expectsOutputToContain('Scanned 0 collections')->assertSuccessful();

        // Collection 2 turns hopeless after its incremental scan.
        DB::table('parts')->where('binaries_id', 20)->where('number', '>', 20_001)->delete();
        DB::table('binaries')->where('id', 20)->update(['currentparts' => 1]);

        $this->travel(59)->minutes();
        $this->purge()->expectsOutputToContain('mode=incremental')->assertSuccessful();
        $this->assertSame([1, 2, 3, 4], $this->ids());

        $this->travel(2)->minutes();
        $this->purge()
            ->expectsOutputToContain('Scanned 4 collections, deleted 1 hopeless (age >= 120 min); cursor 0 of 4. mode=full_sweep_done high_water=4')
            ->assertSuccessful();
        $this->assertSame([1, 3, 4], $this->ids());
    }

    public function test_zero_interval_makes_every_pass_a_full_sweep(): void
    {
        config(['nntmux.hopeless_purge_full_sweep_minutes' => 0]);
        $this->seedRange(1, 3, hopeless: false);

        $this->purge()->assertSuccessful();
        $this->purge()
            ->expectsOutputToContain('Scanned 3 collections, deleted 0 hopeless (age >= 120 min); cursor 0 of 3. mode=full_sweep_done')
            ->assertSuccessful();
    }

    public function test_a_full_sweep_cut_by_its_deadline_resumes_on_the_next_pass(): void
    {
        $this->seedRange(1, 250, hopeless: false);

        $this->purge(['--window' => 100])->assertSuccessful();
        // Stand in for a sweep its deadline cut short at id 200.
        $store = Cache::store('array');
        $store->forever(self::KEY, 200);
        $store->forget(self::KEY.PurgeHopelessCollections::FULL_SWEEP_AT_SUFFIX);

        $this->purge(['--window' => 100])
            ->expectsOutputToContain('Scanned 50 collections, deleted 0 hopeless (age >= 120 min); cursor 0 of 250. mode=full_sweep_done high_water=250')
            ->assertSuccessful();
        $this->assertSame(0, (int) $store->get(self::KEY));
    }

    public function test_the_mark_stops_below_a_row_still_younger_than_the_cutoff(): void
    {
        $this->seedRange(1, 3, hopeless: false);
        $this->purge()->assertSuccessful();

        // Id 4 was stamped after id 5: it sits below the ceiling but is too young.
        $this->seedCollection(4, minutesOld: 100);
        $this->seedBinary(40, 4, parts: 1);
        $this->seedCollection(5, minutesOld: 180);
        $this->seedBinary(50, 5, parts: 1);

        $this->purge()
            ->expectsOutputToContain('Scanned 0 collections, deleted 0 hopeless (age >= 120 min); cursor 3 of 5. mode=incremental high_water=3')
            ->assertSuccessful();
        $this->assertSame([1, 2, 3, 4, 5], $this->ids());

        $this->travel(30)->minutes();
        $this->purge()
            ->expectsOutputToContain('deleted 2 hopeless (age >= 120 min); cursor 5 of 5. mode=incremental high_water=5')
            ->assertSuccessful();
        $this->assertSame([1, 2, 3], $this->ids());
    }

    public function test_shards_keep_their_own_marks_and_accept_the_config_form(): void
    {
        config(['nntmux.hopeless_purge_shard' => ' 1 / 3 ']);
        $this->seedRange(1, 6, hopeless: true);

        $this->purge()->expectsOutputToContain('in shard-1-of-3')->assertSuccessful();

        $this->assertSame([2, 3, 5, 6], $this->ids());
        $store = Cache::store('array');
        $this->assertSame(6, (int) $store->get(self::KEY.':shard-1-of-3'.PurgeHopelessCollections::HIGH_WATER_SUFFIX));
        $this->assertNull($store->get(self::KEY.PurgeHopelessCollections::HIGH_WATER_SUFFIX));

        $this->purge(['--shard' => '0/3'])->assertSuccessful();
        $this->assertSame([2, 5], $this->ids());
    }

    public function test_shard_parsing_is_unchanged(): void
    {
        $shard = HopelessPurgeShard::parse('2/3');
        $this->assertNotNull($shard);
        $this->assertSame([2, 3, 'shard-2-of-3'], [$shard->index, $shard->count, $shard->suffix()]);
        $this->assertNull(HopelessPurgeShard::parse('  '));

        $this->expectException(InvalidArgumentException::class);
        HopelessPurgeShard::parse('3/3');
    }

    public function test_full_sweep_interval_env_is_parsed_tolerantly(): void
    {
        foreach (['' => 60, 'abc' => 60, '15' => 15, '0' => 0, '-5' => 0] as $env => $expected) {
            putenv('NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES='.$env);
            $_ENV['NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES'] = $_SERVER['NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES'] = $env;
            $config = require base_path('config/nntmux.php');
            $this->assertSame($expected, $config['hopeless_purge_full_sweep_minutes'], "env [{$env}]");
        }
        putenv('NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES');
        unset($_ENV['NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES'], $_SERVER['NNTMUX_HOPELESS_PURGE_FULL_SWEEP_MINUTES']);
    }

    /**
     * @param  array<string, int|string>  $options
     */
    private function purge(array $options = []): mixed
    {
        return $this->artisan('nntmux:purge-hopeless-collections', ['--age-minutes' => 120, ...$options]);
    }

    private function mark(): int
    {
        return (int) Cache::store('array')->get(self::KEY.PurgeHopelessCollections::HIGH_WATER_SUFFIX);
    }

    private function seedRange(int $from, int $to, bool $hopeless): void
    {
        foreach (range($from, $to) as $id) {
            $this->seedCollection($id, minutesOld: 180);
            $this->seedBinary($id * 10, $id, parts: $hopeless ? 1 : 3);
        }
    }

    /** @return list<int> */
    private function ids(): array
    {
        return DB::table('collections')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function seedCollection(int $id, int $minutesOld): void
    {
        $at = now()->subMinutes($minutesOld)->format('Y-m-d H:i:s');
        DB::table('collections')->insert([
            'id' => $id,
            'subject' => '"Rand'.$id.'" yEnc',
            'date' => $at,
            'dateadded' => $at,
            'groups_id' => 5,
            'totalfiles' => 1,
            'filecheck' => CollectionFileCheckStatus::Default->value,
            'collectionhash' => 'collection-'.$id,
            'releases_id' => null,
        ]);
    }

    private function seedBinary(int $id, int $collectionId, int $parts): void
    {
        DB::table('binaries')->insert([
            'id' => $id,
            'collections_id' => $collectionId,
            'currentparts' => $parts,
            'totalparts' => 6655,
        ]);
        for ($p = 1; $p <= $parts; $p++) {
            DB::table('parts')->insert(['binaries_id' => $id, 'number' => $id * 1000 + $p, 'partnumber' => $p]);
        }
    }

    private function createTables(): void
    {
        // Resolving console commands boots services that read settings.
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->text('value')->nullable();
        });
        Schema::create('collections', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('subject')->default('');
            $table->string('fromname')->default('');
            $table->dateTime('date')->nullable();
            $table->dateTime('dateadded')->nullable();
            $table->text('xref')->nullable();
            $table->unsignedInteger('groups_id')->default(0);
            $table->unsignedInteger('totalfiles')->default(0);
            $table->unsignedBigInteger('filesize')->default(0);
            $table->tinyInteger('filecheck')->default(0);
            $table->string('collectionhash')->default('0');
            $table->integer('collection_regexes_id')->default(0);
            $table->integer('releases_id')->nullable();
            $table->string('noise', 64)->default('');
        });
        Schema::create('binaries', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name', 1000)->default('');
            $table->unsignedInteger('collections_id')->default(0);
            $table->unsignedInteger('currentparts')->default(0);
            $table->unsignedInteger('totalparts')->default(0);
            $table->tinyInteger('partcheck')->default(0);
            $table->unsignedInteger('filenumber')->default(0);
            $table->unsignedBigInteger('partsize')->default(0);
        });
        Schema::create('parts', function (Blueprint $table): void {
            $table->unsignedBigInteger('binaries_id');
            $table->string('messageid')->default('');
            $table->unsignedBigInteger('number');
            $table->unsignedInteger('partnumber')->default(0);
            $table->unsignedInteger('size')->default(0);
            $table->primary(['binaries_id', 'number']);
        });
    }
}
