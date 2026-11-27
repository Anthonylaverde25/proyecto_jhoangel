<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Single persisted turn (user, assistant, or error) within an AssistantConversation.
 */
class AssistantMessage extends Model
{
    protected $table = 'assistant_messages';

    protected $fillable = [
        'uuid',
        'assistant_conversation_id',
        'role',
        'content',
        'blocks',
        'tools_used',
        'grounded',
        'model',
    ];

    protected $casts = [
        'assistant_conversation_id' => 'integer',
        'blocks' => 'array',
        'tools_used' => 'array',
        'grounded' => 'boolean',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }
}
