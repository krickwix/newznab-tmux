<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\JunkShapeDetector;
use App\Services\BlacklistService;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Shapes seen on prod alt.binaries.boneless (2026-12-13 03:50 UTC), after
 * the poster_slot rule went to enforce:
 * A (sha1_subject): `e28b67af0f35bfa386a8d01de873c1f02615446f yEnc (x/10)`,
 *   a new sha1 on every article, 3 posters, ~9k/min.
 * B (rotating_slot): `[022/31275] "a915f32e04d7b977.bin" yEnc (x/31275)` from
 *   `374980ec55a5@3edf10f5ee45.invalid`, a new slot and name on every article.
 */
class JunkShapeFilterTest extends TestCase
{
    private int $article = 166207901000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
    }

    public function test_sha1_subject_junk_is_flagged_whatever_the_poster(): void
    {
        $headers = [];
        for ($i = 0; $i < 12; $i++) {
            // Random From per article: the key must not depend on the poster.
            $headers[] = $this->header('p'.$i.' <'.bin2hex(random_bytes(6)).'@x'.$i.'.nzze>', sha1(random_bytes(8)).' yEnc ('.random_int(1, 10).'/10)');
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_SHADOW, HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered'], 'poster_slot does not see this shape');
        self::assertSame(12, $result['junkShapesFiltered']);
        self::assertSame(12, $result['junkDropped']);
        self::assertSame(['sha1_subject' => 12], $result['junkFilteredByRule']);
        self::assertSame('enforce', $result['junkShapesMode']);
        self::assertCount(0, $result['headers']);
        self::assertSame(array_column($headers, 'Number'), $result['received'], 'dropped articles stay received');
    }

    public function test_rotating_slot_bin_junk_is_flagged(): void
    {
        $headers = $this->rotating(15, '374980ec55a5@3edf10f5ee45.invalid', 31275);

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered'], 'one name per (poster, slot, parts) key: poster_slot misses it');
        self::assertSame(15, $result['junkShapesFiltered']);
        self::assertSame(['rotating_slot' => 15], $result['junkFilteredByRule']);
        self::assertCount(0, $result['headers']);
    }

    public function test_real_multi_part_releases_from_boneless_are_kept(): void
    {
        $headers = [];
        // Twelve rar volumes of one post: same poster, [k/52], 150 parts each.
        for ($file = 1; $file <= 12; $file++) {
            $headers = array_merge($headers, $this->realFile('GekuYfTasseky@ngPost.com', $file, 52, \sprintf('GjnqrZSbIbZdwhe7K.part%02d.rar', $file), 150, 6));
        }
        // Batch edge: eleven more volumes with one article each (singletons).
        for ($file = 13; $file <= 23; $file++) {
            $headers = array_merge($headers, $this->realFile('GekuYfTasseky@ngPost.com', $file, 52, \sprintf('GjnqrZSbIbZdwhe7K.part%02d.rar', $file), 150, 1));
        }
        // An obfuscated post whose files are named by sha1, several parts each.
        for ($file = 1; $file <= 12; $file++) {
            $name = sha1('file'.$file);
            for ($part = 1; $part <= 4; $part++) {
                $headers[] = $this->header('Qjsqfjw <xBhz7vLpOAepek5@BtwUI3ENl.yyql>', $name.' yEnc ('.$part.'/40)');
            }
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertSame(0, $result['junkShapesFiltered'], '11 edge singletons of 83 articles stay under the 0.9 ratio');
        self::assertCount(\count($headers), $result['headers']);
    }

    public function test_single_part_files_are_never_flagged_by_any_rule(): void
    {
        $headers = [];
        for ($i = 0; $i < 30; $i++) {
            $headers[] = $this->header('02bc37d8412c@d3b11c3a9f01.invalid', \sprintf('[%03d/%03d] "%s.bin" yEnc (1/1)', $i + 1, 30, bin2hex(random_bytes(8))));
            $headers[] = $this->header('ayhzb6qs <jkk021xittp6jcu@d1bcvmj4.nzze>', sha1(random_bytes(8)).' yEnc (1/1)');
        }

        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 2, null, null, HeaderParser::JUNK_FILTER_ENFORCE, new JunkShapeDetector(2, 0.5));
        $result = $parser->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertSame(0, $result['junkShapesFiltered']);
        self::assertCount(60, $result['headers']);
    }

    public function test_shapes_mode_is_independent_of_the_poster_slot_mode(): void
    {
        $headers = array_merge(
            $this->bob(7),
            $this->rotating(12, '40d4d0172f69@7b428e224940.invalid', 27245),
        );

        // poster_slot enforces, shapes shadow: only bob's articles go.
        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, HeaderParser::JUNK_FILTER_SHADOW)->parse($headers, 'alt.binaries.boneless');
        self::assertSame(['poster_slot' => 7, 'rotating_slot' => 12], $result['junkFilteredByRule']);
        self::assertSame(7, $result['junkDropped']);
        self::assertCount(12, $result['headers']);

        // shapes off: not even counted.
        $off = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, HeaderParser::JUNK_FILTER_OFF)->parse($headers, 'alt.binaries.boneless');
        self::assertSame(['poster_slot' => 7], $off['junkFilteredByRule']);
        self::assertSame(0, $off['junkShapesFiltered']);
        self::assertCount(12, $off['headers']);

        // poster_slot off, shapes enforce: the shape rules run on their own.
        $shapesOnly = $this->parser(HeaderParser::JUNK_FILTER_OFF, HeaderParser::JUNK_FILTER_ENFORCE)->parse($this->rotating(12, '40d4d0172f69@7b428e224940.invalid', 27245), 'alt.binaries.boneless');
        self::assertSame(12, $shapesOnly['junkDropped']);
        self::assertCount(0, $shapesOnly['headers']);
    }

    public function test_shapes_enforce_degrades_to_shadow_outside_the_allowlist_and_skips_part_repair(): void
    {
        $headers = $this->rotating(12, '374980ec55a5@3edf10f5ee45.invalid', 31275);
        $parser = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE, HeaderParser::JUNK_FILTER_ENFORCE);

        $other = $parser->parse($headers, 'alt.binaries.hdtv.x264');
        self::assertSame('shadow', $other['junkShapesMode']);
        self::assertSame(12, $other['junkShapesFiltered']);
        self::assertSame(0, $other['junkDropped']);
        self::assertCount(12, $other['headers']);

        $parser->reset();
        $repair = $parser->parse($headers, 'alt.binaries.boneless', true, array_map('intval', array_column($headers, 'Number')));
        self::assertSame(0, $repair['junkShapesFiltered']);
        self::assertCount(12, $repair['headers']);
    }

    public function test_poster_slot_articles_are_not_counted_again_by_rotating_slot(): void
    {
        // bob's shape also fits (poster, N, parts); the shape rules only see
        // what poster_slot left, so the rule series do not overlap.
        $result = $this->parser(HeaderParser::JUNK_FILTER_SHADOW, HeaderParser::JUNK_FILTER_SHADOW)->parse($this->bob(20), 'alt.binaries.boneless');

        self::assertSame(['poster_slot' => 20], $result['junkFilteredByRule']);
        self::assertSame(0, $result['junkShapesFiltered']);
    }

    public function test_telemetry_counts_each_rule_under_its_own_label(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            if ($event->message === 'ingest junk shape filter') {
                $logged[] = $event->context;
            }
        });
        $telemetry = new IngestJunkFilterTelemetry;
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, ['alt.binaries.boneless'], $telemetry, HeaderParser::JUNK_FILTER_SHADOW);

        $sha1 = [];
        for ($i = 0; $i < 11; $i++) {
            $sha1[] = $this->header('yta1gekyoyy <ngozh241@gzu2k.edw>', sha1(random_bytes(8)).' yEnc (3/10)');
        }
        $parser->parse(array_merge($this->bob(6), $this->rotating(10, '374980ec55a5@3edf10f5ee45.invalid', 31275), $sha1), 'alt.binaries.boneless');

        $snapshot = $telemetry->snapshot(['alt.binaries.boneless', 'other']);
        self::assertSame(['shadow' => 0, 'enforce' => 6], $snapshot['groups']['alt.binaries.boneless'], 'legacy poster_slot series unchanged');
        self::assertSame(['shadow' => 10, 'enforce' => 0], $snapshot['rules']['rotating_slot']['alt.binaries.boneless']);
        self::assertSame(['shadow' => 11, 'enforce' => 0], $snapshot['rules']['sha1_subject']['alt.binaries.boneless']);
        self::assertSame(['poster_slot', 'sha1_subject', 'rotating_slot', 'invalid_poster_bigset'], array_keys($snapshot['rules']));
        self::assertFalse($telemetry->record('alt.binaries.boneless', 'shadow', 1, 'made_up_rule'), 'rule label is bounded');

        self::assertCount(1, $logged);
        self::assertSame(['rotating_slot' => 10, 'sha1_subject' => 11], $logged[0]['rules']);
        self::assertSame(21, $logged[0]['would_drop']);
    }

    public function test_config_defaults_are_shadow_ten_and_ninety_percent(): void
    {
        self::assertSame('shadow', config('nntmux.ingest_junk_filter_shapes_mode'));
        self::assertSame(10, config('nntmux.ingest_junk_filter_shapes_min_names'));
        self::assertSame(0.9, config('nntmux.ingest_junk_filter_shapes_min_singleton_ratio'));
        // Below the default K of 10 nothing is flagged.
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_SHADOW, 5, null, null, ' bogus ');
        $result = $parser->parse($this->rotating(9, '374980ec55a5@3edf10f5ee45.invalid', 31275), 'alt.binaries.boneless');
        self::assertSame('shadow', $result['junkShapesMode'], 'unknown => shadow');
        self::assertSame(0, $result['junkShapesFiltered']);
    }

    private function parser(string $mode, string $shapesMode): HeaderParser
    {
        return new HeaderParser($this->noBlacklist(), null, $mode, 5, null, null, $shapesMode, new JunkShapeDetector(10, 0.9));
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

    /** @return list<array<string, mixed>> bob@home.com poster_slot junk */
    private function bob(int $count): array
    {
        $headers = [];
        for ($i = 0; $i < $count; $i++) {
            $headers[] = $this->header('bob@home.com', \sprintf('[16/62] "%s" yEnc (%d/1286)', bin2hex(random_bytes(16)), random_int(1, 1286)));
        }

        return $headers;
    }

    /** @return list<array<string, mixed>> */
    private function rotating(int $count, string $from, int $files): array
    {
        $headers = [];
        for ($i = 0; $i < $count; $i++) {
            $headers[] = $this->header($from, \sprintf('[%03d/%d] "%s.bin" yEnc (%d/%d)', $i + 1, $files, bin2hex(random_bytes(8)), random_int(1, $files), $files));
        }

        return $headers;
    }

    /** @return list<array<string, mixed>> */
    private function realFile(string $from, int $file, int $files, string $name, int $parts, int $articles): array
    {
        $headers = [];
        for ($part = 1; $part <= $articles; $part++) {
            $headers[] = $this->header($from, \sprintf('[%02d/%d] - "%s" yEnc (%d/%d)', $file, $files, $name, $part, $parts));
        }

        return $headers;
    }

    /** @return array<string, mixed> */
    private function header(string $from, string $subject): array
    {
        $number = $this->article++;

        return [
            'Number' => (string) $number,
            'Subject' => $subject,
            'From' => $from,
            'Date' => 'Sun, 13 Dec 2026 21:40:00 +0000',
            'Message-ID' => '<'.$number.'@example>',
            'Bytes' => 740000,
        ];
    }
}
