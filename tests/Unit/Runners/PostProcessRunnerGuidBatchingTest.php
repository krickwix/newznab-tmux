<?php

declare(strict_types=1);

namespace Tests\Unit\Runners;

use App\Console\Commands\PostProcessGuid;
use App\Services\Runners\PostProcessRunner;
use Tests\TestCase;

final class PostProcessRunnerGuidBatchingTest extends TestCase
{
    /**
     * @param  list<string>  $chars
     * @return list<object{id: string}>
     */
    private static function queue(array $chars): array
    {
        return array_map(static fn (string $c): object => (object) ['id' => $c], $chars);
    }

    private static function cmd(string $type, string $guids): string
    {
        return PHP_BINARY.' artisan postprocess:guid '.$type.' '.$guids;
    }

    public function test_buckets_are_dealt_round_robin_into_at_most_max_groups(): void
    {
        $chars = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $groups = PostProcessRunner::groupGuidBuckets($chars, 4);

        $this->assertSame([
            ['0', '4', '8'],
            ['1', '5', '9'],
            ['2', '6'],
            ['3', '7'],
        ], $groups);
    }

    public function test_every_bucket_lands_in_exactly_one_group(): void
    {
        $chars = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'a', 'b', 'c', 'd', 'e', 'f'];

        foreach ([1, 2, 3, 4, 7, 16, 32] as $max) {
            $groups = PostProcessRunner::groupGuidBuckets($chars, $max);
            $flat = array_merge(...$groups);
            sort($flat);
            $expected = $chars;
            sort($expected);

            $this->assertCount(min($max, 16), $groups, "max={$max}");
            $this->assertSame($expected, $flat, "max={$max}");
            $sizes = array_map('count', $groups);
            $this->assertLessThanOrEqual(1, max($sizes) - min($sizes), "max={$max}");
        }
    }

    public function test_fewer_buckets_than_threads_gives_one_child_per_bucket(): void
    {
        $this->assertSame([['a'], ['3']], PostProcessRunner::groupGuidBuckets(['a', '3'], 4));
    }

    public function test_zero_or_negative_threads_still_yields_one_group(): void
    {
        $this->assertSame([['a', 'b']], PostProcessRunner::groupGuidBuckets(['a', 'b'], 0));
    }

    public function test_empty_and_duplicate_chars_are_dropped(): void
    {
        $this->assertSame([['a'], ['b']], PostProcessRunner::groupGuidBuckets(['a', '', 'b', 'a'], 4));
        $this->assertSame([], PostProcessRunner::groupGuidBuckets([''], 4));
    }

    public function test_batched_commands_carry_comma_separated_char_lists(): void
    {
        config(['nntmux.postprocess_batched_guids' => true]);

        $commands = PostProcessRunner::buildGuidCommands(self::queue(['0', '1', '2', '3', '4']), 2, 'additional');

        $this->assertSame([
            self::cmd('additional', '0,2,4'),
            self::cmd('additional', '1,3'),
        ], $commands);
    }

    public function test_single_bucket_batched_command_is_identical_to_the_legacy_form(): void
    {
        config(['nntmux.postprocess_batched_guids' => true]);

        $this->assertSame(
            [self::cmd('nfo', 'c')],
            PostProcessRunner::buildGuidCommands(self::queue(['c']), 2, 'nfo')
        );
    }

    public function test_env_off_keeps_one_child_per_bucket(): void
    {
        config(['nntmux.postprocess_batched_guids' => false]);

        $commands = PostProcessRunner::buildGuidCommands(self::queue(['0', '1', '2', '3', '4']), 2, 'nfo');

        $this->assertSame([
            self::cmd('nfo', '0'),
            self::cmd('nfo', '1'),
            self::cmd('nfo', '2'),
            self::cmd('nfo', '3'),
            self::cmd('nfo', '4'),
        ], $commands);
    }

    public function test_batching_defaults_on(): void
    {
        $this->assertTrue((bool) config('nntmux.postprocess_batched_guids'));
    }

    public function test_guid_argument_accepts_single_char_and_lists(): void
    {
        $this->assertSame(['a'], PostProcessGuid::parseGuidList('a'));
        $this->assertSame(['0', '3', 'a'], PostProcessGuid::parseGuidList('0,3,a'));
        $this->assertSame(['0', '3'], PostProcessGuid::parseGuidList('0,3,0'));
    }

    public function test_guid_argument_rejects_invalid_entries(): void
    {
        $this->assertNull(PostProcessGuid::parseGuidList(''));
        $this->assertNull(PostProcessGuid::parseGuidList('g'));
        $this->assertNull(PostProcessGuid::parseGuidList('0,,a'));
        $this->assertNull(PostProcessGuid::parseGuidList('0, a'));
        $this->assertNull(PostProcessGuid::parseGuidList('ab'));
    }
}
