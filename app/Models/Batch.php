<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Enums\BreedingStepKind;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderStatus;
use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Batch extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'farm_id',
        'activity_id',
        'current_weight',
        'total_weight',
        'caravans_count',
        'weighed_count',
        'min_weight',
        'max_weight',
        'knows_to_eat',
        'is_confined',
        'age_in_months',
        'observaciones',
        'is_active',
        'is_system',
        'batch_type_id'
    ];

    protected $casts = [
        'farm_id' => 'integer',
        'activity_id' => 'integer',
        'current_weight' => 'float',
        'total_weight' => 'float',
        'caravans_count' => 'integer',
        'weighed_count' => 'integer',
        'min_weight' => 'float',
        'max_weight' => 'float',
        'knows_to_eat' => 'boolean',
        'is_confined' => 'boolean',
        'age_in_months' => 'integer',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
    ];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function caravans(): HasMany
    {
        return $this->hasMany(Caravan::class);
    }

    public function batchType(): BelongsTo
    {
        return $this->belongsTo(BatchType::class);
    }

    /**
     * Movements that took animals OUT of this batch. Distinguishes a batch that was
     * emptied by a transfer from one that never held animals at all.
     */
    public function outgoingMovements(): HasMany
    {
        return $this->hasMany(CaravanMovement::class, 'from_batch_id');
    }

    /**
     * Head of entry orders received by count on this batch and still waiting for their caravan:
     * they are in the batch, but caravans_count does not see them because their caravans do not
     * exist yet. Adds `pending_identification_count` without dropping the columns already selected.
     */
    public function scopeWithPendingIdentification(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable() . '.*');
        }

        return $query->addSelect([
            'pending_identification_count' => EntryOrderPendingHead::query()
                ->selectRaw('COALESCE(SUM(head_count), 0)')
                ->whereColumn('entry_order_pending_heads.batch_id', $this->getTable() . '.id'),
        ]);
    }

    /**
     * Calves at foot (unweaned, `caravan_lineage.is_nursing`) the batch holds: they are born into
     * their mother's batch, so its head and its mean weight mix them with the adults. Adds
     * `nursing_count`, `nursing_weighed_count` and `nursing_total_weight`, read with the same
     * definition as the batch aggregates (caravans in possession, their current weight), so the
     * adults are exactly the rest. Also `untagged_calf_count`: the calves still waiting for their tag,
     * and `weighed_category_count`: how many categories the weights of the batch span.
     */
    public function scopeWithNursingCalves(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable() . '.*');
        }

        $nursing = fn () => Caravan::query()->inPossession()
            ->join('caravan_lineage', 'caravan_lineage.caravan_id', '=', 'caravans.id')
            ->where('caravan_lineage.is_nursing', true)
            ->whereColumn('caravans.batch_id', $this->getTable() . '.id');
        $weighed = fn () => $nursing()
            ->join('caravan_weights', 'caravan_weights.caravan_id', '=', 'caravans.id')
            ->where('caravan_weights.current', true);

        return $query->addSelect([
            'nursing_count' => $nursing()->selectRaw('COUNT(*)'),
            'nursing_weighed_count' => $weighed()->selectRaw('COUNT(*)'),
            'nursing_total_weight' => $weighed()->selectRaw('COALESCE(SUM(caravan_weights.weight), 0)'),
            // More than one and the average of the batch describes no animal: it mixes categories.
            'weighed_category_count' => Caravan::query()->inPossession()->resident()
                ->join('caravan_weights', 'caravan_weights.caravan_id', '=', 'caravans.id')
                ->where('caravan_weights.current', true)
                ->whereColumn('caravans.batch_id', $this->getTable() . '.id')
                ->selectRaw('COUNT(DISTINCT COALESCE(caravans.category_id, 0))'),
            // Calves born here that still wait for their tag: already caravans, already head.
            'untagged_calf_count' => Caravan::query()
                ->whereNull('caravans.identification')
                ->whereDoesntHave('death')
                ->whereColumn('caravans.batch_id', $this->getTable() . '.id')
                ->selectRaw('COUNT(*)'),
        ]);
    }

    /**
     * Bulls of this batch out on a running service: inside caravans_count but outside every
     * measure of the batch. Adds `bulls_on_service_count`, and their weighed head and kilos, so the
     * stock of the company can still add them up.
     */
    public function scopeWithBullsOnService(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable() . '.*');
        }

        $bulls = fn () => Caravan::query()->inPossession()->onServiceInItsBatch()
            ->whereColumn('caravans.batch_id', $this->getTable() . '.id');
        $weighed = fn () => $bulls()
            ->join('caravan_weights', 'caravan_weights.caravan_id', '=', 'caravans.id')
            ->where('caravan_weights.current', true);

        return $query->addSelect([
            'bulls_on_service_count' => $bulls()->selectRaw('COUNT(*)'),
            'bulls_on_service_weighed_count' => $weighed()->selectRaw('COUNT(*)'),
            'bulls_on_service_total_weight' => $weighed()->selectRaw('COALESCE(SUM(caravan_weights.weight), 0)'),
        ]);
    }

    /**
     * Females that could start a service today: not pregnant and of a reproductive category. Adds
     * `serviceable_females_count`, which tells whether the batch offers «Iniciar servicio».
     */
    public function scopeWithServiceableFemales(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable() . '.*');
        }

        return $query->addSelect([
            'serviceable_females_count' => Caravan::query()->inPossession()->serviceableFemales()
                ->whereColumn('caravans.batch_id', $this->getTable() . '.id')
                ->selectRaw('COUNT(*)'),
        ]);
    }

    /**
     * Females with the bulls (or under an AI service) today, told by how they entered. Adds
     * `service_females_count` (chosen for the service) and `unplanned_females_count`.
     */
    public function scopeWithFemalesInService(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable() . '.*');
        }

        $exposed = fn (ServiceEntryKind $kind) => ServiceOrderFemale::query()
            ->join('service_orders', 'service_orders.id', '=', 'service_order_females.service_order_id')
            ->where('service_orders.status', ServiceOrderStatus::APPROVED->value)
            ->whereColumn('service_order_females.exposed_batch_id', $this->getTable() . '.id')
            ->whereNotNull('service_order_females.exposed_from')
            ->whereNull('service_order_females.exposed_until')
            ->where('service_order_females.entry_kind', $kind->value)
            ->selectRaw('COUNT(DISTINCT service_order_females.female_caravan_id)');

        return $query->addSelect([
            'service_females_count' => $exposed(ServiceEntryKind::CHOSEN),
            'unplanned_females_count' => $exposed(ServiceEntryKind::UNPLANNED),
        ]);
    }

    public function pendingHeads(): HasMany
    {
        return $this->hasMany(EntryOrderPendingHead::class);
    }

    public function scopeOperational($query)
    {
        return $query->whereHas('batchType', function ($q) {
            $q->where('code', 'OPERATIONAL');
        });
    }

    public function scopeQuarantine($query)
    {
        return $query->whereHas('batchType', function ($q) {
            $q->where('code', 'QUARANTINE');
        });
    }

    public function scopeReserve($query)
    {
        return $query->whereHas('batchType', function ($q) {
            $q->where('code', 'RESERVE');
        });
    }

    public function scopeWeaning($query)
    {
        return $query->whereHas('batchType', function ($q) {
            $q->where('code', 'WEANING');
        });
    }

    public function isInQuarantine(): bool
    {
        return $this->batchType?->code === 'QUARANTINE' ?? false;
    }

    public function isWeaningBatch(): bool
    {
        return $this->batchType?->code === 'WEANING' ?? false;
    }

    public function isSystem(): bool
    {
        return (bool) $this->is_system;
    }

    /**
     * Every service the batch went through (1 to N campaigns), newest first.
     */
    public function serviceOrders(): HasManyThrough
    {
        return $this->hasManyThrough(ServiceOrder::class, ServiceOrderBatch::class, 'batch_id', 'id', 'id', 'service_order_id')
            ->distinct()
            ->orderByDesc('service_orders.planned_start_date');
    }

    /**
     * The service serving the batch now, if any: DRAFT or APPROVED with an open row for it (at
     * most one running, enforced by uq_sob_one_running_per_batch).
     */
    public function activeServiceOrder(): HasOneThrough
    {
        return $this->hasOneThrough(ServiceOrder::class, ServiceOrderBatch::class, 'batch_id', 'id', 'id', 'service_order_id')
            ->select('service_orders.*', 'service_order_batches.entry_kind as batch_entry_kind')
            ->whereNull('service_order_batches.served_until')
            ->whereIn('service_orders.status', ['DRAFT', 'APPROVED']);
    }

    /**
     * The order that keeps the batch from starting another: running or waiting for its diagnosis. An
     * unplanned exposure that already ended does not hold it (same rule as findUnclosedOrderOnBatch).
     */
    public function unclosedServiceOrder(): HasOneThrough
    {
        $relation = $this->hasOneThrough(ServiceOrder::class, ServiceOrderBatch::class, 'batch_id', 'id', 'id', 'service_order_id')
            ->select('service_orders.*', 'service_order_batches.entry_kind as batch_entry_kind')
            ->whereIn('service_orders.status', ServiceOrderStatus::unclosedValues())
            ->orderBy('service_orders.id')
            ->orderByRaw('CASE WHEN service_order_batches.served_until IS NULL THEN 0 ELSE 1 END');
        ServiceOrderBatch::onlyHolding($relation->getQuery());

        return $relation;
    }

    /**
     * Every paddock the batch went through, newest first.
     */
    public function paddockStays(): HasMany
    {
        return $this->hasMany(BatchPaddockStay::class)->orderByDesc('entered_on')->orderByDesc('id');
    }

    /** When the whole batch went from Recría to Cría (undone ones out), oldest first. */
    public function wholeBatchSteps(): HasMany
    {
        return $this->hasMany(BreedingStep::class, 'source_batch_id')
            ->where('kind', BreedingStepKind::WHOLE_BATCH->value)->whereNull('voided_at')
            ->orderBy('stepped_on')->orderBy('id');
    }

    /**
     * The batch's current paddock: its open stay (at most one, enforced by index). There is no copy
     * of it on the batch (P26).
     */
    public function currentStay(): HasOne
    {
        return $this->hasOne(BatchPaddockStay::class)->whereNull('left_on');
    }

    public function isInService(): bool
    {
        return $this->activeServiceOrder()->exists();
    }
}

