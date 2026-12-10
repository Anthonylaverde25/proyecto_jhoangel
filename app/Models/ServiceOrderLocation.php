<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where the bulls of a natural service are between two dates; left_on null = the current place.
 */
class ServiceOrderLocation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'service_order_id',
        'paddock_id',
        'entered_on',
        'left_on',
        'source',
        'moved_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'service_order_id' => 'integer',
        'paddock_id' => 'integer',
        'moved_by_user_id' => 'integer',
        'entered_on' => 'date:Y-m-d',
        'left_on' => 'date:Y-m-d',
    ];

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function paddock(): BelongsTo
    {
        return $this->belongsTo(Paddock::class);
    }

    /** Who moved the service there, for the order's place timeline. */
    public function movedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by_user_id');
    }
}
