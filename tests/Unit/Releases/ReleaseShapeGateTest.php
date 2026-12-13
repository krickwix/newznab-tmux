<?php

declare(strict_types=1);

namespace Tests\Unit\Releases;

use App\Services\Distributed\DistributedJobCatalog;
use App\Services\Metrics\DistributedWorkerTelemetry;
use App\Services\Metrics\NntmuxPrometheusMetrics;
use App\Services\Metrics\SplitCollectionTelemetry;
use App\Services\ReleaseProcessingService;
use App\Services\Releases\ReleaseShapeGate;
use App\Services\Releases\ReleaseShapeGateTelemetry;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\TestCase;

final class ReleaseShapeGateTest extends TestCase
{
    use ReadyCollectionFixtures;

    /** Production samples (2026-12-13, alt.binaries.boneless). */
    private const string HEX_POSTER = 'c7dffcec3301@c001834908d0.invalid';

    private const string HEX_SUBJECT = '[001/001] "7debca608707bbc1.bin" yEnc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootReadyCollectionFixtures();
    }

    public function test_shape_predicate_matches_production_samples(): void
    {
        $gate = new ReleaseShapeGate('enforce', ['alt.binaries.boneless'], 1048576, new ReleaseShapeGateTelemetry);

        self::assertTrue($gate->matchesShape(self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172));
        self::assertTrue($gate->matchesShape('e99cd4284895@66424b1e0706.invalid', '[001/001] "f0fe54c656393975.bin" yEnc', 1, 309622));
        self::assertTrue($gate->matchesShape(self::HEX_POSTER, '[1/1] "7debca608707bbc1.bin" yEnc (1/1)', 0, 755869));
    }

    public function test_shape_predicate_rejects_near_misses(): void
    {
        $gate = new ReleaseShapeGate('enforce', ['alt.binaries.boneless'], 1048576, new ReleaseShapeGateTelemetry);

        // multi-file post from the same hex poster
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, '[001/002] "dc924ad876c14e4a.bin" yEnc', 2, 2000));
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, self::HEX_SUBJECT, 2, 2000));
        // real-looking posters seen with single small files in boneless
        self::assertFalse($gate->matchesShape('yEncBin@Poster.com', '"173254988.bin" yEnc', 1, 710729));
        self::assertFalse($gate->matchesShape('wg5f/lls@mepg1pm9.com', '"21a2a0929487ce492b5b24c75ff40db8" yEnc', 1, 3542));
        self::assertFalse($gate->matchesShape('14fe53ef04 <14fe53ef04@cb0b1e6e6a.com>', self::HEX_SUBJECT, 1, 2000));
        // size bounds
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, self::HEX_SUBJECT, 1, 1048576));
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, self::HEX_SUBJECT, 1, 0));
        // subject variants
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, '[001/001] "7debca608707bbc1.rar" yEnc', 1, 2000));
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, '[001/001] "7debca608707bbc.bin" yEnc', 1, 2000));
        self::assertFalse($gate->matchesShape(self::HEX_POSTER, 'Real.Release.2026 [001/001] "7debca608707bbc1.bin" yEnc', 1, 2000));
    }

    public function test_mode_is_parsed_tolerantly(): void
    {
        self::assertSame('shadow', ReleaseShapeGate::normalizeMode(''));
        self::assertSame('shadow', ReleaseShapeGate::normalizeMode('bogus'));
        self::assertSame('enforce', ReleaseShapeGate::normalizeMode(' ENFORCE '));
        self::assertSame('off', ReleaseShapeGate::normalizeMode('off'));
    }

    public function test_enforce_rejects_matches_through_the_existing_delete_path(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);
        $this->seedReadyCollection(2, self::BONELESS, self::HEX_POSTER, '[001/002] "dc924ad876c14e4a.bin" yEnc', 2, 4000);
        $this->seedReadyCollection(3, self::BONELESS, 'yEncBin@Poster.com', '"173254988.bin" yEnc', 1, 710729);
        $this->seedReadyCollection(4, self::BONELESS, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2 * 1048576);
        $this->seedReadyCollection(5, self::BONELESS, 'Poster <real@example.com>', 'Some.Show.S01E01 [01/40] - "a.rar" yEnc', 40, 900000000);

        $kept = $this->service('enforce')->filterReadyCollectionIds(self::BONELESS, [1, 2, 3, 4, 5]);

        self::assertSame([2, 3, 4, 5], $kept);
        self::assertNull(DB::table('collections')->where('id', 1)->first());
        self::assertSame(0, DB::table('binaries')->where('collections_id', 1)->count());
        self::assertSame(0, DB::table('parts')->where('binaries_id', 1001)->count());
        self::assertSame(4, DB::table('collections')->count());
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 1]], $this->counts(['alt.binaries.boneless']));
    }

    public function test_shadow_counts_but_keeps_everything(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);
        $this->seedReadyCollection(2, self::BONELESS, 'e99cd4284895@66424b1e0706.invalid', '[001/001] "309f7723491b22f9.bin" yEnc', 1, 1856);

        $kept = $this->service('shadow')->filterReadyCollectionIds(self::BONELESS, [1, 2]);

        self::assertSame([1, 2], $kept);
        self::assertSame(2, DB::table('collections')->count());
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 2, 'enforce' => 0]], $this->counts(['alt.binaries.boneless']));
    }

    public function test_off_neither_counts_nor_rejects(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);

        $kept = $this->service('off')->filterReadyCollectionIds(self::BONELESS, [1]);

        self::assertSame([1], $kept);
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 0]], $this->counts(['alt.binaries.boneless']));
    }

    public function test_groups_outside_the_allowlist_are_only_counted_as_other(): void
    {
        $this->seedReadyCollection(1, self::OTHER, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);

        $kept = $this->service('enforce')->filterReadyCollectionIds(self::OTHER, [1]);

        self::assertSame([1], $kept);
        self::assertSame(['other' => ['shadow' => 1, 'enforce' => 0]], $this->counts(['other']));
    }

    public function test_null_group_slice_resolves_each_collection_group(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);
        $this->seedReadyCollection(2, self::OTHER, self::HEX_POSTER, self::HEX_SUBJECT, 1, 2172);

        $kept = $this->service('enforce')->filterReadyCollectionIds(null, [1, 2]);

        self::assertSame([2], $kept);
    }

    public function test_exporter_renders_bounded_counter_per_rule(): void
    {
        $telemetry = new ReleaseShapeGateTelemetry;
        $telemetry->record('alt.binaries.boneless', 'enforce', 2400);
        $telemetry->record('other', 'shadow', 3);
        $telemetry->record('alt.binaries.boneless', 'made_up', 9);
        $telemetry->record('alt.binaries.boneless', 'shadow', 7, ReleaseShapeGateTelemetry::RULE_POSTER_RAR);
        $telemetry->record('alt.binaries.boneless', 'shadow', 5, 'made_up_rule');

        $metrics = new NntmuxPrometheusMetrics(
            new DistributedWorkerTelemetry,
            new DistributedJobCatalog,
            new SplitCollectionTelemetry,
            releaseShapeGateTelemetry: $telemetry,
        );
        $method = (new ReflectionClass($metrics))->getMethod('releaseShapeGateTelemetryMetrics');
        $output = implode("\n", $method->invoke($metrics));

        self::assertStringContainsString('nntmux_release_shape_gate_telemetry_available 1', $output);
        self::assertStringContainsString('nntmux_release_shape_gate_total{group="alt.binaries.boneless",mode="enforce",rule="hex_single"} 2400', $output);
        self::assertStringContainsString('nntmux_release_shape_gate_total{group="alt.binaries.boneless",mode="shadow",rule="hex_single"} 0', $output);
        self::assertStringContainsString('nntmux_release_shape_gate_total{group="other",mode="shadow",rule="hex_single"} 3', $output);
        self::assertStringContainsString('nntmux_release_shape_gate_total{group="alt.binaries.boneless",mode="shadow",rule="poster_rar"} 7', $output);
        self::assertStringContainsString('nntmux_release_shape_gate_total{group="other",mode="shadow",rule="poster_rar"} 0', $output);
        self::assertStringNotContainsString('made_up', $output);
        self::assertSame(8, substr_count($output, "\nnntmux_release_shape_gate_total{"));
    }

    private function service(string $mode): ReleaseProcessingService
    {
        $service = new ReleaseProcessingService(
            releaseShapeGate: new ReleaseShapeGate($mode, ['alt.binaries.boneless'], 1048576, new ReleaseShapeGateTelemetry),
        );
        $service->setEchoCLI(false);

        return $service;
    }

    /**
     * @param  list<string>  $groups
     * @return array<string, array<string, int>>
     */
    private function counts(array $groups): array
    {
        return (new ReleaseShapeGateTelemetry)->snapshot($groups)['groups'];
    }
}
