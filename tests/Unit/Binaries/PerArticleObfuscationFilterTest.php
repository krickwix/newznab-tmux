<?php

namespace Tests\Unit\Binaries;

use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\PerArticleObfuscationDetector;
use App\Services\BlacklistService;
use App\Services\Metrics\IngestJunkFilterTelemetry;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Batches are modelled on alt.binaries.boneless as seen on prod (2026-12-13):
 * junk = `[16/62] "<32 random chars>" yEnc (x/1286)` from bob@home.com with a
 * new name on every article; real = `[01/12] - "XT0oTtC5...7z.001" yEnc
 * (x/220)` from thoon, one name for all parts of a file.
 */
class PerArticleObfuscationFilterTest extends TestCase
{
    private int $article = 166107901000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['nntmux.distributed_lock_store' => 'array']);
        Cache::store('array')->flush();
    }

    public function test_single_article_hex_bin_bursts_are_never_flagged(): void
    {
        // Audit it2 J1: `<12hex>@<12hex>.invalid` posts ~30 one-part
        // `[001/001] "<hex>.bin" yEnc (1/1)` files in a burst. Each is
        // complete on arrival and becomes a cat-20 release.
        $headers = [];
        for ($i = 0; $i < 30; $i++) {
            $headers[] = $this->header('02bc37d8412c@d3b11c3a9f01.invalid', \sprintf('[001/001] "%s.bin" yEnc (1/1)', bin2hex(random_bytes(16))));
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertSame(0, $result['junkDropped']);
        self::assertCount(30, $result['headers']);
        $atFloor = (new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 2))->parse($headers, 'alt.binaries.boneless');
        self::assertSame(0, $atFloor['junkFiltered'], 'not even at the K=2 floor');
    }

    public function test_boneless_bob_shapes_are_still_flagged_after_the_single_part_guard(): void
    {
        $headers = array_merge(
            $this->junk(8, 'bob@home.com', 16, 62, 1286),
            $this->junk(6, 'bob@news.in', 3, 41, 251),
            // two-part files are still in scope (22d5ed... `[001/002]` style)
            $this->junk(5, '22d5ed455022@bb440f91ae9e.invalid', 1, 2, 2),
        );

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(19, $result['junkFiltered']);
        self::assertSame(19, $result['junkDropped']);
        self::assertCount(0, $result['headers']);
    }

    public function test_enforce_drops_only_in_allowlisted_groups_and_is_shadow_elsewhere(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            if ($event->message === 'ingest per-article junk filter') {
                $logged[] = $event->context;
            }
        });
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, ['Alt.Binaries.Boneless ']);

        $boneless = $parser->parse($this->junk(7, 'bob@home.com', 16, 62, 1286), 'alt.binaries.boneless');
        self::assertSame('enforce', $boneless['junkFilterMode']);
        self::assertSame(7, $boneless['junkFiltered']);
        self::assertSame(7, $boneless['junkDropped']);
        self::assertCount(0, $boneless['headers']);

        $parser->reset();
        $other = $parser->parse($this->junk(7, 'bob@home.com', 16, 62, 1286), 'alt.binaries.hdtv.x264');
        self::assertSame('shadow', $other['junkFilterMode']);
        self::assertSame(7, $other['junkFiltered']);
        self::assertSame(0, $other['junkDropped']);
        self::assertCount(7, $other['headers']);

        self::assertCount(2, $logged);
        self::assertSame(['enforce', 'alt.binaries.boneless', 7], [$logged[0]['mode'], $logged[0]['group'], $logged[0]['dropped']]);
        self::assertSame(['shadow', 'alt.binaries.hdtv.x264', 7], [$logged[1]['mode'], $logged[1]['group'], $logged[1]['would_drop']]);
    }

    public function test_an_empty_allowlist_means_enforce_drops_nowhere(): void
    {
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, []);

        $result = $parser->parse($this->junk(9, 'bob@home.com', 16, 62, 1286), 'alt.binaries.boneless');

        self::assertSame('shadow', $result['junkFilterMode']);
        self::assertSame(9, $result['junkFiltered']);
        self::assertCount(9, $result['headers']);
    }

    public function test_actions_are_counted_per_bounded_group_and_mode(): void
    {
        $telemetry = new IngestJunkFilterTelemetry;
        $parser = new HeaderParser($this->noBlacklist(), null, HeaderParser::JUNK_FILTER_ENFORCE, 5, ['alt.binaries.boneless'], $telemetry);

        $parser->parse($this->junk(7, 'bob@home.com', 16, 62, 1286), 'alt.binaries.boneless');
        $parser->reset();
        $parser->parse($this->junk(5, 'bob@home.com', 16, 62, 1286), 'alt.binaries.boneless');
        $parser->reset();
        $parser->parse($this->junk(6, 'bob@home.com', 16, 62, 1286), 'alt.binaries.hdtv.x264');
        $parser->reset();
        $parser->parse($this->junk(3, 'bob@home.com', 16, 62, 1286), 'alt.binaries.boneless'); // below K: no record

        $snapshot = $telemetry->snapshot(['alt.binaries.boneless', 'other']);
        self::assertTrue($snapshot['available']);
        self::assertSame([
            'alt.binaries.boneless' => ['shadow' => 0, 'enforce' => 12],
            'other' => ['shadow' => 6, 'enforce' => 0],
        ], $snapshot['groups']);
        self::assertSame($snapshot['groups'], $snapshot['rules']['poster_slot']);
    }

    public function test_enforce_groups_config_defaults_to_boneless(): void
    {
        self::assertSame(['alt.binaries.boneless'], config('nntmux.ingest_junk_filter_enforce_groups'));
    }

    public function test_shadow_mode_counts_per_article_junk_but_keeps_every_header(): void
    {
        Log::spy();
        $headers = $this->junk(20, 'bob@home.com', 16, 62, 1286);

        $result = $this->parser(HeaderParser::JUNK_FILTER_SHADOW)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(20, $result['junkFiltered']);
        self::assertSame('shadow', $result['junkFilterMode']);
        self::assertCount(20, $result['headers']);
        Log::shouldHaveReceived('info')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === 'ingest per-article junk filter'
                && $context['would_drop'] === 20
                && $context['keys'] === 1
                && $context['top'] === ['bob@home.com|16/62|1286' => 20]
        );
    }

    public function test_enforce_mode_drops_junk_like_blacklisted_headers(): void
    {
        $junk = $this->junk(12, 'bob@home.com', 16, 62, 1286);
        $real = $this->realFile('thoon <sdfsdfsdf@4324234wsdfsdf>', 1, 12, 'XT0oTtC5DWGMkjA4kB31ZsKs2p1fsgag.7z.001', 220, 30);
        $headers = array_merge($junk, $real);

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(12, $result['junkFiltered']);
        self::assertCount(30, $result['headers']);
        self::assertSame(
            array_column($real, 'Number'),
            array_column($result['headers'], 'Number'),
        );
        // Still "received": the cursor advances and nothing goes to part repair.
        self::assertSame(array_column($headers, 'Number'), $result['received']);
    }

    public function test_a_real_post_with_a_random_looking_name_is_never_flagged(): void
    {
        $headers = [];
        for ($file = 1; $file <= 8; $file++) {
            $headers = array_merge($headers, $this->realFile(
                'thoon <sdfsdfsdf@4324234wsdfsdf>',
                $file,
                12,
                \sprintf('XT0oTtC5DWGMkjA4kB31ZsKs2p1fsgag.7z.%03d', $file),
                293,
                40,
            ));
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertCount(320, $result['headers']);
    }

    public function test_parallel_real_releases_with_identical_shape_are_kept(): void
    {
        // Six releases by one auto-poster, same file count and part count:
        // six names in one (poster, [1/62], 1286) group, but each name repeats.
        $headers = [];
        for ($release = 1; $release <= 6; $release++) {
            $headers = array_merge($headers, $this->realFile('bob@home.com', 1, 62, 'release'.$release.'-'.str_repeat('a', 24), 1286, 3));
        }
        // Batch edge: one article each of four more releases (below K=5).
        for ($release = 7; $release <= 10; $release++) {
            $headers = array_merge($headers, $this->realFile('bob@home.com', 1, 62, 'release'.$release.'-'.str_repeat('b', 24), 1286, 1));
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertCount(22, $result['headers']);
    }

    public function test_only_singleton_names_are_flagged_inside_a_flagged_group(): void
    {
        $real = $this->realFile('bob@home.com', 16, 62, 'realname-kept-because-it-repeats', 1286, 5);
        $junk = $this->junk(6, 'bob@home.com', 16, 62, 1286);

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse(array_merge($real, $junk), 'alt.binaries.boneless');

        self::assertSame(6, $result['junkFiltered']);
        self::assertSame(array_column($real, 'Number'), array_column($result['headers'], 'Number'));
    }

    public function test_groups_are_split_by_poster_slot_and_part_count(): void
    {
        $headers = array_merge(
            $this->junk(3, 'bob@home.com', 16, 62, 1286),
            $this->junk(3, 'bob@news.in', 16, 62, 1286),
            $this->junk(3, 'bob@home.com', 15, 62, 1286),
            $this->junk(3, 'bob@home.com', 16, 62, 251),
        );

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered'], 'no single group reaches K=5');
    }

    public function test_unbracketed_and_random_poster_shapes_are_out_of_scope(): void
    {
        $headers = [];
        for ($i = 0; $i < 10; $i++) {
            $headers[] = $this->header('Xmbrohayw'.$i.' <'.$i.'pPSUjXV8@d6MFteqGY.tnmk>', '"'.$this->random(24).'" yEnc (1/274)');
            $headers[] = $this->header('f3s4qxx <i2k8bqmvmu7uqgd@x13pz9.x7kl>', sha1((string) $i).' yEnc (1/10)');
        }

        $result = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse($headers, 'alt.binaries.boneless');

        self::assertSame(0, $result['junkFiltered']);
        self::assertCount(20, $result['headers']);
    }

    public function test_off_mode_and_part_repair_skip_detection(): void
    {
        $headers = $this->junk(10, 'bob@home.com', 16, 62, 1286);

        $off = $this->parser(HeaderParser::JUNK_FILTER_OFF)->parse($headers, 'alt.binaries.boneless');
        self::assertSame(0, $off['junkFiltered']);
        self::assertCount(10, $off['headers']);

        $repair = $this->parser(HeaderParser::JUNK_FILTER_ENFORCE)->parse(
            $headers,
            'alt.binaries.boneless',
            true,
            array_map('intval', array_column($headers, 'Number')),
        );
        self::assertSame(0, $repair['junkFiltered']);
        self::assertCount(10, $repair['headers']);
    }

    public function test_unknown_or_blank_mode_falls_back_to_shadow_and_k_has_a_floor(): void
    {
        $headers = $this->junk(2, 'bob@home.com', 16, 62, 1286);

        $result = (new HeaderParser($this->noBlacklist(), null, ' ', 1))->parse($headers, 'alt.binaries.boneless');

        self::assertSame('shadow', $result['junkFilterMode']);
        self::assertSame(2, $result['junkFiltered'], 'K is clamped to 2, never 1');
        self::assertCount(2, $result['headers']);
    }

    public function test_config_defaults_are_shadow_and_five(): void
    {
        self::assertSame('shadow', config('nntmux.ingest_junk_filter_mode'));
        self::assertSame(5, config('nntmux.ingest_junk_filter_min_names'));
        self::assertSame([], (new PerArticleObfuscationDetector)->detect($this->junk(4, 'bob@home.com', 16, 62, 1286))['flagged']);
    }

    private function parser(string $mode): HeaderParser
    {
        return new HeaderParser($this->noBlacklist(), null, $mode, 5);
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
    private function junk(int $count, string $from, int $file, int $files, int $parts): array
    {
        $headers = [];
        for ($i = 0; $i < $count; $i++) {
            $headers[] = $this->header($from, \sprintf('[%d/%d] "%s" yEnc (%d/%d)', $file, $files, $this->random(32), random_int(1, $parts), $parts));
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

    private function random(int $length): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, 61)];
        }

        return $out;
    }
}
