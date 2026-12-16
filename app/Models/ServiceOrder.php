<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceOrder extends Model
{
    use BelongsToCompany;

    /**
     * @var string[]
     */
    protected $fillable = [
        'company_id',
        'planned_paddock_id',
        'parent_service_order_id',
        'code',
        'status',
        'kind',
        'is_unplanned',
        'requested_by_user_id',
        'employee_id',
        'completed_by_employee_id',
        'notified_employee_id',
        'notified_at',
        'reviewed_by_user_id',
        'approved_by_user_id',
        'reviewed_at',
        'approved_at',
        'executed_at',
        'planned_start_date',
        'planned_end_date',
        'actual_start_date',
        'actual_end_date',
        'diagnosis_completed_at',
        'target_bull_ratio',
        'final_pregnancy_rate',
        'observations',
        'rejection_reason',
        'service_type',
        'service_method',
        'is_controlled_service',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_unplanned' => 'boolean',
        'company_id' => 'integer',
        'planned_paddock_id' => 'integer',
        'requested_by_user_id' => 'integer',
        'employee_id' => 'integer',
        'completed_by_employee_id' => 'integer',
        'notified_employee_id' => 'integer',
        'notified_at' => 'datetime',
        'reviewed_by_user_id' => 'integer',
        'approved_by_user_id' => 'integer',
        'reviewed_at' => 'datetime',
        'approved_at' => 'datetime',
        'executed_at' => 'datetime',
        'planned_start_date' => 'date:Y-m-d',
        'planned_end_date' => 'date:Y-m-d',
        'actual_start_date' => 'date:Y-m-d',
        'actual_end_date' => 'date:Y-m-d',
        'diagnosis_completed_at' => 'date:Y-m-d',
        'parent_service_order_id' => 'integer',
        'target_bull_ratio' => 'float',
        'final_pregnancy_rate' => 'float',
        'is_controlled_service' => 'boolean',
    ];

    /** The batches the order serves or served, with their dates (P17). */
    public function servedBatches(): HasMany
    {
        return $this->hasMany(ServiceOrderBatch::class)->orderBy('id');
    }

    /**
     * The names of the batches the order serves or served, oldest first ("Vientres 1 + Vientres 2").
     * Uses the loaded servedBatches.batch relation when present.
     *
     * @return list<string>
     */
    public function servedBatchNames(): array
    {
        $rows = $this->relationLoaded('servedBatches') ? $this->servedBatches : $this->servedBatches()->with('batch:id,name')->get();

        return $rows->map(static fn (ServiceOrderBatch $row): string => (string) ($row->batch?->name ?? "Lote #{$row->batch_id}"))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Orders with a row for the batch in service_order_batches. $openOnly keeps the rows not ended
     * yet: planned (no served_from) or running.
     */
    public function scopeServingBatch(Builder $query, int $batchId, bool $openOnly = false): Builder
    {
        return $query->whereExists(function ($sub) use ($batchId, $openOnly) {
            $sub->selectRaw('1')
                ->from('service_order_batches')
                ->whereColumn('service_order_batches.service_order_id', 'service_orders.id')
                ->where('service_order_batches.batch_id', $batchId)
                ->when($openOnly, fn ($q) => $q->whereNull('service_order_batches.served_until'));
        });
    }

    /**
     * Orders that hold the batch: it was chosen for them, or it is with their bulls right now without
     * planning it. An unplanned exposure that already ended leaves the batch free.
     */
    public function scopeHoldingBatch(Builder $query, int $batchId): Builder
    {
        return $query->whereExists(function ($sub) use ($batchId) {
            $sub->selectRaw('1')
                ->from('service_order_batches')
                ->whereColumn('service_order_batches.service_order_id', 'service_orders.id')
                ->where('service_order_batches.batch_id', $batchId);
            ServiceOrderBatch::onlyHolding($sub);
        });
    }

    public function requestedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withoutGlobalScopes();
    }

    public function completedByEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'completed_by_employee_id')->withoutGlobalScopes();
    }

    public function notifiedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'notified_employee_id')->withoutGlobalScopes();
    }

    public function reviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function males(): BelongsToMany
    {
        return $this->belongsToMany(Caravan::class, 'service_order_males', 'service_order_id', 'male_caravan_id')
            ->withPivot(['status', 'joined_at', 'retired_at', 'snapshot_scrotal_circumference', 'service_capacity'])
            ->withTimestamps();
    }

    public function serviceOrderMales(): HasMany
    {
        return $this->hasMany(ServiceOrderMale::class, 'service_order_id');
    }

    public function bullReplacements(): HasMany
    {
        return $this->hasMany(ServiceOrderBullReplacement::class, 'service_order_id')
            ->orderByDesc('replacement_date');
    }

    public function females(): BelongsToMany
    {
        return $this->belongsToMany(Caravan::class, 'service_order_females', 'service_order_id', 'female_caravan_id')
            ->withPivot([
                'assigned_male_caravan_id',
                'exposed_from',
                'exposed_until',
                'exposed_batch_id',
                'exit_reason',
                'joined_after_start',
                'entry_kind',
                'reproductive_status',
                'diagnosed_at',
                'not_diagnosed_reason',
                'planned_semen_item_id',
                'not_inseminated_reason',
            ])
            ->withTimestamps();
    }

    /** Straw applications of an AI order (semen S-B), voided ones included. */
    public function inseminations(): HasMany
    {
        return $this->hasMany(ServiceOrderInsemination::class, 'service_order_id');
    }

    /** Latest live insemination per female, for the diagnosis rules of an AI order (IA11, IA12). */
    public function lastInseminations(): HasMany
    {
        return $this->hasMany(ServiceOrderInsemination::class, 'service_order_id')
            ->whereNull('voided_at')
            ->selectRaw('service_order_id, female_caravan_id, MAX(inseminated_on) as last_inseminated_on')
            ->groupBy('service_order_id', 'female_caravan_id');
    }

    public function diagnosisRounds(): HasMany
    {
        return $this->hasMany(ServiceOrderDiagnosisRound::class)->orderBy('round_date');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(ServiceOrderIncident::class)->orderByDesc('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(ServiceOrderHistory::class);
    }

    public function gestations(): HasMany
    {
        return $this->hasMany(CaravanGestation::class);
    }
}

