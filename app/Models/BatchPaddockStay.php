<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A batch in a paddock between two dates; left_on null is the current stay.
 */
class BatchPaddockStay extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'batch_id',
        'paddock_id',
        'entered_on',
        'left_on',
        'source',
        'exit_source',
        'moved_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'batch_id' => 'integer',
        'paddock_id' => 'integer',
        'moved_by_user_id' => 'integer',
        'entered_on' => 'date:Y-m-d',
        'left_on' => 'date:Y-m-d',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function paddock(): BelongsTo
    {
        return $this->belongsTo(Paddock::class);
    }
}
