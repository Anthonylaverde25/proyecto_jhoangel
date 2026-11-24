<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\EntryOrderBreedEntity;
use App\Core\Entities\EntryOrderCategoryEntity;
use App\Core\Enums\SexComposition;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\ValueObjects\EntryTroop;
use App\Models\AnimalCategory;
use App\Models\Breed;
use App\Models\Color;
use App\Models\Farm;
use App\Models\Partner;
use Illuminate\Support\Facades\DB;

/**
 * The rules of a troop that need the catalogues. EntryTroop already guarantees what its own values
 * can tell (head and sex counts, age, weights, repeated breeds and categories); this checks what
 * they point to.
 */
final class EntryOrderValidator
{
    /**
     * The troop, valid, with the name and sex of each category and the name of each breed: what a
     * reception in the same operation ("Registrar ingreso") reads to tell each animal's category
     * and to word its incidents.
     *
     * @throws EntryOrderDomainException
     */
    public function assertValid(EntryTroop $troop, int $companyId): EntryTroop
    {
        $this->assertOrigin($troop, $companyId);
        $troop = $this->assertCategories($troop);
        $troop = $this->assertBreeds($troop);

        return $this->assertBreedSexes($troop);
    }

    /**
     * Males and females by breed ("5 Angus: 2 machos y 3 hembras"), declared only for a category of
     * both sexes (Ternero) in a troop of both sexes: the other categories take their sex from the
     * category. Both counts or neither; they make the breed's head; a line that splits one breed
     * splits all of them. The troop's males and females follow from them: when the purchase did not
     * send them they are taken from the breeds, and when it did they must agree.
     *
     * @throws EntryOrderDomainException
     */
    private function assertBreedSexes(EntryTroop $troop): EntryTroop
    {
        $counted = array_filter($troop->breeds, fn (EntryOrderBreedEntity $b) => $b->hasSexCounts());

        if ($counted === []) {
            return $troop;
        }

        $lines = $troop->categoriesByPosition();
        $breeds = [];

        foreach ($troop->breeds as $breed) {
            if (!$breed->hasSexCounts()) {
                $breeds[] = $breed;
                continue;
            }

            $line = $breed->getCategoryPosition() !== null ? ($lines[$breed->getCategoryPosition()] ?? null) : null;
            $label = "{$breed->getLetter()} · {$breed->getLabel()}";

            if ($line === null || $line->getCategorySex() !== 'BOTH' || $troop->sexComposition !== SexComposition::MIXED) {
                throw EntryOrderDomainException::invalid(
                    "La raza {$label} no lleva machos y hembras: sólo se declaran para terneros de ambos sexos; en las demás categorías el sexo lo da la categoría.",
                    'BREED_SEX_NOT_EXPECTED',
                    'breeds'
                );
            }

            $males = $breed->getMaleCount();
            $females = $breed->getFemaleCount();

            if ($males === null || $females === null) {
                throw EntryOrderDomainException::invalid("Indicá machos y hembras de la raza {$label}, o ninguno de los dos.", 'BREED_SEX_COUNTS_MISSING', 'breeds');
            }

            if ($breed->getHeadCount() !== null && $males + $females !== $breed->getHeadCount()) {
                throw EntryOrderDomainException::invalid(
                    "Machos ({$males}) y hembras ({$females}) de la raza {$label} suman " . ($males + $females) . ", pero la raza tiene {$breed->getHeadCount()} cabezas.",
                    'BREED_SEX_COUNTS_MISMATCH',
                    'breeds'
                );
            }

            // The head of the breed are its males and females.
            $breeds[] = new EntryOrderBreedEntity(
                id: $breed->getId(),
                position: $breed->getPosition(),
                breedId: $breed->getBreedId(),
                colorId: $breed->getColorId(),
                breedName: $breed->getBreedName(),
                colorName: $breed->getColorName(),
                categoryPosition: $breed->getCategoryPosition(),
                headCount: $males + $females,
                maleCount: $males,
                femaleCount: $females
            );
        }

        $troop = $troop->withBreeds($breeds);
        $males = 0;
        $females = 0;

        foreach ($lines as $position => $line) {
            if ($line->getCategorySex() === 'M') {
                $males += (int) $line->getHeadCount();
                continue;
            }

            if ($line->getCategorySex() === 'H') {
                $females += (int) $line->getHeadCount();
                continue;
            }

            $ofLine = array_filter($troop->breeds, fn (EntryOrderBreedEntity $b) => $b->getCategoryPosition() === $position);
            $split = array_filter($ofLine, fn (EntryOrderBreedEntity $b) => $b->hasSexCounts());

            if ($split === []) {
                // A line of both sexes without its split: the troop's totals stay as declared.
                return $troop;
            }

            if (count($split) < count($ofLine)) {
                throw EntryOrderDomainException::invalid(
                    'Indicá machos y hembras de cada raza de ' . ($line->getCategoryName() ?? "la categoría {$position}") . ', o de ninguna.',
                    'BREED_SEX_INCOMPLETE',
                    'breeds'
                );
            }

            $males += array_sum(array_map(fn (EntryOrderBreedEntity $b) => (int) $b->getMaleCount(), $split));
            $females += array_sum(array_map(fn (EntryOrderBreedEntity $b) => (int) $b->getFemaleCount(), $split));
        }

        if ($troop->maleCount === null && $troop->femaleCount === null) {
            return $troop->withSexCounts($males, $females);
        }

        if ($troop->maleCount !== $males || $troop->femaleCount !== $females) {
            throw EntryOrderDomainException::invalid(
                "Por raza son {$males} machos y {$females} hembras, pero la tropa declara {$troop->maleCount} y {$troop->femaleCount}.",
                'SEX_COUNTS_CONTRADICT_BREEDS',
                'male_count'
            );
        }

        return $troop;
    }

    private function assertOrigin(EntryTroop $troop, int $companyId): void
    {
        $provider = Partner::find($troop->providerId);

        if ($provider === null || !$provider->is_active) {
            throw EntryOrderDomainException::invalid('El proveedor no existe o está inactivo.', 'PROVIDER_INVALID', 'provider_id');
        }

        $farm = Farm::withoutGlobalScopes()->where('company_id', $companyId)->find($troop->farmId);

        if ($farm === null || (int) $farm->provider_id !== $troop->providerId) {
            throw EntryOrderDomainException::invalid(
                "El establecimiento elegido no es de {$provider->name}.",
                'FARM_NOT_OF_PROVIDER',
                'farm_id'
            );
        }
    }

    /**
     * Each category exists and admits the declared sexes. A troop of one sex only holds categories
     * that admit it. A troop of both sexes holds categories of either, and its males and females
     * have to fit them: 30 Novillito are 30 males at least.
     */
    private function assertCategories(EntryTroop $troop): EntryTroop
    {
        if ($troop->categories === []) {
            return $troop;
        }

        $catalogue = AnimalCategory::whereIn('id', array_map(fn ($line) => $line->getCategoryId(), $troop->categories))
            ->get(['id', 'name', 'sex'])
            ->keyBy('id');
        $composition = $troop->sexComposition;
        $onlyOf = ['M' => 0, 'H' => 0];
        $admits = ['M' => false, 'H' => false];
        $described = [];

        foreach ($troop->categoriesByPosition() as $line) {
            $category = $catalogue->get($line->getCategoryId());

            if ($category === null) {
                throw EntryOrderDomainException::invalid("La categoría {$line->getPosition()} no existe.", 'CATEGORY_INVALID', 'categories');
            }

            $sex = strtoupper((string) $category->sex);
            $described[] = new EntryOrderCategoryEntity(
                id: $line->getId(),
                position: $line->getPosition(),
                categoryId: $line->getCategoryId(),
                headCount: $line->getHeadCount(),
                categoryName: (string) $category->name,
                categorySex: $sex
            );

            if ($composition !== null && $composition !== SexComposition::MIXED && !$composition->allowsCategorySex($sex)) {
                throw EntryOrderDomainException::invalid(
                    "La categoría {$category->name} no admite una tropa de {$composition->label()}.",
                    'SEX_NOT_ALLOWED_BY_CATEGORY',
                    'sex_composition'
                );
            }

            $admits['M'] = $admits['M'] || $sex !== 'H';
            $admits['H'] = $admits['H'] || $sex !== 'M';

            if (isset($onlyOf[$sex])) {
                $onlyOf[$sex] += (int) $line->getHeadCount();
            }
        }

        if ($composition !== SexComposition::MIXED) {
            return $troop->withCategories($described);
        }

        foreach (['M' => 'machos', 'H' => 'hembras'] as $sex => $word) {
            if (!$admits[$sex]) {
                throw EntryOrderDomainException::invalid(
                    "Ninguna de las categorías admite {$word}: la tropa no puede ser de ambos sexos.",
                    'SEX_NOT_ALLOWED_BY_CATEGORY',
                    'sex_composition'
                );
            }
        }

        foreach (['M' => [$troop->maleCount, 'machos', 'male_count'], 'H' => [$troop->femaleCount, 'hembras', 'female_count']] as $sex => [$declared, $word, $field]) {
            if ($declared !== null && $onlyOf[$sex] > $declared) {
                throw EntryOrderDomainException::invalid(
                    "Las categorías declaran {$onlyOf[$sex]} {$word}, pero la tropa trae {$declared}.",
                    'SEX_COUNTS_CONTRADICT_CATEGORIES',
                    $field
                );
            }
        }

        return $troop->withCategories($described);
    }

    private function assertBreeds(EntryTroop $troop): EntryTroop
    {
        $described = [];

        foreach ($troop->breeds as $line) {
            $breed = Breed::find($line->getBreedId());

            if ($breed === null) {
                throw EntryOrderDomainException::invalid("La raza {$line->getLetter()} no existe.", 'BREED_INVALID', 'breeds');
            }

            $color = $line->getColorId() !== null ? Color::find($line->getColorId()) : null;
            $described[] = new EntryOrderBreedEntity(
                id: $line->getId(),
                position: $line->getPosition(),
                breedId: $line->getBreedId(),
                colorId: $line->getColorId(),
                breedName: (string) $breed->name,
                colorName: $color?->name,
                categoryPosition: $line->getCategoryPosition(),
                headCount: $line->getHeadCount(),
                maleCount: $line->getMaleCount(),
                femaleCount: $line->getFemaleCount()
            );

            if ($line->getColorId() === null) {
                continue;
            }

            $allowed = DB::table('breed_color')
                ->where('breed_id', $breed->id)
                ->where('color_id', $line->getColorId())
                ->exists();

            if (!$allowed) {
                throw EntryOrderDomainException::invalid(
                    "El pelaje elegido no corresponde a la raza {$breed->name}.",
                    'COLOR_NOT_OF_BREED',
                    'breeds'
                );
            }
        }

        return $troop->withBreeds($described);
    }
}
