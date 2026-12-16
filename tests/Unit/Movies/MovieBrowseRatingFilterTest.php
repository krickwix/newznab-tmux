<?php

declare(strict_types=1);

namespace Tests\Unit\Movies;

use App\Services\MovieBrowseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * The /Movies "Rating N+" filter used to build `m.rating LIKE '%N.%'`.
 * movieinfo.rating is a string column holding mostly whole numbers
 * ('7', '8', '10'), so that pattern matched almost nothing (3 of 13.5k
 * rows on live). The filter must be a numeric minimum.
 */
class MovieBrowseRatingFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('movieinfo_rating_probe');
        Schema::create('movieinfo_rating_probe', static function ($table): void {
            $table->string('imdbid');
            $table->string('rating')->default('');
            $table->integer('year')->nullable();
        });

        DB::table('movieinfo_rating_probe')->insert([
            ['imdbid' => 'a', 'rating' => '7', 'year' => 2020],
            ['imdbid' => 'b', 'rating' => '10', 'year' => 2020],
            ['imdbid' => 'c', 'rating' => '6.67', 'year' => 2019],
            ['imdbid' => 'd', 'rating' => '7.36', 'year' => 2020],
            ['imdbid' => 'e', 'rating' => '', 'year' => 2020],
            ['imdbid' => 'f', 'rating' => '8', 'year' => 1999],
            ['imdbid' => 'g', 'rating' => '17', 'year' => 1999],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('movieinfo_rating_probe');

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function browseBy(array $query): string
    {
        $this->app->instance('request', Request::create('/Movies', 'GET', $query));

        $service = (new ReflectionClass(MovieBrowseService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(MovieBrowseService::class, 'getBrowseBy');

        return (string) $method->invoke($service);
    }

    /**
     * @return list<string>
     */
    private function matching(string $browseBy): array
    {
        return DB::table('movieinfo_rating_probe', 'm')
            ->whereRaw('1 = 1 '.$browseBy)
            ->orderBy('imdbid')
            ->pluck('imdbid')
            ->all();
    }

    #[Test]
    public function rating_is_a_numeric_minimum_not_a_string_pattern(): void
    {
        $browseBy = $this->browseBy(['rating' => '7']);

        $this->assertStringNotContainsString('LIKE', $browseBy);
        $this->assertSame(['a', 'b', 'd', 'f', 'g'], $this->matching($browseBy));
    }

    #[Test]
    public function rating_combines_with_year(): void
    {
        $this->assertSame(['a', 'b', 'd'], $this->matching($this->browseBy(['rating' => '7', 'year' => '2020'])));
    }

    #[Test]
    public function empty_ratings_are_excluded(): void
    {
        $this->assertNotContains('e', $this->matching($this->browseBy(['rating' => '1'])));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidRatings(): array
    {
        return [
            'sql injection' => ["7' OR '1'='1"],
            'out of range' => ['11'],
            'zero' => ['0'],
            'negative' => ['-3'],
            'text' => ['seven'],
        ];
    }

    #[Test]
    #[DataProvider('invalidRatings')]
    public function invalid_rating_values_add_no_condition(string $rating): void
    {
        $this->assertSame('', trim($this->browseBy(['rating' => $rating])));
    }
}
