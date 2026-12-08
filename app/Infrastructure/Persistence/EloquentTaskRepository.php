<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\TaskMapper;
use App\Core\Entities\TaskEntity;
use App\Core\Enums\TaskStatus;
use App\Core\Enums\TaskUrgency;
use App\Core\Interfaces\ITaskRepository;
use App\Core\ValueObjects\TaskFilter;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EloquentTaskRepository implements ITaskRepository
{
    private const RELATIONS = [
        'providers:id,name',
        'employee:id,first_name,last_name',
        'notifiedEmployee:id,first_name,last_name',
    ];

    public function create(TaskEntity $task, array $providerIds): TaskEntity
    {
        return DB::transaction(function () use ($task, $providerIds): TaskEntity {
            $model = Task::query()->create([
                'company_id' => $task->getCompanyId(),
                'description' => $task->getDescription(),
                'urgency' => $task->getUrgency()->value,
                'status' => $task->getStatus()->value,
                'employee_id' => $task->getAssignee()?->id,
                'scheduled_for' => $task->getScheduledFor()?->format('Y-m-d'),
                'completed_at' => $task->getCompletedAt(),
            ]);

            $model->providers()->attach(
                array_fill_keys($providerIds, ['company_id' => $task->getCompanyId()])
            );

            return TaskMapper::toDomain($model->load(self::RELATIONS));
        });
    }

    public function findForCompany(int $taskId, int $companyId): ?TaskEntity
    {
        $model = Task::query()
            ->with(self::RELATIONS)
            ->where('tasks.company_id', $companyId)
            ->find($taskId);

        return $model !== null ? TaskMapper::toDomain($model) : null;
    }

    public function update(TaskEntity $task, ?array $providerIds): TaskEntity
    {
        return DB::transaction(function () use ($task, $providerIds): TaskEntity {
            $model = Task::query()
                ->where('tasks.company_id', $task->getCompanyId())
                ->findOrFail($task->getId());

            $model->update([
                'description' => $task->getDescription(),
                'urgency' => $task->getUrgency()->value,
                'status' => $task->getStatus()->value,
                'employee_id' => $task->getAssignee()?->id,
                'scheduled_for' => $task->getScheduledFor()?->format('Y-m-d'),
                'completed_at' => $task->getCompletedAt(),
                'notified_employee_id' => $task->getNotifiedEmployee()?->id,
                'notified_at' => $task->getNotifiedAt(),
            ]);

            if ($providerIds !== null) {
                $model->providers()->sync(
                    array_fill_keys($providerIds, ['company_id' => $task->getCompanyId()])
                );
                // sync() alone does not bump the task when only its providers change.
                $model->touch();
            }

            return TaskMapper::toDomain($model->load(self::RELATIONS));
        });
    }

    public function paginate(TaskFilter $filter): array
    {
        $query = Task::query()
            ->with(self::RELATIONS)
            ->where('tasks.company_id', $filter->companyId)
            ->when($filter->status !== null, fn (Builder $q) => $q->where('status', $filter->status?->value))
            ->when($filter->urgency !== null, fn (Builder $q) => $q->where('urgency', $filter->urgency?->value))
            ->when($filter->employeeId !== null, fn (Builder $q) => $q->where('tasks.employee_id', $filter->employeeId))
            ->when($filter->providerId !== null, fn (Builder $q) => $q->whereHas(
                'providers',
                fn (Builder $p) => $p->where('partners.id', $filter->providerId)
            ))
            ->when($filter->search !== null && $filter->search !== '', fn (Builder $q) => $q->where(
                'description',
                'like',
                '%' . addcslashes((string) $filter->search, '%_\\') . '%'
            ));

        $total = (clone $query)->count();

        $models = $query
            ->orderByRaw("CASE status WHEN '" . TaskStatus::PENDING->value . "' THEN 0 ELSE 1 END ASC")
            ->orderByRaw($this->urgencyRankSql() . ' DESC')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($filter->page, $filter->perPage)
            ->get();

        return [
            'items' => $models->map(fn (Task $model): TaskEntity => TaskMapper::toDomain($model))->values()->all(),
            'total' => $total,
            'page' => $filter->page,
            'per_page' => $filter->perPage,
        ];
    }

    public function deleteForCompany(int $taskId, int $companyId): bool
    {
        return DB::transaction(static function () use ($taskId, $companyId): bool {
            $model = Task::query()
                ->where('tasks.company_id', $companyId)
                ->find($taskId);

            if ($model === null) {
                return false;
            }

            $model->providers()->detach();
            $model->delete();

            return true;
        });
    }

    /** CASE over the stored codes, ranked by TaskUrgency (portable across MySQL and SQLite). */
    private function urgencyRankSql(): string
    {
        $whens = array_map(
            static fn (TaskUrgency $urgency): string => sprintf("WHEN '%s' THEN %d", $urgency->value, $urgency->rank()),
            TaskUrgency::cases()
        );

        return 'CASE urgency ' . implode(' ', $whens) . ' ELSE 0 END';
    }
}
