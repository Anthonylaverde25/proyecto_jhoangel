<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an entry order did differently from its plan: a destination, or the plan itself changed.
 */
class EntryOrderDeviation extends Model
{
    use BelongsToCompany;

    /**
     * @var string[]
     */
    protected $fillable = [
        'company_id',
        'entry_order_id',
        'entry_order_dte_id',
        'kind',
        'planned',
        'actual',
        'planned_batch_id',
        'actual_batch_id',
        'head_count',
        'metadata',
        'reason',
        'recorded_by_user_id',
        'reviewed_at',
        'reviewed_by_user_id',
        'review_note',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'entry_order_id' => 'integer',
        'entry_order_dte_id' => 'integer',
        'planned_batch_id' => 'integer',
        'actual_batch_id' => 'integer',
        'head_count' => 'integer',
        'metadata' => 'array',
        'recorded_by_user_id' => 'integer',
        'reviewed_at' => 'datetime',
        'reviewed_by_user_id' => 'integer',
    ];

    public function entryOrder(): BelongsTo
    {
        return $this->belongsTo(EntryOrder::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
