<?php

declare(strict_types=1);

namespace Tests\Unit\Binaries;

use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\BinariesService;
use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\JunkShapeDetector;
use App\Services\BlacklistService;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use App\Services\NNTP\NNTPService;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

/**
 * Flood seen on prod a.b.multimedia.aviation (usenet_groups 331) from
 * 2026-12-13 05:40 UTC, sampled read-only at 08:02 UTC:
 * subject `iFrpGQ9YY8sssCBY5KwKIvX7ZVKK yEnc (4971/7490)` (stored as
 * collection subject `<28 base62> yEnc`, binary 1 of 7490 parts, 740 KB),
 * poster `f1a25dc1faf5c104 <07131594e3eed4684f78865f320ac31f@invalid.invalid>`,
 * one poster per post (totals 39-7490 seen), ~5k collections/min.
 */
final class InvalidPosterBigsetFilterTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const AVIATION = 'a.b.multimedia.aviation';

    private const POSTER = 'f1a25dc1faf5c104 <07131594e3eed4684f78865f320ac31f@invalid.invalid>';

    private int $article = 355881700;

    protected function setUp(): void
    {
        parent::setUp();
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
    }

    public function test_aviation_flood_is_flagged_and_shadow_keeps_it(): void
    {
        $headers = $this->flood(50, self::POSTER, 7490);

        $result = $this->parser(HeaderParser::JUNK_FILTER_SHADOW)->parse($headers, self::AVIATION);

        self::assertSame(['invalid_poster_bigset' => 50], $result['junkFilteredByRule']);
        self::assertSame(50, $result['junkShapesFiltered']);
        self::assertSame(0, $result['junkDropped']);
        self::assertSame('shadow', $result['junkInvalidPosterMode']);
        self::assertCount(50, $result['headers']);
    }

    public function test_enforce_drops_the_flood_only_in_an_allowlisted_group(): void
    {
        $headers = $this->flood(40, '219c64746274128e <0a00b5f33f52c507210d66f1ad56d52a@invalid.invalid>', 1976);
        $telemetry = new IngestJunkFilterTelemetry;

        $allowlisted = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, [self::AVIATION, 'alt.binaries.boneless'], $telemetry);
        $result = $allowlisted->parse($headers, self::AVIATION);
        self::assertSame('enforce', $result['junkInvalidPosterMode']);
        self::assertSame(40, $result['junkDropped']);
        self::assertCount(0, $result['headers']);
        self::assertSame(array_column($headers, 'Number'), $result['received'], 'dropped articles stay received');

        $default = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, ['alt.binaries.boneless'], $telemetry);
        $other = $default->parse($headers, self::AVIATION);
        self::assertSame('shadow', $other['junkInvalidPosterMode'], 'enforce degrades outside the allowlist');
        self::assertSame(0, $other['junkDropped']);
        self::assertCount(40, $other['headers']);

        $snapshot = $telemetry->snapshot([self::AVIATION, 'other']);
        self::assertSame(['shadow' => 0, 'enforce' => 40], $snapshot['rules']['invalid_poster_bigset'][self::AVIATION]);
        self::assertSame(['shadow' => 40, 'enforce' => 0], $snapshot['rules']['invalid_poster_bigset']['other']);
    }

    public function test_own_mode_shadows_while_the_other_shape_rules_enforce(): void
    {
        // Live prod: SHAPES_MODE=enforce. The new rule must not inherit it.
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, [self::AVIATION], null, HeaderParser::JUNK_FILTER_ENFORCE, new JunkShapeDetector(10, 0.9, 100), HeaderParser::JUNK_FILTER_SHADOW);
        $result = $parser->parse($this->flood(30, self::POSTER, 7490), self::AVIATION);
        self::assertSame(['invalid_poster_bigset' => 30], $result['junkFilteredByRule']);
        self::assertSame(0, $result['junkDropped']);

        $off = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, [self::AVIATION], null, HeaderParser::JUNK_FILTER_ENFORCE, new JunkShapeDetector(10, 0.9, 100), HeaderParser::JUNK_FILTER_OFF);
        $result = $off->parse($this->flood(30, self::POSTER, 7490), self::AVIATION);
        self::assertSame([], $result['junkFilteredByRule']);
        self::assertSame(0, $result['junkShapesFiltered']);
    }

    public function test_real_aviation_boneless_and_teevee_posts_are_kept(): void
    {
        $headers = [];
        // A plain aviation post: named rar volumes, several parts each.
        for ($file = 1; $file <= 15; $file++) {
            for ($part = 1; $part <= 4; $part++) {
                $headers[] = $this->header('pilot <pilot@aviation.example>', \sprintf('[%02d/15] - "A320 cockpit approach LFPG.part%02d.rar" yEnc (%d/120)', $file, $file, $part));
            }
        }
        // An obfuscated boneless post with a token name and the same poster
        // form: the token repeats on every part, so the key has no singletons.
        for ($file = 1; $file <= 12; $file++) {
            $token = substr(str_repeat(bin2hex(random_bytes(16)), 2), 0, 28);
            for ($part = 1; $part <= 5; $part++) {
                $headers[] = $this->header(self::POSTER, $token.' yEnc ('.$part.'/2000)');
            }
        }
        // Batch edge of that post: three volumes with one article each.
        for ($file = 1; $file <= 3; $file++) {
            $headers[] = $this->header(self::POSTER, $this->token().' yEnc (1/2000)');
        }
        // teevee: real names, ngPost poster.
        for ($part = 1; $part <= 20; $part++) {
            $headers[] = $this->header('GekuYfTasseky@ngPost.com', '[1/9] - "Show.S01E02.1080p.WEB.h264.mkv" yEnc ('.$part.'/2400)');
        }
        // The boneless rotating_slot .invalid poster is a different form.
        for ($i = 0; $i < 12; $i++) {
            $headers[] = $this->header('374980ec55a5@3edf10f5ee45.invalid', $this->token().' yEnc (3/2000)');
        }

        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_OFF, 5, [self::AVIATION, 'alt.binaries.boneless'], null, HeaderParser::JUNK_FILTER_OFF, new JunkShapeDetector(10, 0.9, 100), HeaderParser::JUNK_FILTER_ENFORCE);
        foreach ([self::AVIATION, 'alt.binaries.boneless', 'alt.binaries.teevee'] as $group) {
            $parser->reset();
            $result = $parser->parse($headers, $group);
            self::assertSame(0, $result['junkShapesFiltered'], $group);
            self::assertCount(\count($headers), $result['headers'], $group);
        }
    }

    public function test_small_part_totals_and_single_articles_are_not_flagged(): void
    {
        $parser = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, [self::AVIATION]);

        $small = $parser->parse($this->flood(30, self::POSTER, 39), self::AVIATION);
        self::assertSame(0, $small['junkShapesFiltered'], 'below min parts (100)');

        $parser->reset();
        // The spammer's tp=1 stubs become cat-20 releases; J1 leaves them alone.
        $single = $parser->parse($this->flood(30, self::POSTER, 1), self::AVIATION);
        self::assertSame(0, $single['junkShapesFiltered']);

        $parser->reset();
        $few = $parser->parse($this->flood(9, self::POSTER, 7490), self::AVIATION);
        self::assertSame(0, $few['junkShapesFiltered'], 'below min names (10)');
    }

    public function test_config_defaults(): void
    {
        self::assertSame('shadow', config('nntmux.ingest_junk_filter_invalid_poster_mode'));
        self::assertSame(100, config('nntmux.ingest_junk_filter_invalid_poster_min_parts'));
        self::assertContains('invalid_poster_bigset', IngestJunkFilterTelemetry::RULES);
        self::assertSame(IngestJunkFilterTelemetry::RULES, array_merge([IngestJunkFilterTelemetry::RULE_POSTER_SLOT], JunkShapeDetector::RULES));
    }

    /**
     * group:update-headers (the batched small-group child) builds a plain
     * BinariesService per group and runs updateGroup() -> scan(), the same
     * scan() the big-group lanes use. A config-driven parser there must drop
     * the flood before storage.
     */
    public function test_the_filter_runs_in_scan_with_config_driven_modes(): void
    {
        config([
            'nntmux.ingest_junk_filter_invalid_poster_mode' => 'enforce',
            'nntmux.ingest_junk_filter_enforce_groups' => ['alt.binaries.boneless', self::AVIATION],
        ]);
        $headers = $this->flood(60, self::POSTER, 7490);
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getXOVER')->andReturn($headers);

        // Only the blacklist is stubbed (sqlite has no REGEXP); every mode,
        // threshold and allowlist comes from config, as in production.
        $service = new BinariesService(
            new BinariesConfig(partRepair: false, echoCli: false),
            new HeaderParser($this->noBlacklist()),
            nntp: $nntp,
        );
        $return = $service->scan(['id' => 331, 'name' => self::AVIATION, 'last_record' => 1, 'first_record' => 1], (int) $headers[0]['Number'], (int) end($headers)['Number']);

        self::assertFalse($service->lastFetchFailed());
        self::assertNotSame([], $return, 'the range is still reported, so the cursor advances');
        $snapshot = (new IngestJunkFilterTelemetry)->snapshot([self::AVIATION]);
        self::assertSame(60, $snapshot['rules']['invalid_poster_bigset'][self::AVIATION]['enforce']);

        $default = new BinariesService(new BinariesConfig(partRepair: false, echoCli: false), nntp: $nntp);
        $parser = (new \ReflectionProperty(BinariesService::class, 'headerParser'))->getValue($default);
        self::assertInstanceOf(HeaderParser::class, $parser);
        self::assertSame('enforce', $parser->junkInvalidPosterModeFor(self::AVIATION), 'default parser reads the config');
    }

    /** @param list<string> $enforceGroups */
    private function parser(string $mode, array $enforceGroups = ['alt.binaries.boneless'], ?IngestJunkFilterTelemetry $telemetry = null): HeaderParser
    {
        return new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, $enforceGroups, $telemetry, HeaderParser::JUNK_FILTER_ENFORCE, new JunkShapeDetector(10, 0.9, 100), $mode);
    }

    private function noBlacklist(): BlacklistService
    {
        return new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return false;
            }
        };
    }

    /** @return list<array<string, mixed>> */
    private function flood(int $count, string $from, int $parts): array
    {
        $headers = [];
        for ($i = 0; $i < $count; $i++) {
            $headers[] = $this->header($from, \sprintf('%s yEnc (%d/%d)', $this->token(), random_int(1, $parts), $parts));
        }

        return $headers;
    }

    private function token(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $token = '';
        for ($i = 0; $i < 28; $i++) {
            $token .= $alphabet[random_int(0, 61)];
        }

        return $token;
    }

    /** @return array<string, mixed> */
    private function header(string $from, string $subject): array
    {
        $number = $this->article++;

        return [
            'Number' => (string) $number,
            'Subject' => $subject,
            'From' => $from,
            'Date' => 'Sun, 13 Dec 2026 07:44:24 +0000',
            'Message-ID' => '<'.$number.'@example>',
            'Bytes' => 740315,
        ];
    }
}
