<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Entities\BreedingStepEntity;
use App\Core\Enums\BreedingStepKind;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\ValueObjects\BreedingStepAnimal;
use App\Models\CaravanGestation;

/** What a step to Cría keeps, and the answer «son para venta», that belongs to one pregnancy. */
class BreedingStepRepositoryTest extends ServiceFieldTestCase
{
    public function test_a_step_is_kept_with_its_animals_and_undone(): void
    {
        $repository = app(IBreedingStepRepository::class);
        $source = $this->batch('Vaquillonas 3', $this->recria, females: 2);
        $target = $this->batch('Primera parición', $this->cria);
        [$first, $second] = $this->femaleIds($source);

        $saved = $repository->save(new BreedingStepEntity(
            id: null,
            companyId: (int) $this->company->id,
            kind: BreedingStepKind::NEW_BATCH,
            sourceBatchId: (int) $source->id,
            targetBatchId: (int) $target->id,
            steppedOn: $this->day(0),
            fromActivityId: $this->recria,
            toActivityId: $this->cria,
            animals: [new BreedingStepAnimal($first, true), new BreedingStepAnimal($second, false, becameReplacement: true)],
        ));

        $found = $repository->findById((int) $saved->getId(), (int) $this->company->id);
        $this->assertSame([$first, $second], $found?->getCaravanIds());
        $this->assertTrue($found->getAnimals()[1]->becameReplacement);
        $this->assertFalse($found->isVoided());
        // Another company never reads it.
        $this->assertNull($repository->findById((int) $saved->getId(), (int) $this->company->id + 1000));

        $found->void('Lote equivocado', null, now()->format('Y-m-d H:i:s'));
        $repository->markVoided($found);
        $undone = $repository->findById((int) $saved->getId(), (int) $this->company->id);
        $this->assertTrue($undone?->isVoided());
        $this->assertSame('Lote equivocado', $undone->getVoidReason());
    }

    public function test_kept_for_sale_ends_with_the_pregnancy(): void
    {
        $repository = app(IBreedingStepRepository::class);
        $company = (int) $this->company->id;
        $batch = $this->batch('Vaquillonas 8', $this->recria, females: 2);
        [$first, $second] = $this->femaleIds($batch);
        $pregnancy = $this->pregnancy($first);

        // The empty one has no pregnancy to mark, and another company marks nothing.
        $this->assertSame(0, $repository->keepForSale([$first], $company + 1000, null));
        $this->assertSame(1, $repository->keepForSale([$first, $second], $company, null));
        $this->assertSame([$first], $repository->keptForSaleAmong([$first, $second], $company));

        $pregnancy->update(['is_current' => false]);
        $this->pregnancy($first);
        $this->assertSame([], $repository->keptForSaleAmong([$first], $company));

        $repository->keepForSale([$first], $company, null);
        $repository->clearKeptForSale([$first], $company);
        $this->assertSame([], $repository->keptForSaleAmong([$first], $company));
    }

    private function pregnancy(int $caravanId): CaravanGestation
    {
        return CaravanGestation::create(['caravan_id' => $caravanId, 'start_date' => $this->day(-60), 'is_current' => true]);
    }
}
