<?php

declare(strict_types=1);

namespace Tests\Unit\ServiceOrders;

use App\Core\Services\PostpartumRestCheck;
use App\Core\ValueObjects\PostpartumRest;
use PHPUnit\Framework\TestCase;

/**
 * 45 days of rest after calving, measured against the service window (01/12 → 01/03).
 */
class PostpartumRestCheckTest extends TestCase
{
    public function test_a_cow_that_never_calved_says_nothing(): void
    {
        $this->assertNull(PostpartumRestCheck::evaluate(null, '2026-12-01', '2027-03-01'));
    }

    public function test_a_cow_rested_when_the_service_starts_says_nothing(): void
    {
        $this->assertNull(PostpartumRestCheck::evaluate('2026-10-01', '2026-12-01', '2027-03-01'));
    }

    public function test_exactly_45_days_on_the_first_day_is_rested(): void
    {
        $this->assertNull(PostpartumRestCheck::evaluate('2026-10-17', '2026-12-01', '2027-03-01'));
        $this->assertNotNull(PostpartumRestCheck::evaluate('2026-10-18', '2026-12-01', '2027-03-01'));
    }

    public function test_a_cow_fit_during_the_service_enters_with_her_useful_days(): void
    {
        $rest = PostpartumRestCheck::evaluate('2026-11-10', '2026-12-01', '2027-03-01');

        $this->assertSame(PostpartumRest::FIT_DURING, $rest->status);
        $this->assertSame('2026-12-25', $rest->fitFrom);
        $this->assertSame(21, $rest->daysSinceCalving);
        $this->assertSame(67, $rest->usefulDays);
    }

    public function test_fit_on_the_last_day_still_has_one_day(): void
    {
        $rest = PostpartumRestCheck::evaluate('2027-01-15', '2026-12-01', '2027-03-01');

        $this->assertSame(PostpartumRest::FIT_DURING, $rest->status);
        $this->assertSame('2027-03-01', $rest->fitFrom);
        $this->assertSame(1, $rest->usefulDays);
    }

    public function test_fit_after_the_service_ends_is_not_fit_in_it(): void
    {
        $rest = PostpartumRestCheck::evaluate('2027-01-20', '2026-12-01', '2027-03-01');

        $this->assertSame(PostpartumRest::NOT_FIT_IN_SERVICE, $rest->status);
        $this->assertSame(0, $rest->usefulDays);
    }

    public function test_an_insemination_is_one_day(): void
    {
        $rest = PostpartumRestCheck::evaluate('2026-11-10', '2026-12-01', '2026-12-01');

        $this->assertSame(PostpartumRest::NOT_FIT_IN_SERVICE, $rest->status);
    }

    public function test_without_an_end_she_is_only_flagged(): void
    {
        $rest = PostpartumRestCheck::evaluate('2026-11-10', '2026-12-01', null);

        $this->assertSame(PostpartumRest::FIT_DURING, $rest->status);
        $this->assertNull($rest->usefulDays);
    }
}
