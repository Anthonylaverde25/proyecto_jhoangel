<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Repositories;

use App\Core\Entities\AssistantConversation as ConversationEntity;
use App\Core\Entities\AssistantMessage as MessageEntity;
use App\Core\Interfaces\IAssistantConversationRepository;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EloquentAssistantConversationRepository implements IAssistantConversationRepository
{
    public function listForUser(
        int $companyId,
        int $userId,
        bool $archived,
        int $limit,
        ?string $search = null,
    ): array {
        $query = AssistantConversation::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('user_id', $userId);

        if ($archived) {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
        }

        if ($search !== null && trim($search) !== '') {
            $escaped = mb_strtolower(addcslashes(trim($search), '%_\\'), 'UTF-8');
            $query->whereRaw('LOWER(title) LIKE ?', ['%' . $escaped . '%']);
        }

        $models = $query
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return $models
            ->map(fn (AssistantConversation $model): ConversationEntity => $this->toConversationEntity($model))
            ->values()
            ->all();
    }

    public function create(int $companyId, int $userId, string $title): ConversationEntity
    {
        $model = AssistantConversation::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $companyId,
            'user_id' => $userId,
            'title' => $title,
            'last_message_at' => null,
            'archived_at' => null,
        ]);

        $model->refresh();

        return $this->toConversationEntity($model);
    }

    public function findByUuidForUser(
        string $uuid,
        int $companyId,
        int $userId,
        bool $withMessages = false,
    ): ?ConversationEntity {
        $query = AssistantConversation::query()
            ->withoutGlobalScope('company')
            ->where('uuid', $uuid)
            ->where('company_id', $companyId)
            ->where('user_id', $userId);

        if ($withMessages) {
            $query->with(['messages' => static function ($relation): void {
                $relation->orderBy('id');
            }]);
        }

        $model = $query->first();

        return $model !== null ? $this->toConversationEntity($model, $withMessages) : null;
    }

    public function update(
        int $conversationId,
        ?string $title = null,
        ?bool $archived = null,
    ): ConversationEntity {
        $model = AssistantConversation::query()
            ->withoutGlobalScope('company')
            ->findOrFail($conversationId);

        $updates = [];

        if ($title !== null) {
            $updates['title'] = $title;
        }

        if ($archived !== null) {
            $updates['archived_at'] = $archived ? Carbon::now() : null;
        }

        if ($updates !== []) {
            $model->update($updates);
        }

        $model->refresh();

        return $this->toConversationEntity($model);
    }

    public function deleteForUser(string $uuid, int $companyId, int $userId): bool
    {
        $deleted = AssistantConversation::query()
            ->withoutGlobalScope('company')
            ->where('uuid', $uuid)
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->delete();

        return $deleted > 0;
    }

    public function countUserMessages(int $conversationId): int
    {
        return AssistantMessage::query()
            ->where('assistant_conversation_id', $conversationId)
            ->where('role', MessageEntity::ROLE_USER)
            ->count();
    }

    public function updateTitle(int $conversationId, string $title): void
    {
        AssistantConversation::query()
            ->withoutGlobalScope('company')
            ->whereKey($conversationId)
            ->update([
                'title' => $title,
                'updated_at' => Carbon::now(),
            ]);
    }

    public function appendMessage(
        int $conversationId,
        string $role,
        string $content,
        ?array $blocks = null,
        ?array $toolsUsed = null,
        bool $grounded = false,
        ?string $model = null,
        bool $touchLastMessageAt = true,
    ): MessageEntity {
        return DB::transaction(function () use (
            $conversationId,
            $role,
            $content,
            $blocks,
            $toolsUsed,
            $grounded,
            $model,
            $touchLastMessageAt
        ): MessageEntity {
            $created = AssistantMessage::query()->create([
                'uuid' => (string) Str::uuid(),
                'assistant_conversation_id' => $conversationId,
                'role' => $role,
                'content' => $content,
                'blocks' => $blocks,
                'tools_used' => $toolsUsed,
                'grounded' => $grounded,
                'model' => $model,
            ]);

            if ($touchLastMessageAt) {
                $now = $created->created_at ?? Carbon::now();
                AssistantConversation::query()
                    ->withoutGlobalScope('company')
                    ->whereKey($conversationId)
                    ->update([
                        'last_message_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            return $this->toMessageEntity($created);
        });
    }

    public function recentHistoryForLlm(int $conversationId, int $limit = 20): array
    {
        $rows = AssistantMessage::query()
            ->where('assistant_conversation_id', $conversationId)
            ->whereIn('role', [MessageEntity::ROLE_USER, MessageEntity::ROLE_ASSISTANT])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        return $rows->map(static fn (AssistantMessage $row): array => [
            'role' => (string) $row->role,
            'content' => (string) $row->content,
        ])->all();
    }

    public function takePendingConfirmation(int $conversationId, bool $confirmed): ?array
    {
        return DB::transaction(function () use ($conversationId, $confirmed): ?array {
            $last = AssistantMessage::query()
                ->where('assistant_conversation_id', $conversationId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($last === null || $last->role !== MessageEntity::ROLE_ASSISTANT || !is_array($last->blocks)) {
                return null;
            }

            $blocks = array_values($last->blocks);
            foreach ($blocks as $index => $block) {
                $actions = is_array($block) ? ($block['actions'] ?? null) : null;
                if (($block['type'] ?? null) !== 'confirmation' || isset($block['status']) || !is_array($actions) || $actions === []) {
                    continue;
                }

                $status = $confirmed ? 'confirmed' : 'dismissed';
                $blocks[$index]['status'] = $status;
                $last->blocks = $blocks;
                $last->save();

                return ['message_id' => (string) $last->uuid, 'status' => $status, 'actions' => array_values($actions)];
            }

            return null;
        });
    }

    public function markConfirmationFailed(int $conversationId, string $messageUuid): void
    {
        $message = AssistantMessage::query()
            ->where('assistant_conversation_id', $conversationId)
            ->where('uuid', $messageUuid)
            ->first();

        if ($message === null || !is_array($message->blocks)) {
            return;
        }

        $blocks = array_values($message->blocks);
        foreach ($blocks as $index => $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'confirmation' && ($block['status'] ?? null) === 'confirmed') {
                $blocks[$index]['status'] = 'failed';
                $message->blocks = $blocks;
                $message->save();

                return;
            }
        }
    }

    private function toConversationEntity(
        AssistantConversation $model,
        bool $withMessages = false,
    ): ConversationEntity {
        $messages = null;
        if ($withMessages) {
            $messages = $model->messages
                ->map(fn (AssistantMessage $message): MessageEntity => $this->toMessageEntity($message))
                ->values()
                ->all();
        }

        return new ConversationEntity(
            id: (int) $model->id,
            uuid: (string) $model->uuid,
            companyId: (int) $model->company_id,
            userId: (int) $model->user_id,
            title: (string) $model->title,
            lastMessageAt: $model->last_message_at !== null
                ? new DateTimeImmutable($model->last_message_at->toAtomString())
                : null,
            archivedAt: $model->archived_at !== null
                ? new DateTimeImmutable($model->archived_at->toAtomString())
                : null,
            createdAt: new DateTimeImmutable($model->created_at->toAtomString()),
            updatedAt: new DateTimeImmutable($model->updated_at->toAtomString()),
            messages: $messages,
        );
    }

    private function toMessageEntity(AssistantMessage $model): MessageEntity
    {
        return new MessageEntity(
            id: (int) $model->id,
            uuid: (string) $model->uuid,
            conversationId: (int) $model->assistant_conversation_id,
            role: (string) $model->role,
            content: (string) $model->content,
            blocks: is_array($model->blocks) ? array_values($model->blocks) : null,
            toolsUsed: is_array($model->tools_used) ? array_values(array_map('strval', $model->tools_used)) : null,
            grounded: (bool) $model->grounded,
            model: $model->model !== null ? (string) $model->model : null,
            createdAt: new DateTimeImmutable($model->created_at->toAtomString()),
        );
    }
}
