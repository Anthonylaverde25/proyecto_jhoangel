<?php

declare(strict_types=1);

namespace App\Models;

use App\Infrastructure\Persistence\Support\BatchActivityAt;
use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransferOrder extends Model
{
    use BelongsToCompany;

    /**
     * @var string[]
     */
    protected $fillable = [
        'company_id',
        'source_batch_id',
        'destination_activity_id',
        'code',
        'status',
        'kind',
        'destination_mode',
        'category_mode',
        'planned_head_count',
        'movement_date',
        'requested_by_user_id',
        'employee_id',
        'completed_by_employee_id',
        'notified_employee_id',
        'notified_at',
        'emitted_at',
        'printed_at',
        'first_executed_at',
        'closed_at',
        'responsable',
        'observations',
        'closing_reason',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'source_batch_id' => 'integer',
        'destination_activity_id' => 'integer',
        'planned_head_count' => 'integer',
        'requested_by_user_id' => 'integer',
        'employee_id' => 'integer',
        'completed_by_employee_id' => 'integer',
        'notified_employee_id' => 'integer',
        'notified_at' => 'datetime',
        'movement_date' => 'date:Y-m-d',
        'emitted_at' => 'datetime',
        'printed_at' => 'datetime',
        'first_executed_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    /** The activity the source batch had the day of the order, not today's. */
    public function sourceActivityName(): ?string
    {
        if ($this->sourceBatch === null) {
            return null;
        }
        $day = $this->movement_date instanceof \DateTimeInterface ? $this->movement_date->format('Y-m-d') : substr((string) $this->movement_date, 0, 10);

        return BatchActivityAt::name($this->sourceBatch, $day, $this->created_at);
    }

    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'source_batch_id');
    }

    public function destinationActivity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'destination_activity_id');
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

    public function destinations(): HasMany
    {
        return $this->hasMany(TransferOrderDestination::class);
    }

    public function animals(): HasMany
    {
        return $this->hasMany(TransferOrderAnimal::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(TransferOrderHistory::class);
    }
}
