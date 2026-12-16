<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\Place\PlaceSnapshot;
use App\Core\ValueObjects\SireFacts;

/**
 * Who may share the place where the bulls of a natural service go out (analysis 03 §2, P12).
 *
 * Every female left with the bulls is exposed. The review sorts what stands in the place into
 * groups: what stops the start until animals move (another order, quarantine, fertile males), what
 * waits for the user's choice (unfit females, another batch with females) and what is only shown
 * (pregnant cows, calves at foot, males with no fertile period).
 */
final class PaddockOccupancyPolicy
{
    private const NAMED = 5;

    public function __construct(private readonly SireEligibility $sires)
    {
    }

    /**
     * @return list<PlaceGroup>
     */
    public function review(PlaceSnapshot $place): array
    {
        $groups = [];
        if ($place->otherOrderCode !== null) {
            // A juntada: each order keeps its own; the females of both meet the bulls of both.
            $groups[] = new PlaceGroup(
                'order',
                PlaceGroup::OTHER_ORDER,
                PlaceGroup::INFO,
                null,
                null,
                ucfirst($place->placeName()) . " ya tiene los toros de la orden {$place->otherOrderCode}: los dos servicios quedan juntos. "
                    . 'Cada orden sigue con sus lotes y sus toros, y mientras estén juntas las hembras de las dos quedan expuestas a los toros de ambas.'
            );
        }

        foreach ($place->batches as $batch) {
            if ($batch->quarantine) {
                $groups[] = new PlaceGroup(
                    "quarantine:{$batch->id}",
                    PlaceGroup::QUARANTINE,
                    PlaceGroup::BLOCK,
                    $batch->id,
                    $batch->name,
                    "{$batch->name} está en cuarentena en {$place->placeName()}: elegí otro lugar o mové el lote antes de soltar los toros."
                );
                continue;
            }
            array_push($groups, ...$this->batchGroups($batch, $place));
        }

        return $groups;
    }

    /**
     * Females of the batch that should not be with the bulls, each with why (P12). Pregnant females
     * and calves at foot are never in the list.
     *
     * @return list<array{id: int, tag: string, reason: string}>
     */
    public function unfitFemales(PlaceBatch $batch): array
    {
        $unfit = [];
        foreach ($batch->animals as $animal) {
            if (!$animal->female || $animal->pregnant) {
                continue;
            }
            $reason = $this->unfitReason($animal, $batch);
            if (is_string($reason)) {
                $unfit[] = ['id' => $animal->id, 'tag' => $animal->tag, 'reason' => $reason];
            }
        }

        return $unfit;
    }

    /**
     * Females a bull could get pregnant on the day: not pregnant, and of breeding age or not a calf at foot.
     *
     * @return list<array{id: int, tag: string}>
     */
    public function exposableFemales(PlaceBatch $batch): array
    {
        $females = [];
        foreach ($batch->animals as $animal) {
            if ($animal->female && !$animal->pregnant && $this->unfitReason($animal, $batch) !== false) {
                $females[] = ['id' => $animal->id, 'tag' => $animal->tag];
            }
        }

        return $females;
    }

    /**
     * Entire males of the batch in their fertile period on the date, other than the given bulls.
     *
     * @param list<int> $exceptIds
     * @return list<array{id: int, tag: string}>
     */
    public function fertileMales(PlaceBatch $batch, string $date, array $exceptIds = []): array
    {
        $males = [];
        foreach ($batch->animals as $animal) {
            if (!$animal->female && !in_array($animal->id, $exceptIds, true) && $animal->sire !== null && $this->fertileOn($animal->sire, $date, $batch->maleServiceAgeMonths)) {
                $males[] = ['id' => $animal->id, 'tag' => $animal->tag];
            }
        }

        return $males;
    }

    /**
     * What is still open for the start: a message per group key, empty when it can go ahead.
     *
     * @param list<PlaceGroup> $groups
     * @param list<PlaceDecision> $decisions
     * @return array<string, string>
     */
    public function unresolved(array $groups, array $decisions): array
    {
        $byGroup = [];
        foreach ($decisions as $decision) {
            $byGroup[$decision->group] = $decision;
        }

        $errors = [];
        foreach ($groups as $group) {
            if ($group->severity === PlaceGroup::BLOCK) {
                $errors[$group->key] = $group->message;
                continue;
            }
            if ($group->severity !== PlaceGroup::DECIDE) {
                continue;
            }
            $decision = $byGroup[$group->key] ?? null;
            if ($decision === null) {
                $errors[$group->key] = "Elegí qué hacer: {$group->message}";
            } elseif ($decision->action === PlaceGroup::CHANGE_PLACE) {
                $errors[$group->key] = 'Para hacer el servicio en otro lugar, cambiá el lugar antes de iniciar.';
            } elseif (!in_array($decision->action, $group->options, true)) {
                $errors[$group->key] = "Esa opción no corresponde: {$group->message}";
            }
        }

        return $errors;
    }

    /**
     * @return list<PlaceGroup>
     */
    private function batchGroups(PlaceBatch $batch, PlaceSnapshot $place): array
    {
        $apt = [];
        $unfit = [];
        $fertileMales = [];
        $pregnant = 0;
        $calves = 0;
        $otherMales = 0;

        foreach ($batch->animals as $animal) {
            if (!$animal->female) {
                if (in_array($animal->id, $place->bullIds, true)) {
                    continue;
                }
                if ($animal->sire !== null && $this->fertileOn($animal->sire, $place->date, $batch->maleServiceAgeMonths)) {
                    $fertileMales[] = ['id' => $animal->id, 'tag' => $animal->tag];
                } else {
                    $otherMales++;
                }
                continue;
            }
            if ($animal->pregnant) {
                $pregnant++;
                continue;
            }
            $reason = $this->unfitReason($animal, $batch);
            if ($reason === false) {
                $calves++;
            } elseif ($reason !== null) {
                $unfit[] = ['id' => $animal->id, 'tag' => $animal->tag, 'reason' => $reason];
            } else {
                $apt[] = ['id' => $animal->id, 'tag' => $animal->tag];
            }
        }

        $counts = ['apt' => count($apt), 'unfit' => count($unfit), 'pregnant' => $pregnant, 'calves_at_foot' => $calves, 'other_males' => $otherMales];
        $groups = [];

        if ($fertileMales !== []) {
            $groups[] = new PlaceGroup(
                "males:{$batch->id}",
                PlaceGroup::FERTILE_MALES,
                PlaceGroup::BLOCK,
                $batch->id,
                $batch->name,
                "En {$batch->name} hay machos enteros en edad de servir: {$this->tags($fertileMales)}. Movelos antes de soltar los toros o sumalos como toros de la orden.",
                $fertileMales
            );
        }

        if ($batch->served) {
            if ($unfit !== []) {
                $groups[] = new PlaceGroup(
                    "unfit:{$batch->id}",
                    PlaceGroup::UNFIT_IN_SERVED,
                    PlaceGroup::DECIDE,
                    $batch->id,
                    $batch->name,
                    'Dentro de ' . $batch->name . ' — ' . $this->females(count($unfit), 'no apta', 'no aptas') . ": {$this->tags($unfit)}.",
                    $unfit,
                    [PlaceGroup::SET_ASIDE, PlaceGroup::ACCEPT],
                    PlaceGroup::SET_ASIDE,
                    $counts
                );
            }
            $groups[] = new PlaceGroup(
                "served:{$batch->id}",
                PlaceGroup::SERVED,
                PlaceGroup::INFO,
                $batch->id,
                $batch->name,
                "{$batch->name} — " . $this->females(count($apt), 'vientre entra', 'vientres entran') . ' al servicio.',
                [],
                [],
                null,
                $counts
            );

            return $groups;
        }

        if ($apt !== [] && $batch->canBeServed) {
            $groups[] = new PlaceGroup(
                "batch:{$batch->id}",
                PlaceGroup::OTHER_BATCH,
                PlaceGroup::DECIDE,
                $batch->id,
                $batch->name,
                "Otro lote en {$place->placeName()} — {$batch->name}: " . $this->females(count($apt), 'vientre vacío', 'vientres vacíos')
                    . ($unfit !== [] ? ' y ' . $this->females(count($unfit), 'no apta', 'no aptas') : '') . '.',
                [...$apt, ...$unfit],
                [PlaceGroup::INCLUDE, PlaceGroup::MOVE, PlaceGroup::CHANGE_PLACE],
                PlaceGroup::INCLUDE,
                $counts
            );
        } elseif ($apt !== [] || $unfit !== []) {
            // Females that would be exposed without being the ones the service is for.
            $exposed = [...array_map(static fn (array $f): array => $f + ['reason' => 'Su lote no puede entrar a este servicio'], $apt), ...$unfit];
            $groups[] = new PlaceGroup(
                "batch:{$batch->id}",
                PlaceGroup::OTHER_BATCH,
                PlaceGroup::DECIDE,
                $batch->id,
                $batch->name,
                "Otro lote en {$place->placeName()} — {$batch->name}: " . $this->females(count($exposed), 'hembra no apta', 'hembras no aptas') . '.',
                $exposed,
                [PlaceGroup::MOVE, PlaceGroup::CHANGE_PLACE, PlaceGroup::ACCEPT],
                PlaceGroup::MOVE,
                $counts
            );
        } elseif ($pregnant + $calves + $otherMales > 0) {
            $groups[] = new PlaceGroup(
                "bystanders:{$batch->id}",
                PlaceGroup::BYSTANDERS,
                PlaceGroup::INFO,
                $batch->id,
                $batch->name,
                "{$batch->name} comparte {$place->placeName()} sin riesgo: preñadas, crías al pie o machos sin edad de servir.",
                [],
                [],
                null,
                $counts
            );
        }

        return $groups;
    }

    /**
     * Why a non-pregnant female should not be with the bulls; null when she is one the service is
     * for, false for a calf at foot (no age to conceive, normal beside her mother). Only a recorded
     * nursing makes her one: a calf with no mother on record is asked about like a weaned one.
     */
    private function unfitReason(PlaceAnimal $female, PlaceBatch $batch): string|false|null
    {
        if (!$female->reproductiveCategory) {
            return match ($female->nursing) {
                true => false,
                false => 'Ternera destetada',
                null => 'Ternera sin madre registrada',
            };
        }
        if (!$batch->breedingBatch) {
            return 'Lote de ' . ($batch->activityName ?? 'otra actividad');
        }
        if (!$female->breedingEligible) {
            return $female->exclusionLabel ?? 'Excluida de reproducción';
        }

        return null;
    }

    /** A male that can sire on the day: of service age (unknown birth = adult) and not castrated yet. */
    private function fertileOn(SireFacts $male, string $date, int $serviceAgeMonths): bool
    {
        $period = $this->sires->fertilePeriod($male, $serviceAgeMonths);
        if ($period === null) {
            return false;
        }

        return ($period['from'] === null || $period['from'] <= $date)
            && ($period['until'] === null || $period['until'] > $date);
    }

    private function females(int $count, string $one, string $many): string
    {
        return $count === 1 ? "1 {$one}" : "{$count} {$many}";
    }

    /** @param list<array{tag: string}> $animals */
    private function tags(array $animals): string
    {
        $named = array_column(array_slice($animals, 0, self::NAMED), 'tag');
        $others = count($animals) - count($named);

        return implode(', ', $named) . ($others > 0 ? " y {$others} más" : '');
    }
}
