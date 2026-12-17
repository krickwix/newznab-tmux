<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Middleware\PortalAssertionLogin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PortalAssertionVerifyTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';

    private const NOW = 1_800_000_000;

    /** Mirrors mediahome apps/portal ApiAssertionSigner::Mint. */
    public static function mint(array $payload, string $key = self::KEY): string
    {
        $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $signed = 'v1.'.$b64((string) json_encode($payload));

        return $signed.'.'.$b64(hash_hmac('sha256', $signed, $key, true));
    }

    private static function payload(array $override = []): array
    {
        return array_merge(
            ['sub' => 'portal-user', 'adm' => true, 'app' => 'nntmux', 'iat' => self::NOW, 'exp' => self::NOW + 60],
            $override,
        );
    }

    #[Test]
    public function it_accepts_a_valid_assertion(): void
    {
        $result = PortalAssertionLogin::verify(self::mint(self::payload()), self::KEY, 'nntmux', self::NOW + 10, 30);

        $this->assertSame('portal-user', $result['sub'] ?? null);
    }

    #[Test]
    public function it_rejects_a_wrong_key(): void
    {
        $assertion = self::mint(self::payload(), str_repeat('x', 32));

        $this->assertNull(PortalAssertionLogin::verify($assertion, self::KEY, 'nntmux', self::NOW, 30));
    }

    #[Test]
    public function it_rejects_a_tampered_payload(): void
    {
        [$v, , $sig] = explode('.', self::mint(self::payload()));
        $forged = rtrim(strtr(base64_encode((string) json_encode(self::payload(['sub' => 'someone-else']))), '+/', '-_'), '=');

        $this->assertNull(PortalAssertionLogin::verify("{$v}.{$forged}.{$sig}", self::KEY, 'nntmux', self::NOW, 30));
    }

    #[Test]
    public function it_rejects_an_assertion_for_another_app(): void
    {
        $assertion = self::mint(self::payload(['app' => 'movie-library']));

        $this->assertNull(PortalAssertionLogin::verify($assertion, self::KEY, 'nntmux', self::NOW, 30));
    }

    #[Test]
    public function it_rejects_an_expired_assertion_beyond_the_leeway(): void
    {
        $assertion = self::mint(self::payload());

        $this->assertNotNull(PortalAssertionLogin::verify($assertion, self::KEY, 'nntmux', self::NOW + 60 + 30, 30));
        $this->assertNull(PortalAssertionLogin::verify($assertion, self::KEY, 'nntmux', self::NOW + 60 + 31, 30));
    }

    #[Test]
    public function it_rejects_an_assertion_issued_in_the_future(): void
    {
        $assertion = self::mint(self::payload(['iat' => self::NOW + 120, 'exp' => self::NOW + 180]));

        $this->assertNull(PortalAssertionLogin::verify($assertion, self::KEY, 'nntmux', self::NOW, 30));
    }

    #[Test]
    public function it_rejects_malformed_values(): void
    {
        foreach (['', 'v1', 'v1..', 'v2.a.b', 'v1.a.b.c', 'v1.!!!.???'] as $bad) {
            $this->assertNull(PortalAssertionLogin::verify($bad, self::KEY, 'nntmux', self::NOW, 30), $bad);
        }

        $noSub = self::mint(self::payload(['sub' => '']));
        $this->assertNull(PortalAssertionLogin::verify($noSub, self::KEY, 'nntmux', self::NOW, 30));
    }

    #[Test]
    public function it_parses_the_user_map(): void
    {
        $this->assertSame(
            ['abc' => 'admin', 'def' => 'bob'],
            PortalAssertionLogin::parseUserMap(' abc:admin , def:bob,broken,:nobody,ghi:'),
        );
        $this->assertSame([], PortalAssertionLogin::parseUserMap(''));
    }

    #[Test]
    public function it_decodes_unpadded_base64url(): void
    {
        $this->assertSame("\xfb\xff", PortalAssertionLogin::decodeBase64Url('-_8'));
        $this->assertNull(PortalAssertionLogin::decodeBase64Url('not base64!'));
        $this->assertNull(PortalAssertionLogin::decodeBase64Url(''));
    }
}
