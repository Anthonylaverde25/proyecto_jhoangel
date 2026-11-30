<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;
use PHPUnit\Framework\TestCase;

final class CaravanTagMatcherTest extends TestCase
{
    /** @return list<array{identification: string}> */
    private function herd(string ...$tags): array
    {
        return array_map(static fn (string $tag): array => ['identification' => $tag], $tags);
    }

    public function test_the_same_tag_ignoring_case_spaces_and_dashes_is_exact(): void
    {
        $match = CaravanTagMatcher::match(' rx 1034', $this->herd('RX-1034', 'RX-1035'));

        $this->assertSame(CaravanTagMatch::EXACT, $match->kind);
        $this->assertSame('RX-1034', $match->match['identification']);
    }

    public function test_the_number_alone_is_a_suggestion_when_one_tag_ends_with_it(): void
    {
        $match = CaravanTagMatcher::match('1034', $this->herd('RX-1034', 'RX-1035'));

        $this->assertSame(CaravanTagMatch::NUMBER, $match->kind);
        $this->assertSame('RX-1034', $match->match['identification']);
    }

    public function test_leading_zeros_do_not_matter_for_the_number(): void
    {
        $this->assertSame('RX-01034', CaravanTagMatcher::match('1034', $this->herd('RX-01034'))->match['identification']);
    }

    public function test_the_same_number_on_two_tags_is_asked_never_picked(): void
    {
        $match = CaravanTagMatcher::match('1034', $this->herd('RX-1034', 'AB-1034', 'RX-1040'));

        $this->assertSame(CaravanTagMatch::AMBIGUOUS, $match->kind);
        $this->assertNull($match->match);
        $this->assertSame(['RX-1034', 'AB-1034'], array_column($match->options, 'identification'));
    }

    public function test_part_of_the_number_lists_the_tags_it_starts(): void
    {
        $match = CaravanTagMatcher::match('105', $this->herd('RX-1049', 'RX-1050', 'RX-1051', 'RX-1052'));

        $this->assertSame(CaravanTagMatch::AMBIGUOUS, $match->kind);
        $this->assertSame(3, $match->optionCount);
        $this->assertSame(['RX-1050', 'RX-1051', 'RX-1052'], array_column($match->options, 'identification'));
    }

    public function test_an_unknown_tag_offers_the_ones_a_keystroke_away(): void
    {
        $match = CaravanTagMatcher::match('1043', $this->herd('RX-1034', 'RX-1044', 'RX-2210'));

        $this->assertSame(CaravanTagMatch::NONE, $match->kind);
        $this->assertSame(['RX-1034', 'RX-1044'], array_column($match->options, 'identification'));
    }

    public function test_a_full_tag_that_is_not_there_finds_nothing_by_its_number(): void
    {
        // "AB-1034" was said in full: RX-1034 is another caravan, not a variant of it.
        $match = CaravanTagMatcher::match('AB-1034', $this->herd('RX-1034'));

        $this->assertSame(CaravanTagMatch::NONE, $match->kind);
        $this->assertSame([], $match->options);
    }
}
