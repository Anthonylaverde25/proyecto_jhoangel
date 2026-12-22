<?php

declare(strict_types=1);

namespace App\Application\UseCases\BreedingSteps;

use App\Application\Services\BatchEntryGuard;
use App\Application\Services\ReplacementHeifers;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\BreedingStepEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\BreedingStepKind;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IExitSaleReversalRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\BreedingStepAnimal;
use DateTimeImmutable;

/**
 * Reads what undoing a step to Cría has to put back, changing nothing. One that calved or left
 * since then blocks it: her calf or her exit happened in Cría. Weighings and paddock moves do not.
 */
final class BreedingStepVoidPlanner
{
    private const NAMED = 5;

    public function __construct(
        private readonly IBreedingStepRepository $steps,
        private readonly ICaravanRepository $caravans,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
        private readonly IExitSaleReversalRepository $reversal,
        private readonly ReplacementHeifers $replacement,
        private readonly BatchEntryGuard $entryGuard,
    ) {
    }

    public function plan(BreedingStepEntity $step): BreedingStepVoidPlan
    {
        $source = $this->batches->findById($step->getSourceBatchId());
        $target = $this->batches->findById($step->getTargetBatchId());
        if ($step->isVoided()) {
            return new BreedingStepVoidPlan($step, $source, $target, ['Este paso a Cría ya se deshizo.']);
        }
        if ($source === null || $target === null) {
            return new BreedingStepVoidPlan($step, $source, $target, ['Ya no existe el lote del que salieron.']);
        }

        $ids = array_map(static fn (BreedingStepAnimal $a): int => $a->caravanId, $step->getAnimals());
        $caravans = $this->caravansOf($ids);
        $blockers = $this->blockers($step, $source, $target, $ids, $caravans);
        if ($blockers !== []) {
            return new BreedingStepVoidPlan($step, $source, $target, $blockers);
        }

        [$categories, $effects] = $this->categories($step, $caravans);
        if (!$step->getKind()->movesAnimals()) {
            return new BreedingStepVoidPlan($step, $source, $target, [], [
                "{$target->getName()} vuelve a Recría. Ningún animal cambia de lote.",
                ...$effects,
                ...$this->after($step),
            ], $caravans, $categories);
        }

        $stay = $this->stayEmptiedBy($step, $source);
        $closes = $step->getKind() === BreedingStepKind::NEW_BATCH && $target->isActive()
            && array_diff($this->steps->animalsIn((int) $target->getId(), $step->getCompanyId()), $ids) === [];
        $count = count($ids);

        return new BreedingStepVoidPlan($step, $source, $target, [], array_values(array_filter([
            $count === 1 ? "{$this->names($ids, $caravans)} vuelve a {$source->getName()}." : "{$count} animales vuelven a {$source->getName()}.",
            !$source->isActive() ? "{$source->getName()} se vuelve a activar." : null,
            $stay !== null ? "{$source->getName()} vuelve a {$stay['paddock']}." : null,
            $closes ? "{$target->getName()} queda vacío y se cierra." : null,
            ...$effects,
            ...$this->after($step),
        ])), $caravans, $categories, $closes, $stay['id'] ?? null);
    }

    /**
     * @param list<int> $ids
     * @param array<int, CaravanEntity> $caravans
     * @return list<string>
     */
    private function blockers(BreedingStepEntity $step, BatchEntity $source, BatchEntity $target, array $ids, array $caravans): array
    {
        $blockers = [];
        $targetId = (int) $target->getId();
        $moves = $step->getKind()->movesAnimals();
        $last = $this->reversal->lastMovementIds($ids);

        $gone = [];
        foreach ($step->getAnimals() as $animal) {
            $caravan = $caravans[$animal->caravanId] ?? null;
            $moved = $moves && ($last[$animal->caravanId] ?? null) !== $animal->movementId;
            if ($caravan === null || $caravan->getBatchId() !== $targetId || $moved) {
                $gone[] = $animal->caravanId;
            }
        }
        if ($gone !== []) {
            $blockers[] = $this->names($gone, $caravans) . (count($gone) === 1 ? ' ya salió' : ' ya salieron') . " de {$target->getName()}, o tuvo movimientos después del paso.";
        }

        $calved = $this->calvedAfter($step, $ids);
        if ($calved !== []) {
            $blockers[] = $this->names($calved, $caravans) . (count($calved) === 1 ? ' ya parió' : ' ya parieron') . ' en Cría.';
        }

        if ($moves) {
            if ($source->getActivityId() !== $step->getFromActivityId()) {
                $blockers[] = "{$source->getName()} ya no es un lote de Recría: deshacé primero ese cambio.";
            }

            return $blockers;
        }

        // Whoever came in since then has to fit the type the batch goes back to.
        $entered = $this->caravansOf(array_values(array_diff($this->steps->animalsIn($targetId, $step->getCompanyId()), $ids)));
        $refused = array_filter($entered, fn (CaravanEntity $c): bool => !$this->entryGuard->fit()->acceptsCaravan($step->getFromBatchTypeId(), $c));
        if ($refused !== []) {
            $type = $this->entryGuard->fit()->typeName($step->getFromBatchTypeId());
            $blockers[] = $this->names(array_keys($refused), $entered) . (count($refused) === 1 ? ' entró' : ' entraron') . " después y no va en un lote de {$type}: pasalo antes a otro lote.";
        }

        return $blockers;
    }

    /**
     * A calving of the same day came after the step only for the ones that passed pregnant.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function calvedAfter(BreedingStepEntity $step, array $ids): array
    {
        $pregnant = array_map(
            static fn (BreedingStepAnimal $a): int => $a->caravanId,
            array_values(array_filter($step->getAnimals(), static fn (BreedingStepAnimal $a): bool => $a->wasPregnant))
        );
        $nextDay = (new DateTimeImmutable($step->getSteppedOn()))->modify('+1 day')->format('Y-m-d');

        return array_values(array_intersect($ids, [
            ...$this->steps->calvedSince($pregnant, $step->getSteppedOn(), $step->getCompanyId()),
            ...$this->steps->calvedSince(array_values(array_diff($ids, $pregnant)), $nextDay, $step->getCompanyId()),
        ]));
    }

    /**
     * The ones the step made replacement go back to what they were, unless changed again since.
     *
     * @param array<int, CaravanEntity> $caravans
     * @return array{0: array<int, array{category_id: int, subcategory_id: ?int}>, 1: list<string>}
     */
    private function categories(BreedingStepEntity $step, array $caravans): array
    {
        $changed = array_filter($step->getAnimals(), static fn (BreedingStepAnimal $a): bool => $a->becameReplacement && $a->fromCategoryId !== null);
        if ($changed === []) {
            return [[], []];
        }

        $replacement = $this->replacement->category();
        $back = [];
        foreach ($changed as $animal) {
            $caravan = $caravans[$animal->caravanId];
            if ($caravan->getCategoryId() === $replacement['category_id'] && $caravan->getSubcategoryId() === $replacement['subcategory_id']) {
                $back[$animal->caravanId] = ['category_id' => (int) $animal->fromCategoryId, 'subcategory_id' => $animal->fromSubcategoryId];
            }
        }
        $count = count($back);
        $kept = count($changed) - $count;

        return [$back, array_values(array_filter([
            match (true) { $count === 0 => null, $count === 1 => '1 deja de ser de Reposición y vuelve a su categoría anterior.', default => "{$count} dejan de ser de Reposición y vuelven a su categoría anterior." },
            match (true) { $kept === 0 => null, $kept === 1 => '1 cambió de categoría después: conserva la última.', default => "{$kept} cambiaron de categoría después: conservan la última." },
        ]))];
    }

    /** @return list<string> */
    private function after(BreedingStepEntity $step): array
    {
        return array_values(array_filter([
            $step->getServiceOrderId() !== null ? 'La orden de servicio sigue cerrada, con su mismo resultado.' : null,
            'Vuelve el aviso de preñadas en Recría, para decidir de nuevo.',
        ]));
    }

    /** @return array{id: int, paddock: string}|null the stay the step closed by leaving the batch empty */
    private function stayEmptiedBy(BreedingStepEntity $step, BatchEntity $source): ?array
    {
        $sourceId = (int) $source->getId();
        if ($this->paddocks->openStayOf($sourceId, $step->getCompanyId()) !== null) {
            return null;
        }
        $last = $this->paddocks->lastStayOf($sourceId, $step->getCompanyId());
        if ($last === null || $last->exitSource !== PaddockStayExitSource::BATCH_EMPTIED || substr((string) $last->leftOn, 0, 10) < $step->getSteppedOn()) {
            return null;
        }

        return ['id' => $last->id, 'paddock' => $last->paddockName ?? 'su potrero'];
    }

    /**
     * @param list<int> $ids
     * @return array<int, CaravanEntity>
     */
    private function caravansOf(array $ids): array
    {
        $found = [];
        foreach ($ids as $id) {
            $caravan = $this->caravans->findById($id);
            if ($caravan !== null) {
                $found[$id] = $caravan;
            }
        }

        return $found;
    }

    /**
     * @param list<int> $ids
     * @param array<int, CaravanEntity> $caravans
     */
    private function names(array $ids, array $caravans): string
    {
        $names = array_map(static fn (int $id): string => isset($caravans[$id]) ? $caravans[$id]->label() : "Animal {$id}", array_slice($ids, 0, self::NAMED));
        $more = count($ids) - count($names);
        if ($more > 0) {
            return implode(', ', $names) . " y {$more} más";
        }
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . " y {$last}";
    }
}
