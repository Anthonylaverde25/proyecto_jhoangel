<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\WhatsAppConversationEntity;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use App\Core\ValueObjects\WhatsAppMessageRecord;
use App\Models\WhatsAppCompanyConnection;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

final class EloquentWhatsAppConversationRepository implements IWhatsAppConversationRepository
{
    public function findOrCreate(string $waId, int $userId, ?string $profileName): WhatsAppConversationEntity
    {
        $model = WhatsAppConversation::query()->where('wa_id', $waId)->first();

        if ($model === null) {
            $model = WhatsAppConversation::query()->create([
                'wa_id' => $waId,
                'user_id' => $userId,
                'profile_name' => $profileName,
            ]);
        } else {
            $updates = [];
            if ((int) $model->user_id !== $userId) {
                $updates['user_id'] = $userId;
            }
            if ($profileName !== null && $profileName !== '' && $model->profile_name !== $profileName) {
                $updates['profile_name'] = $profileName;
            }
            if ($updates !== []) {
                $model->update($updates);
            }
        }

        return $this->toEntity($model);
    }

    public function find(int $conversationId): ?WhatsAppConversationEntity
    {
        $model = WhatsAppConversation::query()->find($conversationId);

        return $model !== null ? $this->toEntity($model) : null;
    }

    public function recordInbound(int $conversationId, InboundWhatsAppMessage $message): ?int
    {
        if (WhatsAppMessage::query()->where('wamid', $message->wamid)->exists()) {
            return null;
        }

        $body = $message->kind === InboundWhatsAppMessage::KIND_LIST
            ? ($message->choiceId ?? $message->body)
            : $message->body;

        try {
            $created = WhatsAppMessage::query()->create([
                'whatsapp_conversation_id' => $conversationId,
                'wamid' => $message->wamid,
                'direction' => WhatsAppMessageRecord::DIRECTION_IN,
                'kind' => $message->kind,
                'body' => $body,
                // A tapped button keeps its title as the body (what the user saw) and its id here.
                'choice_id' => $message->kind === InboundWhatsAppMessage::KIND_BUTTON ? $message->choiceId : null,
                'status' => WhatsAppMessageRecord::STATUS_RECEIVED,
                'meta_timestamp' => $message->sentAt !== null ? Carbon::createFromTimestamp($message->sentAt) : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return (int) $created->id;
    }

    public function recordOutbound(
        int $conversationId,
        ?int $companyId,
        string $kind,
        string $body,
        ?string $wamid,
        ?array $pendingAction = null
    ): void {
        WhatsAppMessage::query()->create([
            'whatsapp_conversation_id' => $conversationId,
            'company_id' => $companyId,
            'wamid' => $wamid !== '' ? $wamid : null,
            'direction' => WhatsAppMessageRecord::DIRECTION_OUT,
            'kind' => $kind,
            'body' => $body,
            'status' => WhatsAppMessageRecord::STATUS_SENT,
            'pending_action' => $pendingAction,
        ]);
    }

    public function takePendingAction(int $conversationId): ?array
    {
        $last = WhatsAppMessage::query()
            ->where('whatsapp_conversation_id', $conversationId)
            ->where('direction', WhatsAppMessageRecord::DIRECTION_OUT)
            ->orderByDesc('id')
            ->first();

        $action = $last !== null && $last->kind === InboundWhatsAppMessage::KIND_BUTTON && is_array($last->pending_action)
            ? $last->pending_action
            : null;

        WhatsAppMessage::query()
            ->where('whatsapp_conversation_id', $conversationId)
            ->whereNotNull('pending_action')
            ->update(['pending_action' => null]);

        return $action !== null && $action !== [] ? $action : null;
    }

    public function findMessage(int $messageId): ?WhatsAppMessageRecord
    {
        $model = WhatsAppMessage::query()->find($messageId);
        if ($model === null) {
            return null;
        }

        return new WhatsAppMessageRecord(
            id: (int) $model->id,
            conversationId: (int) $model->whatsapp_conversation_id,
            direction: (string) $model->direction,
            kind: (string) $model->kind,
            body: $model->body !== null ? (string) $model->body : null,
            status: (string) $model->status,
            choiceId: $model->kind === InboundWhatsAppMessage::KIND_LIST && $model->body !== null
                ? (string) $model->body
                : ($model->choice_id !== null ? (string) $model->choice_id : null),
            createdAt: new DateTimeImmutable((string) $model->created_at),
            wamid: $model->wamid !== null ? (string) $model->wamid : null,
            companyId: $model->company_id !== null ? (int) $model->company_id : null,
        );
    }

    public function previousInboundAt(int $conversationId, int $messageId): ?DateTimeImmutable
    {
        $previous = WhatsAppMessage::query()
            ->where('whatsapp_conversation_id', $conversationId)
            ->where('direction', WhatsAppMessageRecord::DIRECTION_IN)
            ->where('id', '<', $messageId)
            ->orderByDesc('id')
            ->value('created_at');

        return $previous !== null ? new DateTimeImmutable((string) $previous) : null;
    }

    public function markMessage(
        int $messageId,
        string $status,
        ?int $companyId = null,
        ?string $error = null,
        ?array $toolsUsed = null,
        ?bool $grounded = null
    ): void {
        $updates = ['status' => $status];

        if ($companyId !== null) {
            $updates['company_id'] = $companyId;
        }
        if ($error !== null) {
            $updates['error'] = mb_substr($error, 0, 255);
        }
        if ($toolsUsed !== null) {
            $updates['tools_used'] = array_values($toolsUsed);
        }
        if ($grounded !== null) {
            $updates['grounded'] = $grounded;
        }

        WhatsAppMessage::query()->whereKey($messageId)->update($updates);
    }

    public function updateMessageBody(int $messageId, string $body): void
    {
        WhatsAppMessage::query()->whereKey($messageId)->update(['body' => $body]);
    }

    public function updateMessageTranscription(int $messageId, string $body, ?int $audioSeconds): void
    {
        $updates = ['body' => $body];
        if ($audioSeconds !== null) {
            $updates['audio_seconds'] = max(0, $audioSeconds);
        }

        WhatsAppMessage::query()->whereKey($messageId)->update($updates);
    }

    public function updateOutboundStatus(string $wamid, string $status): void
    {
        if ($wamid === '') {
            return;
        }

        WhatsAppMessage::query()
            ->where('wamid', $wamid)
            ->where('direction', WhatsAppMessageRecord::DIRECTION_OUT)
            ->update(['status' => $status]);
    }

    public function setActiveCompany(int $conversationId, int $companyId): void
    {
        WhatsAppConversation::query()
            ->whereKey($conversationId)
            ->update([
                'active_company_id' => $companyId,
                'company_selected_at' => Carbon::now(),
            ]);
    }

    public function setPendingMessage(int $conversationId, ?int $messageId): void
    {
        WhatsAppConversation::query()
            ->whereKey($conversationId)
            ->update(['pending_message_id' => $messageId]);
    }

    public function touchInbound(int $conversationId, DateTimeImmutable $at): void
    {
        WhatsAppConversation::query()
            ->whereKey($conversationId)
            ->update(['last_inbound_at' => Carbon::instance($at)]);
    }

    public function history(
        int $conversationId,
        int $companyId,
        DateTimeImmutable $since,
        int $limit,
        int $excludeMessageId
    ): array {
        $rows = WhatsAppMessage::query()
            ->where('whatsapp_conversation_id', $conversationId)
            ->where('company_id', $companyId)
            ->where('id', '<', $excludeMessageId)
            ->where('created_at', '>=', Carbon::instance($since))
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->where(function ($query): void {
                $query->where(function ($q): void {
                    $q->where('direction', WhatsAppMessageRecord::DIRECTION_IN)
                        ->where('status', WhatsAppMessageRecord::STATUS_ANSWERED);
                })->orWhere(function ($q): void {
                    $q->where('direction', WhatsAppMessageRecord::DIRECTION_OUT)
                        ->whereIn('status', ['sent', 'delivered', 'read']);
                });
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        return $rows->map(fn (WhatsAppMessage $row): array => [
            'role' => $row->direction === WhatsAppMessageRecord::DIRECTION_IN ? 'user' : 'assistant',
            'content' => (string) $row->body,
        ])->all();
    }

    public function findCompanyConnectionId(int $conversationId, int $companyId): ?int
    {
        $row = WhatsAppCompanyConnection::query()
            ->where('whatsapp_conversation_id', $conversationId)
            ->where('company_id', $companyId)
            ->first();

        if ($row === null) {
            return null;
        }

        $row->update(['last_used_at' => Carbon::now()]);

        return (int) $row->mcp_connection_id;
    }

    public function linkCompanyConnection(int $conversationId, int $companyId, int $mcpConnectionId): void
    {
        WhatsAppCompanyConnection::query()->updateOrCreate(
            [
                'whatsapp_conversation_id' => $conversationId,
                'company_id' => $companyId,
            ],
            [
                'mcp_connection_id' => $mcpConnectionId,
                'last_used_at' => Carbon::now(),
            ]
        );
    }

    private function toEntity(WhatsAppConversation $model): WhatsAppConversationEntity
    {
        return new WhatsAppConversationEntity(
            id: (int) $model->id,
            waId: (string) $model->wa_id,
            userId: (int) $model->user_id,
            activeCompanyId: $model->active_company_id !== null ? (int) $model->active_company_id : null,
            pendingMessageId: $model->pending_message_id !== null ? (int) $model->pending_message_id : null,
            lastInboundAt: $model->last_inbound_at !== null
                ? new DateTimeImmutable((string) $model->last_inbound_at)
                : null,
        );
    }
}
