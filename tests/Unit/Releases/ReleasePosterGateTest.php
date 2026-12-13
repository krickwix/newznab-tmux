<?php

declare(strict_types=1);

namespace Tests\Unit\Releases;

use App\Services\ReleaseProcessingService;
use App\Services\Releases\ReleaseShapeGate;
use App\Services\Releases\ReleaseShapeGateTelemetry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ReleaseShapeGate rule poster_rar (audit it9): passworded rar sets from
 * three poster classes in alt.binaries.boneless.
 */
final class ReleasePosterGateTest extends TestCase
{
    use ReadyCollectionFixtures;

    private const string POSTER_A = 'house-of-usenet.com@ngPost.com';

    private const string SUBJECT_A = '[25/71] "UHl36.part25.rar" yEnc';

    private const string POSTER_B = '4845cEEd <ce0a5BDe@dB53a9D1.Bb>';

    private const string SUBJECT_B = '[02/14] - "a3F9c0B1d2E4f5A6b7C8d9E0f1A2b3.part1.rar" yEnc';

    private const string POSTER_C = '9f8e7d6c <0a1b2c3d4e5f@a1b2c3d4e5.net>';

    private const string SUBJECT_C = '"0123456789abcdef.part01.rar" yEnc';

    /** The random-poster ngPost uploads the audit lists as kept (79 ok / 11 pw in 24 h). */
    private const string NGPOST_RANDOM = 'Xk3mP9qL2vR7t@ngPost.com';

    private const string NGPOST_SUBJECT = '[01/40] "Ab3dE5gH7jK9mN1pQ.part01.rar" yEnc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootReadyCollectionFixtures();
    }

    public function test_every_class_matches_its_production_shape(): void
    {
        $gate = $this->gate('enforce');

        self::assertSame('A', $gate->matchPosterClass(self::POSTER_A, self::SUBJECT_A));
        self::assertSame('A', $gate->matchPosterClass(self::POSTER_A, '[01/99] "OLNeB.part001.rar" yEnc'));
        self::assertSame('B', $gate->matchPosterClass(self::POSTER_B, self::SUBJECT_B));
        self::assertSame('B', $gate->matchPosterClass('ABCDEF01 <abcdef01@00112233.com>', '[1/1] - "x.vol00+01.par2" yEnc'));
        self::assertSame('C', $gate->matchPosterClass(self::POSTER_C, self::SUBJECT_C));
        self::assertSame('C', $gate->matchPosterClass(self::POSTER_C, '[03/11] "0123456789abcdef.part03.rar" yEnc (1/80)'));
    }

    public function test_random_ngpost_posters_are_never_matched(): void
    {
        $gate = $this->gate('enforce');

        foreach ([
            self::NGPOST_RANDOM,
            'aB3dE5gH7jK9m@ngPost.com',
            'house-of-usenet.com@ngPost.co',
            'House-of-usenet.com@ngPost.com',
            'xhouse-of-usenet.com@ngPost.com',
            'house-of-usenet.com@ngPost.com.evil',
            "house-of-usenet.com@ngPost.com\n",
            'house-of-usenet.com@ngpost.com',
            'house-of-usenet.com <house-of-usenet.com@ngPost.com>',
        ] as $poster) {
            self::assertNull($gate->matchPosterClass($poster, self::NGPOST_SUBJECT), $poster);
        }
    }

    public function test_near_miss_structured_posters_are_not_matched(): void
    {
        $gate = $this->gate('enforce');

        foreach ([
            '4845cEEd9 <ce0a5BDe@dB53a9D1.Bb>',     // B: 9-char name
            '4845cEEd <ce0a5BDe@dB53a9D1.Bbbb>',    // B: 4-char tld
            '4845cEEg <ce0a5BDe@dB53a9D1.Bb>',      // B: non-hex
            '4845cEEd <ce0a5BDe@dB53a9D1.Bb> ',     // B: trailing space
            '9F8E7D6C <0a1b2c3d4e5f@a1b2c3d4e5.net>', // C: upper-case name and wrong shape for B
            '9f8e7d6c <0a1b2c3d4e5f@a1b2c3d4e5.com>', // C: only .net was validated
            '9f8e7d6c <0a1b2c3d4e5@a1b2c3d4e5.net>',  // C: 11-char local part
            '14fe53ef04 <14fe53ef04@cb0b1e6e6a.com>', // seen in boneless, kept
            'c7dffcec3301@c001834908d0.invalid',      // hex_single poster
            'Poster <real@example.com>',
        ] as $poster) {
            self::assertNull($gate->matchPosterClass($poster, self::SUBJECT_C), $poster);
        }
    }

    public function test_non_archive_subjects_are_not_matched(): void
    {
        $gate = $this->gate('enforce');

        foreach ([
            '[01/10] "UHl36.mkv" yEnc',
            '[01/10] "UHl36.nfo" yEnc',
            '[01/10] "UHl36.part01.rar.txt" yEnc',
            '[01/10] "UHl36.bin" yEnc',
            'UHl36.part01.rar yEnc',
            'Real.Release.2026 [01/10] - "UHl36.part01.rar" yEnc',
            '[01/10] "UHl36.part01.rar"',
        ] as $subject) {
            self::assertNull($gate->matchPosterClass(self::POSTER_A, $subject), $subject);
            self::assertNull($gate->matchPosterClass(self::POSTER_B, $subject), $subject);
        }
    }

    public function test_enforce_rejects_every_class_through_the_existing_delete_path_without_a_size_cap(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::POSTER_A, self::SUBJECT_A, 71, 210 * 1024 ** 3);
        $this->seedReadyCollection(2, self::BONELESS, self::POSTER_B, self::SUBJECT_B, 14, 110 * 1024 ** 3);
        $this->seedReadyCollection(3, self::BONELESS, self::POSTER_C, self::SUBJECT_C, 138, 68 * 1024 ** 3);
        $this->seedReadyCollection(4, self::BONELESS, self::NGPOST_RANDOM, self::NGPOST_SUBJECT, 40, 2 * 1024 ** 3);
        $this->seedReadyCollection(5, self::BONELESS, self::POSTER_A, '[01/10] "UHl36.mkv" yEnc', 10, 900000000);

        $kept = $this->service('enforce')->filterReadyCollectionIds(self::BONELESS, [1, 2, 3, 4, 5]);

        self::assertSame([4, 5], $kept);
        self::assertSame([4, 5], DB::table('collections')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        self::assertSame(0, DB::table('binaries')->whereIn('collections_id', [1, 2, 3])->count());
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 3]], $this->posterCounts(['alt.binaries.boneless']));
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 0]], $this->hexCounts(['alt.binaries.boneless']));
    }

    public function test_shadow_counts_but_keeps_everything(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::POSTER_A, self::SUBJECT_A, 71, 5 * 1024 ** 3);
        $this->seedReadyCollection(2, self::BONELESS, self::POSTER_C, self::SUBJECT_C, 11, 2 * 1024 ** 3);
        $this->seedReadyCollection(3, self::BONELESS, self::NGPOST_RANDOM, self::NGPOST_SUBJECT, 40, 1024 ** 3);

        $kept = $this->service('shadow')->filterReadyCollectionIds(self::BONELESS, [1, 2, 3]);

        self::assertSame([1, 2, 3], $kept);
        self::assertSame(3, DB::table('collections')->count());
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 2, 'enforce' => 0]], $this->posterCounts(['alt.binaries.boneless']));
    }

    public function test_off_neither_queries_counts_nor_rejects(): void
    {
        $this->seedReadyCollection(1, self::BONELESS, self::POSTER_A, self::SUBJECT_A, 71, 5 * 1024 ** 3);
        $gate = new ReleaseShapeGate('off', ['alt.binaries.boneless'], 1048576, new ReleaseShapeGateTelemetry, 'off', ['alt.binaries.boneless'], ['A', 'B', 'C']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        self::assertSame([], $gate->reject([1]));
        self::assertSame([], DB::getQueryLog());

        $kept = $this->service('off')->filterReadyCollectionIds(self::BONELESS, [1]);

        self::assertSame([1], $kept);
        self::assertSame(['alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 0]], $this->posterCounts(['alt.binaries.boneless']));
    }

    public function test_groups_outside_the_allowlist_are_only_counted_as_other(): void
    {
        $this->seedReadyCollection(1, self::OTHER, self::POSTER_A, self::SUBJECT_A, 71, 5 * 1024 ** 3);
        $this->seedReadyCollection(2, self::BONELESS, self::POSTER_B, self::SUBJECT_B, 14, 5 * 1024 ** 3);

        $kept = $this->service('enforce')->filterReadyCollectionIds(null, [1, 2]);

        self::assertSame([1], $kept);
        self::assertSame([
            'alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 1],
            'other' => ['shadow' => 1, 'enforce' => 0],
        ], $this->posterCounts(['alt.binaries.boneless', 'other']));
    }

    public function test_classes_config_selects_the_active_classes(): void
    {
        self::assertSame(['A', 'C'], ReleaseShapeGate::normalizeClasses([' c ', 'a', 'x', 'A']));
        self::assertSame([], ReleaseShapeGate::normalizeClasses(['none']));

        config(['nntmux.release_poster_gate_mode' => 'enforce', 'nntmux.release_poster_gate_classes' => ['B']]);
        $gate = new ReleaseShapeGate;
        self::assertSame('enforce', $gate->posterMode());
        self::assertSame(['B'], $gate->posterClasses());
        self::assertNull($gate->matchPosterClass(self::POSTER_A, self::SUBJECT_A));
        self::assertSame('B', $gate->matchPosterClass(self::POSTER_B, self::SUBJECT_B));
        self::assertNull($gate->matchPosterClass(self::POSTER_C, self::SUBJECT_C));

        $this->seedReadyCollection(1, self::BONELESS, self::POSTER_A, self::SUBJECT_A, 71, 5 * 1024 ** 3);
        $this->seedReadyCollection(2, self::BONELESS, self::POSTER_B, self::SUBJECT_B, 14, 5 * 1024 ** 3);
        self::assertSame([2], $gate->reject([1, 2]));

        config(['nntmux.release_poster_gate_classes' => []]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        self::assertSame([], (new ReleaseShapeGate('off'))->reject([1, 2]));
        self::assertSame([], DB::getQueryLog());
    }

    public function test_config_parses_the_poster_gate_envs(): void
    {
        $defaults = $this->configWithEnv([
            'NNTMUX_RELEASE_POSTER_GATE_MODE' => null,
            'NNTMUX_RELEASE_POSTER_GATE_GROUPS' => null,
            'NNTMUX_RELEASE_POSTER_GATE_CLASSES' => null,
        ]);
        self::assertSame('shadow', $defaults['release_poster_gate_mode']);
        self::assertSame(['alt.binaries.boneless'], $defaults['release_poster_gate_groups']);
        self::assertSame(['A', 'B', 'C'], $defaults['release_poster_gate_classes']);

        $set = $this->configWithEnv([
            'NNTMUX_RELEASE_POSTER_GATE_MODE' => ' Enforce ',
            'NNTMUX_RELEASE_POSTER_GATE_GROUPS' => 'alt.binaries.Boneless, alt.binaries.x',
            'NNTMUX_RELEASE_POSTER_GATE_CLASSES' => 'a, c',
        ]);
        self::assertSame('enforce', $set['release_poster_gate_mode']);
        self::assertSame(['alt.binaries.boneless', 'alt.binaries.x'], $set['release_poster_gate_groups']);
        self::assertSame(['A', 'C'], $set['release_poster_gate_classes']);
    }

    private function gate(string $posterMode): ReleaseShapeGate
    {
        return new ReleaseShapeGate('shadow', ['alt.binaries.boneless'], 1048576, new ReleaseShapeGateTelemetry, $posterMode, ['alt.binaries.boneless'], ['A', 'B', 'C']);
    }

    private function service(string $posterMode): ReleaseProcessingService
    {
        $service = new ReleaseProcessingService(
            releaseShapeGate: $this->gate($posterMode),
        );
        $service->setEchoCLI(false);

        return $service;
    }

    /**
     * @param  list<string>  $groups
     * @return array<string, array<string, int>>
     */
    private function posterCounts(array $groups): array
    {
        return (new ReleaseShapeGateTelemetry)->snapshot($groups, ReleaseShapeGateTelemetry::RULE_POSTER_RAR)['groups'];
    }

    /**
     * @param  list<string>  $groups
     * @return array<string, array<string, int>>
     */
    private function hexCounts(array $groups): array
    {
        return (new ReleaseShapeGateTelemetry)->snapshot($groups)['groups'];
    }

    /**
     * @param  array<string, string|null>  $env
     * @return array<string, mixed>
     */
    private function configWithEnv(array $env): array
    {
        $saved = [];
        foreach ($env as $name => $value) {
            $saved[$name] = getenv($name);
            if ($value === null) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name.'='.$value);
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }

        try {
            return require config_path('nntmux.php');
        } finally {
            foreach ($saved as $name => $value) {
                if ($value === false) {
                    putenv($name);
                    unset($_ENV[$name], $_SERVER[$name]);
                } else {
                    putenv($name.'='.$value);
                    $_ENV[$name] = $_SERVER[$name] = $value;
                }
            }
        }
    }
}
