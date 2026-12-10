<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A WhatsApp reminder that asked whether a natural service is still where the system says (P27).
 */
class ServiceOrderReminder extends Model
{
    protected $fillable = [
        'company_id',
        'service_order_id',
        'recipient_user_id',
        'sent_on',
        'channel',
        'status',
        'wamid',
        'answered_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'service_order_id' => 'integer',
        'recipient_user_id' => 'integer',
        'sent_on' => 'date:Y-m-d',
        'answered_at' => 'datetime',
    ];
}
