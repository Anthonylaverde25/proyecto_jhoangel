<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A company's scale for one milestone, in days. */
class MilestoneWeighingWindowSetting extends Model
{
    use BelongsToCompany;

    protected $table = 'milestone_weighing_windows';

    protected $fillable = ['company_id', 'milestone', 'on_time_days', 'late_days', 'critical_days', 'last_warning_days'];

    protected $casts = [
        'company_id' => 'integer',
        'on_time_days' => 'integer',
        'late_days' => 'integer',
        'critical_days' => 'integer',
        'last_warning_days' => 'integer',
    ];
}
