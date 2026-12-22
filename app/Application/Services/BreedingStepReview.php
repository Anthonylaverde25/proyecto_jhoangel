<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\BatchEntity;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BatchCategoryFit;
use App\Core\Services\BreedingStepPolicy;
use App\Core\Services\HeiferDestinationPolicy;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;

/**
 * «¿Cómo pasan a Cría?»: what is asked about the pregnant females of each Recría batch when their
 * tacto closes, with the batches that can take them. Read by the screen, the AI and the step itself.
 */
final class BreedingStepReview
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IBreedingStepRepository $steps,
        private readonly IBatchRepository $batches,
        private readonly IBatchTypeRepository $batchTypes,
        private readonly PlaceBatchReader $placeBatches,
        private readonly ReplacementHeifers $replacement,
        private readonly BreedingStepPolicy $policy,
    ) {
    }

    /**
     * One question per Recría batch where the order leaves pregnant females.
     *
     * @param array<int, array{is_pregnant: bool}> $loading verdicts that come with the closing, by female
     * @return list<array<string, mixed>>
     */
    public function questionsForClosing(ServiceOrderEntity $order, array $loading = []): array
    {
        return array_map(
            fn (int $batchId): array => $this->question($this->batchForClosing($order, $batchId, $loading)),
            $this->batchIdsForClosing($order, $loading)
        );
    }

    /**
     * The batches where the pregnant females of the order are today and have to be asked about.
     *
     * @param array<int, array{is_pregnant: bool}> $loading
     * @return list<int>
     */
    public function batchIdsForClosing(ServiceOrderEntity $order, array $loading = []): array
    {
        $batchOf = [];
        foreach ($this->orders->getDiagnosisDetail((int) $order->getId(), $order->getCompanyId())['females'] as $female) {
            if ($female['current_batch_id'] !== null) {
                $batchOf[(int) $female['female_caravan_id']] = (int) $female['current_batch_id'];
            }
        }
        $decidable = array_flip($this->steps->decidablePregnant(array_values(array_unique($batchOf)), $order->getCompanyId(), (int) $order->getId()));
        $pregnant = array_filter($batchOf, static fn (int $id): bool => $loading[$id]['is_pregnant'] ?? isset($decidable[$id]), ARRAY_FILTER_USE_KEY);
        $batchIds = array_unique($pregnant);

        return array_values(array_filter(
            $batchIds,
            fn (int $batchId): bool => $this->policy->candidates($this->batchForClosing($order, $batchId, $loading)) !== []
        ));
    }

    /**
     * The batch with only the pregnancies that can be decided now.
     *
     * @param array<int, array{is_pregnant: bool}> $loading
     */
    public function batchForClosing(ServiceOrderEntity $order, int $batchId, array $loading = []): PlaceBatch
    {
        return $this->batch($batchId, $order->getCompanyId(), (int) $order->getId(), $loading);
    }

    /**
     * What is asked from the batch itself, outside a closing: the ones kept for sale are included,
     * marked, in case the rancher changed their mind. Null when there is nobody to pass.
     *
     * @return array<string, mixed>|null
     */
    public function questionForBatch(int $batchId, int $companyId): ?array
    {
        if ($this->batches->findById($batchId) === null) {
            return null;
        }
        $question = $this->question($this->batch($batchId, $companyId), $this->steps->calvedIn([$batchId], $companyId));
        if ($question['females'] === []) {
            return null;
        }
        $forSale = array_flip($this->steps->keptForSaleAmong(array_column($question['females'], 'caravan_id'), $companyId));

        return ['females' => array_map(static fn (array $f): array => $f + ['for_sale' => isset($forSale[$f['caravan_id']])], $question['females'])] + $question;
    }

    /** @param array<int, array{is_pregnant: bool}> $loading */
    public function batch(int $batchId, int $companyId, ?int $closingOrderId = null, array $loading = []): PlaceBatch
    {
        $batch = $this->placeBatches->read([$batchId], [$batchId], $companyId)[0];
        $decidable = array_flip($this->steps->decidablePregnant([$batchId], $companyId, $closingOrderId));

        return $batch->withAnimals(array_map(
            static fn (PlaceAnimal $a): PlaceAnimal => $a->withPregnancy($loading[$a->id]['is_pregnant'] ?? isset($decidable[$a->id])),
            $batch->animals
        ));
    }

    /** A heifer whose category does not say she stays as a mother: the user is asked. */
    public static function asksForReplacement(PlaceAnimal $animal): bool
    {
        return $animal->categoryCode === HeiferDestinationPolicy::HEIFER && $animal->subcategoryCode !== HeiferDestinationPolicy::REPLACEMENT;
    }

    /**
     * @param list<int> $calvedIds
     * @return array<string, mixed>
     */
    public function question(PlaceBatch $batch, array $calvedIds = []): array
    {
        $source = $this->batches->findById($batch->id);
        $paddock = $source?->getCurrentPaddock();
        $candidates = $this->policy->candidates($batch, $calvedIds);
        $problem = $this->policy->wholeBatchProblem($batch);
        $females = count(array_filter($batch->animals, static fn (PlaceAnimal $a): bool => $a->female && $a->nursing !== true));

        return [
            'batch_id' => $batch->id,
            'batch_name' => $batch->name,
            'paddock_id' => isset($paddock['id']) ? (int) $paddock['id'] : null,
            'paddock_name' => $paddock['name'] ?? null,
            'females' => array_map(static fn (PlaceAnimal $a): array => [
                'caravan_id' => $a->id,
                'identification' => $a->tag,
                'calved' => !$a->pregnant,
                'asks_replacement' => self::asksForReplacement($a),
                'weight' => $a->weight,
            ], $candidates),
            // Only told as suggested: the user picks it.
            'suggested' => $this->policy->suggested($batch, $calvedIds)?->value,
            'whole_batch_problem' => $problem,
            // The ones that would become Cría without being pregnant, if the whole batch passes.
            'not_pregnant' => $females - count($candidates),
            'targets' => $this->targets($batch, $candidates, isset($paddock['id']) ? (int) $paddock['id'] : null),
        ];
    }

    /**
     * Cría batches that can take them, the ones of the same paddock first. A Torada is not one.
     *
     * @param list<PlaceAnimal> $candidates
     * @return list<array{id: int, name: string, paddock_name: ?string, same_paddock: bool}>
     */
    private function targets(PlaceBatch $source, array $candidates, ?int $paddockId): array
    {
        $fit = new BatchCategoryFit($this->batchTypes->findAllActiveWithAcceptedCategories());
        $open = array_filter($this->batches->findAll(), fn (BatchEntity $b): bool => $this->policy->canReceive($b, $source->id));
        $maleOnly = array_flip($this->steps->maleOnlyAmong(array_values(array_map(static fn (BatchEntity $b): int => (int) $b->getId(), $open))));
        $targets = array_filter(
            $open,
            fn (BatchEntity $b): bool => !isset($maleOnly[(int) $b->getId()]) && $this->takesAll($fit, $b, $candidates)
        );
        $rows = array_map(static fn (BatchEntity $b): array => [
            'id' => (int) $b->getId(),
            'name' => $b->getName(),
            'paddock_name' => $b->getCurrentPaddock()['name'] ?? null,
            'same_paddock' => $paddockId !== null && (int) ($b->getCurrentPaddock()['id'] ?? 0) === $paddockId,
        ], array_values($targets));
        usort($rows, static fn (array $a, array $b): int => [$b['same_paddock'], $a['name']] <=> [$a['same_paddock'], $b['name']]);

        return $rows;
    }

    /** @param list<PlaceAnimal> $candidates */
    private function takesAll(BatchCategoryFit $fit, BatchEntity $target, array $candidates): bool
    {
        if (!$fit->isRestricted($target->getBatchTypeId())) {
            return true;
        }
        foreach ($candidates as $animal) {
            if ($animal->categoryId === null || $fit->accepts($target->getBatchTypeId(), $animal->categoryId, $animal->subcategoryId, AnimalSex::FEMALE)) {
                continue;
            }
            // Refused as she is, but not once she stays as replacement.
            $replacement = self::asksForReplacement($animal) ? $this->replacement->category() : null;
            if ($replacement === null || !$fit->accepts($target->getBatchTypeId(), $replacement['category_id'], $replacement['subcategory_id'], AnimalSex::FEMALE)) {
                return false;
            }
        }

        return true;
    }
}
