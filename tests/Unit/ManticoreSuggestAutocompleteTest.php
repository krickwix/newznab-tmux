<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\SearchController;
use App\Services\Search\Drivers\ManticoreSearchDriver;
use Illuminate\Support\Facades\Cache;
use Manticoresearch\Client;
use Manticoresearch\Response;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

final class ManticoreSuggestAutocompleteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function native_suggestions_keyed_by_word_are_normalized(): void
    {
        // Shape returned by the manticoresearch-php client for CALL SUGGEST.
        $rows = ManticoreSearchDriver::normalizeNativeSuggestions([
            'detroit' => ['distance' => 2, 'docs' => 2],
            'strike' => ['distance' => 4, 'docs' => 9],
        ]);

        $this->assertSame([
            ['suggest' => 'detroit', 'distance' => 2, 'docs' => 2],
            ['suggest' => 'strike', 'distance' => 4, 'docs' => 9],
        ], $rows);
    }

    #[Test]
    public function native_suggestions_as_rows_are_accepted(): void
    {
        $rows = ManticoreSearchDriver::normalizeNativeSuggestions([
            ['suggest' => 'detroit', 'distance' => 2, 'docs' => 2],
        ]);

        $this->assertSame([['suggest' => 'detroit', 'distance' => 2, 'docs' => 2]], $rows);
    }

    #[Test]
    public function a_correctly_spelled_word_gets_no_correction(): void
    {
        $best = ManticoreSearchDriver::bestSpellingCandidate('detroit', [
            ['suggest' => 'detroit', 'distance' => 0, 'docs' => 2],
            ['suggest' => 'intro', 'distance' => 4, 'docs' => 2],
        ]);

        $this->assertNull($best);
    }

    #[Test]
    public function the_closest_candidate_wins_over_a_more_frequent_distant_one(): void
    {
        $best = ManticoreSearchDriver::bestSpellingCandidate('detriot', [
            ['suggest' => 'strike', 'distance' => 4, 'docs' => 9],
            ['suggest' => 'detroit', 'distance' => 2, 'docs' => 2],
        ]);

        $this->assertSame('detroit', $best['suggest'] ?? null);
    }

    #[Test]
    public function suggest_corrects_each_word_and_returns_the_whole_query(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('suggest')->andReturnUsing(function (array $params): array {
            return match ($params['body']['query']) {
                'detriot' => ['detroit' => ['distance' => 2, 'docs' => 2], 'strike' => ['distance' => 4, 'docs' => 9]],
                'red' => ['red' => ['distance' => 0, 'docs' => 372], 'zed' => ['distance' => 1, 'docs' => 2686]],
                default => [],
            };
        });

        $suggestions = $this->driver($client)->suggest('detriot red');

        $this->assertSame('detroit red', $suggestions[0]['suggest'] ?? null);
    }

    #[Test]
    public function suggest_returns_nothing_for_a_correct_query(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('suggest')->andReturn([
            'detroit' => ['distance' => 0, 'docs' => 2],
            'dentro' => ['distance' => 3, 'docs' => 1],
        ]);
        // Native suggest answered: no fallback full-text search may run.
        $client->shouldReceive('search')->never();

        $this->assertSame([], $this->driver($client)->suggest('detroit'));
    }

    #[Test]
    public function autocomplete_matches_the_last_word_as_a_prefix(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('search')
            ->once()
            ->withArgs(function (array $params): bool {
                $match = json_encode($params['body']['query'] ?? []);

                return is_string($match) && str_contains($match, '@searchname detro*');
            })
            ->andReturn(new Response([
                'hits' => ['total' => 1, 'hits' => [
                    ['_id' => 1, '_score' => 1, '_source' => ['searchname' => 'NHL.Detroit.Red.Wings.720p']],
                ]],
            ]));

        $suggestions = $this->driver($client)->autocomplete('detro');

        $this->assertSame('NHL Detroit Red Wings 720p', $suggestions[0]['suggest'] ?? null);
    }

    #[Test]
    public function the_advanced_form_size_inputs_are_megabytes(): void
    {
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SearchController::class, 'megabytesToBytes');

        $this->assertSame(500 * 1048576, $method->invoke($controller, '500'));
        $this->assertSame(1572864, $method->invoke($controller, '1.5'));
        $this->assertSame(0, $method->invoke($controller, ''));
        $this->assertSame(0, $method->invoke($controller, null));
        $this->assertSame(0, $method->invoke($controller, '-3'));
        $this->assertSame(0, $method->invoke($controller, 'abc'));
    }

    private function driver(Client $client): ManticoreSearchDriver
    {
        $driver = new ManticoreSearchDriver([
            'host' => '127.0.0.1',
            'port' => 9308,
            'indexes' => ['releases' => 'releases_rt'],
            'autocomplete' => ['enabled' => true, 'min_length' => 2, 'max_results' => 10, 'cache_minutes' => 10],
            'suggest' => ['enabled' => true, 'max_edits' => 4],
        ]);
        $driver->manticoreSearch = $client;

        return $driver;
    }
}
