<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Web virtual assistant conversation thread scoped to one company and one user.
 */
class AssistantConversation extends Model
{
    use BelongsToCompany;

    protected $table = 'assistant_conversations';

    protected $fillable = [
        'uuid',
        'company_id',
        'user_id',
        'title',
        'last_message_at',
        'archived_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'last_message_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'assistant_conversation_id');
    }
}
