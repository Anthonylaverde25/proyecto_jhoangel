<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeighingOrderHistory extends Model
{
    /** @var string[] */
    protected $fillable = [
        'company_id',
        'weighing_order_id',
        'from_status',
        'to_status',
        'user_id',
        'notes',
        'action_metadata',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'company_id' => 'integer',
        'weighing_order_id' => 'integer',
        'user_id' => 'integer',
        'action_metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
