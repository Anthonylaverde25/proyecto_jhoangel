<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A to-do of a company: text, urgency, the providers it concerns, its employee and day.
 */
class Task extends Model
{
    use BelongsToCompany;

    protected $table = 'tasks';

    /** @var string[] */
    protected $fillable = [
        'company_id',
        'description',
        'urgency',
        'status',
        'employee_id',
        'scheduled_for',
        'completed_at',
        'notified_employee_id',
        'notified_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'employee_id' => 'integer',
        'scheduled_for' => 'date:Y-m-d',
        'completed_at' => 'datetime',
        'notified_employee_id' => 'integer',
        'notified_at' => 'datetime',
    ];

    public function employee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function notifiedEmployee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Employee::class, 'notified_employee_id');
    }

    /** The pivot carries company_id: write it on attach (composite foreign keys). */
    public function providers(): BelongsToMany
    {
        return $this->belongsToMany(Partner::class, 'task_provider', 'task_id', 'provider_id')
            ->withPivot('company_id')
            ->withTimestamps();
    }
}
