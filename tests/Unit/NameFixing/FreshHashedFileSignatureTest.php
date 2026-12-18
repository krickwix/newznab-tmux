<?php

declare(strict_types=1);

namespace Tests\Unit\NameFixing;

use App\Services\NameFixing\NameFixingService;
use PHPUnit\Framework\TestCase;

class FreshHashedFileSignatureTest extends TestCase
{
    private function signature(string $name, string $size, string $crc32): string
    {
        $service = (new \ReflectionClass(NameFixingService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(NameFixingService::class, 'freshHashedFileSignature');

        return $method->invoke($service, $name, $size, $crc32);
    }

    public function test_valid_utf8_values_keep_the_signature_already_stored_in_cache_markers(): void
    {
        $values = ['Café Société.part01.rar', '734003200', 'a1b2c3d4'];

        $this->assertSame(
            hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)),
            $this->signature(...$values),
        );
    }

    public function test_a_name_that_is_not_valid_utf8_is_signed_instead_of_throwing(): void
    {
        // Bytes from release 733546's junk file name: a lone 0xD9 and 0xFF cannot be UTF-8.
        $junk = "\"p????\x7f??T?f??f8n?<?&M?\xd9\xff83o5";

        $first = $this->signature($junk, '12', 'deadbeef');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, $this->signature($junk, '12', 'deadbeef'));
        $this->assertNotSame($first, $this->signature($junk."\xfe", '12', 'deadbeef'));
    }
}
