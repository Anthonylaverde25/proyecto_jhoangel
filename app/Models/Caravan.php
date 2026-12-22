<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Infrastructure\Persistence\Support\LastEmptyTacto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\GestationStatus;
use App\Core\Enums\ServiceOrderMaleStatus;
use App\Core\Enums\ServiceOrderStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Caravan extends Model
{
    use BelongsToCompany;

    /**
     * @var string[]
     */
    protected $fillable = [
        'company_id',
        'batch_id',
        'batch_assigned_at',
        'provider_id',
        'renspa',
        'provenance_metadata',
        'breed_id',
        'breed_source',
        'color_id',
        'identification',
        'tagged_at',
        'category_id',
        'subcategory_id',
        'teeth',
        'entry_weight',
        'exit_weight',
        'sex',
        'is_breeding_eligible',
        'breeding_exclusion_reason',
        'entry_date',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'identification' => 'string',
        'tagged_at' => 'date:Y-m-d',
        'category_id' => 'integer',
        'subcategory_id' => 'integer',
        'teeth' => 'integer',
        'entry_weight' => 'decimal:2',
        'exit_weight' => 'decimal:2',
        'entry_date' => 'date:Y-m-d',
        'batch_id' => 'integer',
        'batch_assigned_at' => 'datetime',
        'provider_id' => 'integer',
        'renspa' => 'string',
        'provenance_metadata' => 'array',
        'breed_id' => 'integer',
        'color_id' => 'integer',
        'sex' => AnimalSex::class,
        'is_breeding_eligible' => 'boolean',
    ];

    /**
     * Get the provider associated with the caravan.
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'provider_id');
    }

    /**
     * Get the batch associated with the caravan.
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /**
     * Get the weight records for the caravan.
     */
    public function weights(): HasMany
    {
        return $this->hasMany(CaravanWeight::class);
    }

    /**
     * Get the current weight record for the caravan.
     */
    public function currentWeight(): HasOne
    {
        return $this->hasOne(CaravanWeight::class)->where('current', true);
    }

    /**
     * Body condition scores of the caravan (official scale 1 to 5), oldest first.
     */
    public function bodyConditions(): HasMany
    {
        return $this->hasMany(CaravanBodyCondition::class);
    }

    /**
     * Get the current body condition record for the caravan.
     */
    public function currentBodyCondition(): HasOne
    {
        return $this->hasOne(CaravanBodyCondition::class)->where('current', true);
    }

    /**
     * Get the breed associated with the caravan.
     */
    public function breedRelation(): BelongsTo
    {
        return $this->belongsTo(Breed::class, 'breed_id');
    }

    /**
     * The real breed composition, stored only when it differs from what the breed implies (I2).
     */
    public function breedShares(): HasMany
    {
        return $this->hasMany(CaravanBreedShare::class, 'caravan_id');
    }

    /**
     * Get the coat color associated with the caravan.
     */
    public function colorRelation(): BelongsTo
    {
        return $this->belongsTo(Color::class, 'color_id');
    }

    /**
     * Get the female details associated with the caravan.
     */
    /**
     * Exposure of this female to a running (APPROVED) service: she shares the paddock with the bulls.
     */
    public function openServiceExposures(): HasMany
    {
        return $this->hasMany(ServiceOrderFemale::class, 'female_caravan_id')
            ->whereNotNull('exposed_from')
            ->whereNull('exposed_until')
            ->whereHas('serviceOrder', fn (Builder $q) => $q->where('status', 'APPROVED'));
    }

    /**
     * Every service order she was in, whatever its status.
     */
    public function serviceExposures(): HasMany
    {
        return $this->hasMany(ServiceOrderFemale::class, 'female_caravan_id');
    }

    public function femaleDetail(): HasOne
    {
        return $this->hasOne(FemaleCaravanDetail::class);
    }

    /**
     * Get the gestations associated with the caravan.
     */
    public function gestations(): HasMany
    {
        return $this->hasMany(CaravanGestation::class);
    }

    /**
     * Get the lineage of this caravan (parentage).
     */
    public function lineage(): HasOne
    {
        return $this->hasOne(CaravanLineage::class, 'caravan_id');
    }

    /**
     * The death of this animal, when it was registered.
     */
    public function death(): HasOne
    {
        return $this->hasOne(CaravanDeath::class, 'caravan_id');
    }

    /** The exit order line it left by, when it left (E1: at most one). */
    public function exitLine(): HasOne
    {
        return $this->hasOne(ExitOrderAnimal::class, 'caravan_id')->where('status', 'EXITED')->withoutGlobalScopes();
    }

    public function castrations(): HasMany
    {
        return $this->hasMany(CaravanCastration::class, 'caravan_id');
    }

    public function activeCastration(): HasOne
    {
        return $this->hasOne(CaravanCastration::class, 'caravan_id')->whereNull('voided_at');
    }

    public function dehornings(): HasMany
    {
        return $this->hasMany(CaravanDehorning::class, 'caravan_id');
    }

    public function activeDehorning(): HasOne
    {
        return $this->hasOne(CaravanDehorning::class, 'caravan_id')->whereNull('voided_at');
    }

    public function categoryChanges(): HasMany
    {
        return $this->hasMany(CaravanCategoryChange::class, 'caravan_id');
    }

    /**
     * Get the offspring of this caravan as a mother.
     */
    public function offspringAsMother(): HasMany
    {
        return $this->hasMany(CaravanLineage::class, 'mother_id');
    }

    /**
     * Get the offspring of this caravan as a father.
     */
    public function offspringAsFather(): HasMany
    {
        return $this->hasMany(CaravanLineage::class, 'father_id');
    }

    /**
     * Get the category master record for this caravan.
     */
    /**
     * Get the category master record for this caravan.
     */
    public function categoryRelation(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AnimalCategory::class, 'category_id');
    }

    public function category(): BelongsTo
    {
        return $this->categoryRelation();
    }

    public function subcategory(): BelongsTo
    {
        return $this->subcategoryRelation();
    }

    /**
     * Get the subcategory master record for this caravan.
     */
    public function subcategoryRelation(): BelongsTo
    {
        return $this->belongsTo(AnimalSubcategory::class, 'subcategory_id');
    }

    /**
     * Clinical diagnoses registered on this animal (universal: males and females).
     */
    public function diagnoses(): HasMany
    {
        return $this->hasMany(VeterinaryDiagnosis::class);
    }

    /**
     * Latest physical health evaluation for this bull.
     */
    public function bullHealthEvaluation(): HasOne
    {
        return $this->hasOne(BullHealthEvaluation::class)->latestOfMany('last_evaluation_date');
    }

    /**
     * Complete historical physical health evaluations for this bull.
     */
    public function bullHealthEvaluations(): HasMany
    {
        return $this->hasMany(BullHealthEvaluation::class);
    }

    /**
     * Complete laboratory samples (preputial scrapes & serology) for this bull.
     */
    public function bullLabSamples(): HasMany
    {
        return $this->hasMany(BullLabSample::class);
    }

    /**
     * The line of the entry order whose DTE this caravan was received on, if it came from one.
     */
    public function entryOrderAnimal(): HasOne
    {
        return $this->hasOne(EntryOrderAnimal::class);
    }

    /** Pregnant, empty by her last tacto, or neither; a category that does not breed is none of the last two. */
    public function scopeGestationStatus(Builder $query, GestationStatus $status): Builder
    {
        $query->where('caravans.sex', AnimalSex::FEMALE->value);
        if ($status === GestationStatus::PREGNANT) {
            return $query->whereHas('gestations', fn (Builder $q) => $q->where('is_current', true));
        }

        $empty = LastEmptyTacto::query()->selectRaw('1')->whereColumn('f.female_caravan_id', 'caravans.id');

        return $query->whereDoesntHave('gestations', fn (Builder $q) => $q->where('is_current', true))
            ->whereDoesntHave('categoryRelation', fn (Builder $q) => $q->where('is_reproductive', false))
            ->when(
                $status === GestationStatus::EMPTY,
                fn (Builder $q) => $q->whereExists($empty),
                fn (Builder $q) => $q->whereNotExists($empty)
            );
    }

    /**
     * Caravans that are in the field: stock. Today every caravan is — a purchased one is only
     * created when it is received, and head still on their way are a count on their DTE, not
     * caravans — so it filters nothing. It stays on the queries where possession matters (heads
     * and weight of a batch, activities, TOR-01): the next way of losing possession (sold awaiting
     * pickup, a leased field) is said by its document, and goes here.
     */
    public function scopeInPossession(Builder $query): Builder
    {
        return $query;
    }

    /**
     * The bulls of this batch (the Torada) out on a running service. They stay in their batch
     * (Potreros, Fase 2): it still counts them as head, stock and owner of their sanitary events,
     * but they are grazing with the females, so they are left out of what the batch measures
     * (average, composition, weighing) until they come back. Nothing is stored on the caravan: the
     * order already declares the fact. An order that did not start or was cancelled took no bull,
     * whatever the status of its male line says.
     */
    public function scopeOnServiceInItsBatch(Builder $query): Builder
    {
        return $query->whereExists(self::runningServiceStay());
    }

    /** Females a service could start with: not pregnant and of a reproductive category. */
    public function scopeServiceableFemales(Builder $query): Builder
    {
        return $query
            ->where('caravans.sex', AnimalSex::FEMALE->value)
            ->whereDoesntHave('gestations', fn ($q) => $q->where('is_current', true))
            ->whereDoesntHave('categoryRelation', fn ($q) => $q->where('is_reproductive', false));
    }

    /** The herd of a batch: every animal it holds except its bulls out on a running service. */
    public function scopeResident(Builder $query): Builder
    {
        return $query->whereNotExists(self::runningServiceStay());
    }

    private static function runningServiceStay(): \Closure
    {
        return static fn ($stay) => $stay->selectRaw('1')
            ->from('service_order_males')
            ->join('service_orders', 'service_orders.id', '=', 'service_order_males.service_order_id')
            ->whereColumn('service_order_males.male_caravan_id', 'caravans.id')
            ->where('service_order_males.status', ServiceOrderMaleStatus::ACTIVE->value)
            ->where('service_orders.status', ServiceOrderStatus::APPROVED->value);
    }
}
