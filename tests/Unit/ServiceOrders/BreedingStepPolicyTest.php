<?php

declare(strict_types=1);

namespace Tests\Unit\ServiceOrders;

use App\Core\Entities\BreedingStepEntity;
use App\Core\Enums\BreedingStepAnswer;
use App\Core\Enums\BreedingStepKind;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Services\BreedingStepPolicy;
use App\Core\ValueObjects\BreedingStepAnimal;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;
use PHPUnit\Framework\TestCase;

/** Which batches are asked how their pregnant females become Cría, and what is offered. */
class BreedingStepPolicyTest extends TestCase
{
    private BreedingStepPolicy $policy;
    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new BreedingStepPolicy();
    }

    public function test_only_own_recria_batches_with_pregnant_females_are_asked(): void
    {
        $pregnant = $this->heifer(pregnant: true);
        $recria = $this->batch([$pregnant, $this->heifer()]);

        $this->assertSame([$pregnant], $this->policy->candidates($recria));
        $this->assertSame([], $this->policy->candidates($this->batch([$this->heifer()])));
        $this->assertSame([], $this->policy->candidates($this->batch([$this->heifer(pregnant: true)], activity: 'CRIA')));
        $this->assertSame([], $this->policy->candidates($this->batch([$this->heifer(pregnant: true)], activity: 'INVERNADA', breeding: false)));
        $this->assertSame([], $this->policy->candidates($this->batch([$this->heifer(pregnant: true)], breeding: false)));
    }

    public function test_the_whole_batch_is_suggested_only_when_all_its_females_are_pregnant(): void
    {
        $all = $this->batch([$this->heifer(pregnant: true), $this->heifer(pregnant: true)]);
        $most = $this->batch([$this->heifer(pregnant: true), $this->heifer(pregnant: true), $this->heifer()]);

        $this->assertSame(BreedingStepAnswer::WHOLE_BATCH, $this->policy->suggested($all));
        $this->assertNull($this->policy->suggested($most));
        // Still offered: the user may pass the empty one too.
        $this->assertNull($this->policy->wholeBatchProblem($most));
        $this->assertNull($this->policy->suggested($this->batch([])));
    }

    public function test_the_whole_batch_is_not_offered_with_males_or_heifer_calves(): void
    {
        $males = $this->batch([$this->heifer(pregnant: true), $this->animal(female: false, category: 'NOVILLITO'), $this->animal(female: false, category: 'NOVILLITO')]);
        $calves = $this->batch([$this->heifer(pregnant: true), $this->animal(category: 'TERNERO', nursing: false)]);

        $this->assertSame('Hay 2 machos en el lote.', $this->policy->wholeBatchProblem($males));
        $this->assertSame('Hay una ternera en el lote.', $this->policy->wholeBatchProblem($calves));
        $this->assertNull($this->policy->suggested($males));
        $this->assertNull($this->policy->suggested($calves));
    }

    public function test_a_calved_female_counts_and_her_calf_at_foot_goes_with_her(): void
    {
        $calved = $this->heifer();
        $batch = $this->batch([
            $calved,
            $this->heifer(pregnant: true),
            $this->animal(female: false, category: 'TERNERO', nursing: true),
        ]);

        $this->assertCount(1, $this->policy->candidates($batch));
        $this->assertCount(2, $this->policy->candidates($batch, [$calved->id]));
        $this->assertNull($this->policy->wholeBatchProblem($batch));
        $this->assertSame(BreedingStepAnswer::WHOLE_BATCH, $this->policy->suggested($batch, [$calved->id]));
    }

    public function test_only_the_answers_that_pass_nobody_are_for_the_rest(): void
    {
        $rest = array_filter(BreedingStepAnswer::cases(), static fn (BreedingStepAnswer $a): bool => $a->answersForTheRest());

        $this->assertSame([BreedingStepAnswer::FOR_SALE, BreedingStepAnswer::LATER], array_values($rest));
        $this->assertSame(BreedingStepKind::NEW_BATCH, BreedingStepAnswer::NEW_BATCH->kind());
    }

    public function test_a_step_is_undone_once_and_with_a_reason(): void
    {
        $step = $this->step(BreedingStepKind::WHOLE_BATCH, 7, 7);

        try {
            $step->void('  ', 1, '2026-12-22 10:00:00');
            $this->fail('A step cannot be undone without a reason.');
        } catch (BreedingStepException) {
            $this->assertFalse($step->isVoided());
        }

        $step->void(' Lote equivocado ', 1, '2026-12-22 10:00:00');
        $this->assertTrue($step->isVoided());
        $this->assertSame('Lote equivocado', $step->getVoidReason());

        $this->expectException(BreedingStepException::class);
        $step->void('Otra vez', 1, '2026-12-22 11:00:00');
    }

    public function test_the_whole_batch_stays_in_its_batch_and_the_others_change(): void
    {
        $this->assertSame(8, $this->step(BreedingStepKind::NEW_BATCH, 7, 8)->getTargetBatchId());

        foreach ([[BreedingStepKind::WHOLE_BATCH, 8], [BreedingStepKind::EXISTING_BATCH, 7]] as [$kind, $target]) {
            try {
                $this->step($kind, 7, $target);
                $this->fail("{$kind->value} accepted the wrong batch.");
            } catch (BreedingStepException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function step(BreedingStepKind $kind, int $source, int $target): BreedingStepEntity
    {
        return new BreedingStepEntity(null, 1, $kind, $source, $target, '2026-12-22', 2, 1, [new BreedingStepAnimal(10, true)]);
    }

    /** @param list<PlaceAnimal> $animals */
    private function batch(array $animals, string $activity = 'RECRIA', bool $breeding = true): PlaceBatch
    {
        return new PlaceBatch(1, 'Vaquillonas 3', true, false, $breeding, true, null, $animals, activityCode: $activity);
    }

    private function heifer(bool $pregnant = false): PlaceAnimal
    {
        return $this->animal(pregnant: $pregnant);
    }

    private function animal(bool $female = true, bool $pregnant = false, string $category = 'VAQUILLONA', ?bool $nursing = null): PlaceAnimal
    {
        $id = $this->nextId++;

        return new PlaceAnimal($id, "RH-{$id}", $female, true, true, null, $pregnant, $nursing, categoryCode: $category);
    }
}
