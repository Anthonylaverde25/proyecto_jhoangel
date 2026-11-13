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
        'employee_id',
        'scheduled_for',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'employee_id' => 'integer',
        'scheduled_for' => 'date:Y-m-d',
    ];

    public function employee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /** The pivot carries company_id: write it on attach (composite foreign keys). */
    public function providers(): BelongsToMany
    {
        return $this->belongsToMany(Partner::class, 'task_provider', 'task_id', 'provider_id')
            ->withPivot('company_id')
            ->withTimestamps();
    }
}
