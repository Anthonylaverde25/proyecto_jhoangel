<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\EntryOrderCategoryEntity;
use App\Core\Entities\EntryOrderDestinationEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\DestinationSexScope;
use App\Core\Enums\SexComposition;
use App\Core\Exceptions\EntryOrderDomainException;

/**
 * Where the animals of an entry order go, declared by category line, and within a line by breed
 * and sex: "calves, males → batch A; calves, females → batch B; heifers, Angus → batch B; heifers,
 * Hereford → batch C". A received caravan already says its line, its breed and its sex, so it is
 * routed without asking anything more at the chute: to the rule of its breed and sex, else of its
 * breed, else of its sex, else of its whole line, else to the order's transit batch.
 *
 * Within a line the rules take one shape: by breed or for every breed, and within that, for the
 * whole group or one per sex — never both. A rule per sex only makes sense when the line admits
 * both sexes and the troop brings both; a rule per breed, for a breed the line may be of. What no
 * rule covers needs the transit batch. A caravan of a line distributed by breed that comes without
 * a declared breed of it is not foreseen here: the reception that receives it creates the transit
 * batch if the order has none.
 */
final readonly class EntryDestinationPlan
{
    /**
     * @param list<EntryOrderDestinationEntity> $rules
     */
    private function __construct(private array $rules)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param list<EntryOrderDestinationEntity> $rules
     */
    public static function of(array $rules): self
    {
        // By line, then by breed, and within a group the whole group first, then males, then females.
        $rank = [DestinationSexScope::ALL->value => 0, DestinationSexScope::MALE->value => 1, DestinationSexScope::FEMALE->value => 2];
        usort($rules, fn (EntryOrderDestinationEntity $a, EntryOrderDestinationEntity $b) => [$a->getCategoryPosition(), $a->getBreedPosition() ?? 0, $rank[$a->getSexScope()->value]]
            <=> [$b->getCategoryPosition(), $b->getBreedPosition() ?? 0, $rank[$b->getSexScope()->value]]);

        return new self(array_values($rules));
    }

    /**
     * @return list<EntryOrderDestinationEntity>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    /**
     * The own batches the rules send animals to, each once.
     *
     * @return list<int>
     */
    public function batchIds(): array
    {
        return array_values(array_unique(array_map(fn (EntryOrderDestinationEntity $r) => $r->getBatchId(), $this->rules)));
    }

    /**
     * The batch of an animal of this line, breed and sex, or null when no rule takes it: the most
     * precise rule wins (breed and sex, breed, sex, the whole line).
     */
    public function batchFor(int $categoryPosition, ?int $breedPosition, AnimalSex $sex): ?int
    {
        $best = null;
        $bestRank = PHP_INT_MAX;
        $scope = DestinationSexScope::of($sex);

        foreach ($this->rules as $rule) {
            if ($rule->getCategoryPosition() !== $categoryPosition) {
                continue;
            }

            $ruleBreed = $rule->getBreedPosition();

            if ($ruleBreed !== null && $ruleBreed !== $breedPosition) {
                continue;
            }

            if ($rule->getSexScope() !== DestinationSexScope::ALL && $rule->getSexScope() !== $scope) {
                continue;
            }

            $rank = ($ruleBreed !== null ? 0 : 2) + ($rule->getSexScope() !== DestinationSexScope::ALL ? 0 : 1);

            if ($rank < $bestRank) {
                $best = $rule->getBatchId();
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * Whether the animals of a line are sent to their batches by breed.
     */
    public function splitsByBreed(int $categoryPosition): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule->getCategoryPosition() === $categoryPosition && $rule->getBreedPosition() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rules that send animals to a batch.
     *
     * @return list<EntryOrderDestinationEntity>
     */
    public function rulesTo(int $batchId): array
    {
        return array_values(array_filter($this->rules, fn (EntryOrderDestinationEntity $r) => $r->getBatchId() === $batchId));
    }

    /**
     * Whether the animals of a line can go to two batches by sex: the line admits both and the
     * troop brings both.
     */
    public static function splittable(EntryOrderCategoryEntity $line, ?SexComposition $composition): bool
    {
        return $line->getCategorySex() === 'BOTH' && ($composition === SexComposition::MIXED || $composition === null);
    }

    /**
     * The sexes an animal of a line can have in this troop.
     *
     * @return list<AnimalSex>
     */
    public static function possibleSexes(EntryOrderCategoryEntity $line, ?SexComposition $composition): array
    {
        $bySex = match ($composition) {
            SexComposition::MALE => [AnimalSex::MALE],
            SexComposition::FEMALE => [AnimalSex::FEMALE],
            default => [AnimalSex::MALE, AnimalSex::FEMALE],
        };

        // Without the category's sex loaded, the troop's composition is all there is to go by.
        return $line->getCategorySex() === null
            ? $bySex
            : array_values(array_filter($bySex, fn (AnimalSex $sex) => $line->admits($sex)));
    }

    /**
     * The (line, breed, sex) groups the troop can bring that no rule takes: they go to the transit
     * batch. The breed is only told for a line distributed by breed (null otherwise).
     *
     * @return list<array{position: int, breed: ?int, sex: AnimalSex}>
     */
    public function uncovered(EntryTroop $troop): array
    {
        $uncovered = [];

        foreach ($troop->categoriesByPosition() as $position => $line) {
            $breeds = $this->splitsByBreed($position) ? array_keys($troop->breedsForLine($position)) : [null];

            foreach ($breeds as $breed) {
                foreach (self::possibleSexes($line, $troop->sexComposition) as $sex) {
                    if ($this->batchFor($position, $breed, $sex) === null) {
                        $uncovered[] = ['position' => $position, 'breed' => $breed, 'sex' => $sex];
                    }
                }
            }
        }

        return $uncovered;
    }

    /**
     * Every (line, breed, sex) group the troop can bring, at its finest — each breed of the line, or
     * none when the line declares no breed — with the batch the rules send it to (null: the transit
     * batch). It is how an AI client reads the plan without repeating which rule wins.
     *
     * @return list<array{position: int, breed: ?int, sex: AnimalSex, batch: ?int}>
     */
    public function groups(EntryTroop $troop): array
    {
        $groups = [];

        foreach ($troop->categoriesByPosition() as $position => $line) {
            $breeds = array_keys($troop->breedsForLine($position));

            foreach ($breeds !== [] ? $breeds : [null] as $breed) {
                foreach (self::possibleSexes($line, $troop->sexComposition) as $sex) {
                    $groups[] = ['position' => $position, 'breed' => $breed, 'sex' => $sex, 'batch' => $this->batchFor($position, $breed, $sex)];
                }
            }
        }

        return $groups;
    }

    /**
     * Whether every animal the troop can bring has a rule. An order without categories yet has
     * nothing to cover, and is not covered either: it needs its transit batch.
     */
    public function coversAll(EntryTroop $troop): bool
    {
        return $troop->categories !== [] && $this->uncovered($troop) === [];
    }

    /**
     * Each rule points to a line of the troop and to a breed the line may be of, once per sex;
     * splits by sex only a line that can be split; and a line keeps one shape.
     *
     * @throws EntryOrderDomainException
     */
    public function assertValid(EntryTroop $troop): void
    {
        $lines = $troop->categoriesByPosition();
        $seen = [];
        $byBreed = [];

        foreach ($this->rules as $rule) {
            $position = $rule->getCategoryPosition();
            $line = $lines[$position] ?? null;

            if ($line === null) {
                throw EntryOrderDomainException::invalid(
                    "El destino apunta a la categoría {$position}, que la orden no declara.",
                    'DESTINATION_CATEGORY_UNKNOWN',
                    'destinations'
                );
            }

            $name = $line->getCategoryName() ?? "la categoría {$position}";
            $breed = $rule->getBreedPosition();

            if ($breed !== null && !isset($troop->breedsForLine($position)[$breed])) {
                throw EntryOrderDomainException::invalid(
                    'El destino apunta a la raza ' . chr(64 + $breed) . ", que la compra no declara para {$name}.",
                    'DESTINATION_BREED_UNKNOWN',
                    'destinations'
                );
            }

            $group = $breed ?? 0;
            $scope = $rule->getSexScope();
            $label = self::labelOf($rule, $troop, false);

            if (isset($seen[$position][$group][$scope->value])) {
                throw EntryOrderDomainException::invalid(
                    "{$label} tiene dos destinos para " . ($scope === DestinationSexScope::ALL ? 'todos sus animales' : "los {$scope->label()}") . '.',
                    'DESTINATION_DUPLICATED',
                    'destinations'
                );
            }

            $seen[$position][$group][$scope->value] = $label;
            $byBreed[$position][$breed !== null ? 'breed' : 'line'] = true;

            if ($scope !== DestinationSexScope::ALL && !self::splittable($line, $troop->sexComposition)) {
                throw EntryOrderDomainException::invalid(
                    "{$name} no se separa por sexo: la categoría o la tropa es de un solo sexo. Elegí un destino para toda la categoría.",
                    'DESTINATION_SEX_NOT_SPLITTABLE',
                    'destinations'
                );
            }
        }

        foreach ($byBreed as $position => $shapes) {
            if (count($shapes) > 1) {
                $name = $lines[$position]->getCategoryName() ?? "La categoría {$position}";

                throw EntryOrderDomainException::invalid(
                    "{$name} tiene destinos por raza y otro para todas sus razas: elegí una de las dos formas.",
                    'DESTINATION_SCOPE_CONFLICT',
                    'destinations'
                );
            }
        }

        foreach ($seen as $groups) {
            foreach ($groups as $scopes) {
                if (isset($scopes[DestinationSexScope::ALL->value]) && count($scopes) > 1) {
                    throw EntryOrderDomainException::invalid(
                        "{$scopes[DestinationSexScope::ALL->value]} tiene un destino para todos y otro por sexo: elegí una de las dos formas.",
                        'DESTINATION_SCOPE_CONFLICT',
                        'destinations'
                    );
                }
            }
        }
    }

    /**
     * The plan adjusted to a rewritten troop: rules of a line that is gone, or of a breed the line
     * can no longer be of, are dropped; a rule per sex of a line that can no longer be split
     * becomes the rule of its whole group when its sex is the only one left, or is dropped.
     *
     * @return array{plan: self, dropped: list<EntryOrderDestinationEntity>}
     */
    public function adjustedTo(EntryTroop $troop): array
    {
        $lines = $troop->categoriesByPosition();
        $kept = [];
        $dropped = [];

        foreach ($this->rules as $rule) {
            $position = $rule->getCategoryPosition();
            $line = $lines[$position] ?? null;
            $breed = $rule->getBreedPosition();

            if ($line === null || ($breed !== null && !isset($troop->breedsForLine($position)[$breed]))) {
                $dropped[] = $rule;
                continue;
            }

            $scope = $rule->getSexScope();

            if ($scope === DestinationSexScope::ALL || self::splittable($line, $troop->sexComposition)) {
                $kept[] = $rule;
                continue;
            }

            $possible = self::possibleSexes($line, $troop->sexComposition);
            $groupTaken = array_filter(
                $kept,
                fn (EntryOrderDestinationEntity $k) => $k->getCategoryPosition() === $position && $k->getBreedPosition() === $breed
            );

            if (count($possible) === 1 && DestinationSexScope::of($possible[0]) === $scope && $groupTaken === []) {
                $kept[] = $rule->withScope(DestinationSexScope::ALL);
            } else {
                $dropped[] = $rule;
            }
        }

        return ['plan' => self::of($kept), 'dropped' => $dropped];
    }

    /**
     * Whether two plans send the same animals to the same batches.
     */
    public function equals(self $other): bool
    {
        $key = fn (self $plan) => array_map(
            fn (EntryOrderDestinationEntity $r) => "{$r->getCategoryPosition()}:{$r->getBreedPosition()}:{$r->getSexScope()->value}:{$r->getBatchId()}",
            $plan->rules
        );

        return $key($this) === $key($other);
    }

    /**
     * What a rule takes, in words: "Vaquillona · Angus Negro · machos", or the category alone for
     * the whole line.
     */
    public static function labelOf(EntryOrderDestinationEntity $rule, EntryTroop $troop, bool $withSex = true): string
    {
        $position = $rule->getCategoryPosition();
        $parts = [($troop->categoriesByPosition()[$position] ?? null)?->getCategoryName() ?? "Categoría {$position}"];
        $breed = $rule->getBreedPosition();

        if ($breed !== null) {
            $label = ($troop->breedsByPosition()[$breed] ?? null)?->getLabel() ?? '';
            $parts[] = $label !== '' ? $label : 'Raza ' . chr(64 + $breed);
        }

        if ($withSex && $rule->getSexScope() !== DestinationSexScope::ALL) {
            $parts[] = $rule->getSexScope()->label();
        }

        return implode(' · ', $parts);
    }
}
