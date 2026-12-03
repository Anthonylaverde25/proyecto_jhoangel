<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Models\Caravan;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CastrationMethod;
use App\Core\Enums\DehorningMethod;
use App\Core\ValueObjects\CaravanNumber;
use App\Core\ValueObjects\CastrationRecord;
use App\Core\ValueObjects\DehorningRecord;
use App\Core\ValueObjects\DeathRecord;
use App\Core\ValueObjects\ExitRecord;
use App\Core\Enums\AnimalCategory;
use App\Core\Enums\AnimalSex;
use App\Core\ValueObjects\FemaleReproductiveDetails;
use App\Core\Entities\GestationEntity;
use App\Core\Enums\GestationStage;
use App\Core\ValueObjects\SireEntry;

class CaravanMapper
{
    /**
     * Convierte un modelo Eloquent a una entidad de dominio.
     */
    public static function toEntity(Caravan $model): CaravanEntity
    {
        $entity = self::buildEntity($model);
        $entity->setLastServiceFactOn(self::lastServiceFactOn($model, $entity));
        if ($model->relationLoaded('categoryRelation') && $model->categoryRelation !== null) {
            $entity->setReproductiveCategory((bool) $model->categoryRelation->is_reproductive);
        }
        $attributes = $model->getAttributes();
        if (array_key_exists('is_breeding_eligible', $attributes)) {
            $entity->setBreedingEligibility(new \App\Core\ValueObjects\BreedingEligibility(
                (bool) $attributes['is_breeding_eligible'],
                \App\Core\Enums\BreedingExclusionReason::tryFrom((string) ($attributes['breeding_exclusion_reason'] ?? ''))
            ));
        }

        return $entity;
    }

    private static function buildEntity(Caravan $model): CaravanEntity
    {
        $identification = $model->identification !== null && $model->identification !== ''
            ? new CaravanNumber((string) $model->identification)
            : null;

        if ($identification === null && $model->exists) {
            // An untagged calf is named after its mother: the lineage is needed to show it.
            $model->loadMissing('lineage.mother');
        }

        $breedName = $model->relationLoaded('breedRelation') && $model->breedRelation ? $model->breedRelation->name : null;
        $colorName = $model->relationLoaded('colorRelation') && $model->colorRelation ? $model->colorRelation->name : null;

        return new CaravanEntity(
            $model->id,
            $identification,
            (int) $model->teeth,
            $model->entry_weight ? (float) $model->entry_weight : null,
            $model->exit_weight ? (float) $model->exit_weight : null,
            $model->breed_id ? (int) $model->breed_id : null,
            $breedName,
            $model->color_id ? (int) $model->color_id : null,
            $colorName,
            $model->sex,
            $model->entry_date ? (is_string($model->entry_date) ? new \DateTime($model->entry_date) : $model->entry_date) : null,
            $model->created_at,
            $model->batch_id ? (int) $model->batch_id : null,
            $model->company_id ? (int) $model->company_id : null,
            $model->relationLoaded('batch') && $model->batch ? $model->batch->name : null,
            $model->relationLoaded('currentWeight') && $model->currentWeight ? (float) $model->currentWeight->weight : null,
            $model->relationLoaded('femaleDetail') && $model->femaleDetail ? new FemaleReproductiveDetails(
                $model->femaleDetail->is_empty,
                $model->femaleDetail->arrival_category
            ) : null,
            $model->relationLoaded('gestations') && $model->gestations ? $model->gestations->map(function ($g) {
                $sires = $g->relationLoaded('sires') && $g->sires ? $g->sires->map(function ($s) {
                    return new SireEntry(
                        (int) $s->id,
                        (string) $s->identification,
                        (bool) ($s->pivot->is_confirmed ?? false)
                    );
                })->toArray() : [];
                if ($g->relationLoaded('semenSires') && $g->semenSires) {
                    foreach ($g->semenSires as $ss) {
                        $sires[] = new SireEntry(
                            null,
                            (string) $ss->name,
                            (bool) ($ss->pivot->is_confirmed ?? false),
                            (int) $ss->id
                        );
                    }
                }

                return new GestationEntity(
                    $g->id,
                    $g->start_date ? (is_string($g->start_date) ? $g->start_date : $g->start_date->format('Y-m-d')) : null,
                    $g->estimated_due_date ? (is_string($g->estimated_due_date) ? $g->estimated_due_date : $g->estimated_due_date->format('Y-m-d')) : null,
                    $g->is_current,
                    $g->success !== null ? (bool) $g->success : null,
                    $g->loss_reason_id ? (int) $g->loss_reason_id : null,
                    $g->loss_notes,
                    $g->end_date ? (is_string($g->end_date) ? $g->end_date : $g->end_date->format('Y-m-d')) : null,
                    $g->notes,
                    $g->gestation_stage instanceof GestationStage
                        ? $g->gestation_stage
                        : ($g->gestation_stage !== null ? GestationStage::tryFrom((string) $g->gestation_stage) : null),
                    $g->gestation_months !== null ? (float) $g->gestation_months : null,
                    $sires,
                    $g->service_order_id ? (int) $g->service_order_id : null,
                    $g->calving_overdue_reported_at ? (is_string($g->calving_overdue_reported_at) ? substr($g->calving_overdue_reported_at, 0, 10) : $g->calving_overdue_reported_at->format('Y-m-d')) : null,
                    $g->relationLoaded('lossReason') ? $g->lossReason?->code : null,
                    $g->loss_gestation_months !== null ? (float) $g->loss_gestation_months : null,
                    (bool) ($g->calf_died_at_foot ?? false)
                );
            })->toArray() : [],
            $model->relationLoaded('lineage') && $model->lineage ? LineageMapper::toEntity($model->lineage) : null,
            $model->renspa ?? 'NO_DEFINIDO',
            $model->provider_id ? (int) $model->provider_id : null,
            $model->relationLoaded('provider') && $model->provider ? $model->provider->name : null,
            \App\Core\ValueObjects\CaravanProvenance::fromArray($model->provenance_metadata),
            $model->category_id ? (int) $model->category_id : null,
            $model->relationLoaded('categoryRelation') && $model->categoryRelation ? $model->categoryRelation->code : null,
            $model->relationLoaded('categoryRelation') && $model->categoryRelation ? $model->categoryRelation->name : null,
            $model->subcategory_id ? (int) $model->subcategory_id : null,
            $model->relationLoaded('subcategoryRelation') && $model->subcategoryRelation ? $model->subcategoryRelation->code : null,
            $model->relationLoaded('subcategoryRelation') && $model->subcategoryRelation ? $model->subcategoryRelation->name : null,
            // Read with withExists('openServiceExposures as is_in_service') by the repository.
            (bool) ($model->getAttributes()['is_in_service'] ?? false),
            $model->relationLoaded('batch') && $model->batch && $model->batch->relationLoaded('farm') && $model->batch->farm ? $model->batch->farm->name : null,
            $model->tagged_at instanceof \DateTimeInterface ? $model->tagged_at->format('Y-m-d') : ($model->tagged_at !== null ? substr((string) $model->tagged_at, 0, 10) : null),
            self::death($model),
            self::nursingCalvesCount($model),
            self::exit($model),
            self::castration($model),
            self::dehorning($model)
        );
    }

    private static function castration(Caravan $model): ?CastrationRecord
    {
        if (!$model->exists) {
            return null;
        }

        $model->loadMissing('activeCastration.fromCategory');
        $castration = $model->activeCastration;

        if ($castration === null) {
            return null;
        }

        return new CastrationRecord(
            (int) $castration->id,
            $castration->castrated_on instanceof \DateTimeInterface ? $castration->castrated_on->format('Y-m-d') : substr((string) $castration->castrated_on, 0, 10),
            $castration->method ? CastrationMethod::tryFrom($castration->method) : null,
            $castration->notes,
            $castration->fromCategory?->code
        );
    }

    private static function dehorning(Caravan $model): ?DehorningRecord
    {
        if (!$model->exists) {
            return null;
        }

        $model->loadMissing('activeDehorning.category');
        $dehorning = $model->activeDehorning;

        if ($dehorning === null) {
            return null;
        }

        return new DehorningRecord(
            id: (int) $dehorning->id,
            dehornedOn: $dehorning->dehorned_on instanceof \DateTimeInterface
                ? $dehorning->dehorned_on->format('Y-m-d')
                : substr((string) $dehorning->dehorned_on, 0, 10),
            method: $dehorning->method ? DehorningMethod::tryFrom($dehorning->method) : null,
            notes: $dehorning->notes,
            categoryId: $dehorning->category_id ? (int) $dehorning->category_id : null,
            categoryCode: $dehorning->category?->code,
            categoryName: $dehorning->category?->name
        );
    }

    /** The exit it left by, when the query loaded it (exitLine.exitOrder). */
    private static function exit(Caravan $model): ?ExitRecord
    {
        if (!$model->relationLoaded('exitLine') || $model->exitLine === null) {
            return null;
        }

        $line = $model->exitLine;

        return new ExitRecord(
            $line->exited_at?->format('Y-m-d') ?? '',
            (string) ($line->exitOrder?->code ?? ''),
            $line->exit_order_id
        );
    }

    /**
     * The day of her last service fact (exposure or tacto), which ends what a calf loss says of her.
     * Read with withMax when the query brought it; otherwise asked only when she has a loss to judge.
     */
    private static function lastServiceFactOn(Caravan $model, CaravanEntity $entity): ?string
    {
        $attributes = $model->getAttributes();

        if (array_key_exists('last_exposed_from', $attributes) || array_key_exists('last_diagnosed_at', $attributes)) {
            $dates = array_filter([
                $attributes['last_exposed_from'] ?? null,
                $attributes['last_diagnosed_at'] ?? null,
            ]);

            return $dates === [] ? null : substr((string) max($dates), 0, 10);
        }

        if (!$model->exists || $entity->latestCalfLoss() === null) {
            return null;
        }

        $dates = array_filter([
            $model->serviceExposures()->max('exposed_from'),
            $model->serviceExposures()->max('diagnosed_at'),
        ]);

        return $dates === [] ? null : substr((string) max($dates), 0, 10);
    }

    /**
     * Her own calves still at foot, for a female: read with withCount when the query brought it.
     */
    private static function nursingCalvesCount(Caravan $model): ?int
    {
        $attributes = $model->getAttributes();

        if (array_key_exists('nursing_calves_count', $attributes)) {
            return (int) $attributes['nursing_calves_count'];
        }

        $sex = $model->sex instanceof \BackedEnum ? $model->sex->value : $model->sex;

        if (!$model->exists || $sex !== \App\Core\Enums\AnimalSex::FEMALE->value) {
            return null;
        }

        return $model->offspringAsMother()->where('is_nursing', true)->count();
    }

    private static function death(Caravan $model): ?DeathRecord
    {
        if (!$model->exists) {
            return null;
        }

        // Read whenever it was not eager loaded: whether an animal is dead guards every flow.
        $model->loadMissing('death.cause');
        $death = $model->death;

        if ($death === null) {
            return null;
        }

        return new DeathRecord(
            $death->death_date instanceof \DateTimeInterface ? $death->death_date->format('Y-m-d') : substr((string) $death->death_date, 0, 10),
            (int) $death->death_cause_id,
            $death->cause?->name,
            $death->observations
        );
    }

    /**
     * Convierte una entidad de dominio a un modelo Eloquent.
     */
    public static function toModel(CaravanEntity $entity, ?Caravan $model = null): Caravan
    {
        if ($model === null) {
            $model = new Caravan();
        }

        $model->identification = $entity->findIdentification()?->getValue();
        $model->tagged_at = $entity->getTaggedAt();
        $model->category_id = $entity->getCategoryId();
        $model->subcategory_id = $entity->getSubcategoryId();
        $model->teeth = $entity->getTeeth();
        $model->entry_weight = $entity->getEntryWeight();
        $model->exit_weight = $entity->getExitWeight();
        $model->breed_id = $entity->getBreedId();
        $model->color_id = $entity->getColorId();
        $model->sex = $entity->getSex();
        $model->entry_date = $entity->getEntryDate();
        $model->batch_id = $entity->getBatchId();
        $model->renspa = $entity->getRenspa();
        $model->provider_id = $entity->getProviderId();
        $model->provenance_metadata = $entity->getProvenance()?->toArray();
        
        if ($entity->getCompanyId() !== null) {
            $model->company_id = $entity->getCompanyId();
        }

        return $model;
    }
}
