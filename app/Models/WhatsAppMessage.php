<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Inbound or outbound message in a WhatsApp conversation.
 *
 * Audio bytes are never stored: voice notes only keep their transcription in `body`.
 */
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    /** @var string[] */
    protected $fillable = [
        'whatsapp_conversation_id',
        'company_id',
        'wamid',
        'direction',
        'kind',
        'body',
        'choice_id',
        'status',
        'error',
        'audio_seconds',
        'tools_used',
        'grounded',
        'meta_timestamp',
        'pending_action',
    ];

    protected function casts(): array
    {
        return [
            'audio_seconds' => 'integer',
            'tools_used' => 'array',
            'grounded' => 'boolean',
            'meta_timestamp' => 'datetime',
            'pending_action' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversation::class, 'whatsapp_conversation_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
