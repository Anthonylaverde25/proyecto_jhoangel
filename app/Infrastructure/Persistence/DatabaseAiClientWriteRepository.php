<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\AiChannel;
use App\Core\Enums\AiWriteAction;
use App\Core\Interfaces\IAiClientWriteRepository;
use App\Core\ValueObjects\AiClientOrigin;
use App\Core\ValueObjects\AiClientWriteFilter;
use App\Core\ValueObjects\AiClientWriteRow;
use App\Core\ValueObjects\AiWriteSubject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DatabaseAiClientWriteRepository implements IAiClientWriteRepository
{
    public function record(string $operationId, AiClientOrigin $origin, AiWriteAction $action, array $subjects): void
    {
        if ($subjects === []) {
            return;
        }

        $now = now()->format('Y-m-d H:i:s');

        DB::table('ai_client_writes')->insert(array_map(static fn (AiWriteSubject $subject): array => [
            'operation_id' => $operationId,
            'channel' => $origin->channel->value,
            'action' => $action->value,
            'subject_type' => $subject->type,
            'subject_id' => $subject->id,
            'subject_label' => mb_substr($subject->label, 0, 150),
            'summary' => mb_substr($subject->summary, 0, 255),
            'details' => $subject->details === [] ? null : json_encode($subject->details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'user_id' => $origin->userId,
            'company_id' => $origin->companyId,
            'mcp_connection_id' => $origin->connectionId,
            'created_at' => $now,
        ], $subjects));
    }

    public function paginate(AiClientWriteFilter $filter): array
    {
        $query = $this->filtered($filter);
        $total = (clone $query)->count();

        $rows = $query
            ->leftJoin('users', 'users.id', '=', 'w.user_id')
            ->leftJoin('mcp_connections as c', 'c.id', '=', 'w.mcp_connection_id')
            ->orderByDesc('w.created_at')
            ->orderByDesc('w.id')
            ->forPage($filter->page, $filter->perPage)
            ->get(['w.*', 'users.name as user_name', 'c.name as connection_name']);

        return [
            'items' => $rows->map(static fn (object $row): AiClientWriteRow => new AiClientWriteRow(
                id: (int) $row->id,
                operationId: (string) $row->operation_id,
                channel: AiChannel::from((string) $row->channel),
                action: AiWriteAction::from((string) $row->action),
                subjectType: (string) $row->subject_type,
                subjectId: (int) $row->subject_id,
                subjectLabel: (string) $row->subject_label,
                summary: (string) $row->summary,
                details: $row->details !== null ? (array) json_decode((string) $row->details, true) : [],
                userId: $row->user_id !== null ? (int) $row->user_id : null,
                userName: $row->user_name !== null ? (string) $row->user_name : null,
                connectionId: $row->mcp_connection_id !== null ? (int) $row->mcp_connection_id : null,
                connectionName: $row->connection_name !== null ? (string) $row->connection_name : null,
                // Stored in the app timezone (UTC); sent with its offset so the screen shows local time.
                createdAt: (new \DateTimeImmutable((string) $row->created_at, new \DateTimeZone((string) config('app.timezone'))))->format(DATE_ATOM),
            ))->all(),
            'total' => $total,
            'page' => $filter->page,
            'per_page' => $filter->perPage,
            'channel_counts' => $this->channelCounts($filter),
        ];
    }

    /** @return array<string, int> every channel, zero included */
    private function channelCounts(AiClientWriteFilter $filter): array
    {
        $counts = $this->filtered(new AiClientWriteFilter(
            companyId: $filter->companyId,
            action: $filter->action,
            userId: $filter->userId,
            from: $filter->from,
            to: $filter->to,
            search: $filter->search,
        ))->groupBy('w.channel')->pluck(DB::raw('count(*)'), 'w.channel');

        $result = [];
        foreach (AiChannel::cases() as $channel) {
            $result[$channel->value] = (int) ($counts[$channel->value] ?? 0);
        }

        return $result;
    }

    private function filtered(AiClientWriteFilter $filter): Builder
    {
        $query = DB::table('ai_client_writes as w')->where('w.company_id', $filter->companyId);

        if ($filter->channel !== null) {
            $query->where('w.channel', $filter->channel->value);
        }
        if ($filter->action !== null) {
            $query->where('w.action', $filter->action->value);
        }
        if ($filter->userId !== null) {
            $query->where('w.user_id', $filter->userId);
        }
        if ($filter->from !== null) {
            $query->where('w.created_at', '>=', $filter->from . ' 00:00:00');
        }
        if ($filter->to !== null) {
            $query->where('w.created_at', '<=', $filter->to . ' 23:59:59');
        }
        if ($filter->search !== null && $filter->search !== '') {
            $like = '%' . addcslashes($filter->search, '%_\\') . '%';
            $query->where(static fn (Builder $q) => $q->where('w.subject_label', 'like', $like)->orWhere('w.summary', 'like', $like));
        }

        return $query;
    }
}
