<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Entities\GestationEntity;
use App\Core\Enums\GestationStage;
use PHPUnit\Framework\TestCase;

/**
 * R7 (ciclo de cría): the due date counts a bovine gestation of 283 days, not nine months (274).
 */
class GestationDueDateTest extends TestCase
{
    public function test_a_cow_tacted_with_four_months_is_due_283_days_after_conceiving(): void
    {
        // Tacto 20/03/2026 with 4 months: conceived around 18/11/2025, due around 28/08/2026.
        $this->assertSame('2026-08-28', $this->gestation('2026-03-20', 4.0)->getEstimatedDueDate());
    }

    public function test_a_stage_alone_uses_its_reference_months(): void
    {
        $gestation = new GestationEntity(null, '2026-03-20', null, true, null, null, null, null, null, GestationStage::BODY, null);
        $months = GestationStage::BODY->toDefaultMonths();
        $expected = (new \DateTimeImmutable('2026-03-20'))
            ->modify('+' . (int) round(GestationEntity::GESTATION_DAYS - $months * 30.4375) . ' days')
            ->format('Y-m-d');

        $this->assertSame($expected, $gestation->getEstimatedDueDate());
    }

    public function test_past_the_term_the_due_date_is_the_tacto_day(): void
    {
        $this->assertSame('2026-03-20', $this->gestation('2026-03-20', 9.5)->getEstimatedDueDate());
    }

    private function gestation(string $tactoDay, float $months): GestationEntity
    {
        return new GestationEntity(null, $tactoDay, null, true, null, null, null, null, null, GestationStage::fromMonths($months), $months);
    }
}
