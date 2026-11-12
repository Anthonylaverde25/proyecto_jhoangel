<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One WhatsApp conversation per phone number (`wa_id`) inside the tenant.
 */
class WhatsAppConversation extends Model
{
    protected $table = 'whatsapp_conversations';

    /** @var string[] */
    protected $fillable = [
        'wa_id',
        'user_id',
        'active_company_id',
        'profile_name',
        'pending_message_id',
        'company_selected_at',
        'last_inbound_at',
    ];

    protected function casts(): array
    {
        return [
            'company_selected_at' => 'datetime',
            'last_inbound_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function activeCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'active_company_id');
    }

    public function pendingMessage(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'pending_message_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_conversation_id');
    }
}
