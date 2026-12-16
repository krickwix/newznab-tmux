<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\GamesService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class GamesBrowseByTest extends TestCase
{
    protected function tearDown(): void
    {
        $_REQUEST = [];

        parent::tearDown();
    }

    #[Test]
    public function genre_filter_matches_the_exact_genre_id(): void
    {
        $_REQUEST = ['genre' => '5'];

        $this->assertSame('  AND gi.genres_id = 5', $this->browseBy());
    }

    #[Test]
    public function genre_and_year_filters_are_cast_to_integers(): void
    {
        $_REQUEST = ['genre' => '5 OR 1=1', 'year' => "2020' OR '1'='1"];

        $this->assertSame('  AND gi.genres_id = 5 AND YEAR(gi.releasedate) = 2020', $this->browseBy());
    }

    private function browseBy(): string
    {
        $service = (new \ReflectionClass(GamesService::class))->newInstanceWithoutConstructor();

        return $service->getBrowseBy();
    }
}
