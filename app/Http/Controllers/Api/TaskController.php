<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\Task\CreateTaskDTO;
use App\Application\DTOs\Task\UpdateTaskDTO;
use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\Task\BuildTaskWhatsAppShareUseCase;
use App\Application\UseCases\Task\CreateTaskUseCase;
use App\Application\UseCases\Task\DeleteTaskUseCase;
use App\Application\UseCases\Task\ListTasksUseCase;
use App\Application\UseCases\Task\RecordTaskWhatsAppNotificationUseCase;
use App\Application\UseCases\Task\ShowTaskUseCase;
use App\Application\UseCases\Task\UpdateTaskUseCase;
use App\Core\Entities\TaskEntity;
use App\Core\Enums\AiWriteAction;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Task\ListTasksRequest;
use App\Http\Requests\Task\RecordTaskWhatsAppNotificationRequest;
use App\Http\Requests\Task\StoreTaskRequest;
use App\Http\Requests\Task\UpdateTaskRequest;
use App\Http\Resources\TaskResource;
use App\Http\Support\AiClientOriginResolver;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Company tasks. The screen writes through store / update; the AI channels (assistant, MCP, WhatsApp)
 * through storeFromAi / updateFromAi, the same use cases plus their trace in ai_client_writes.
 */
class TaskController extends Controller
{
    public function index(ListTasksRequest $request, ListTasksUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $page = $useCase($request->toFilter((int) $companyContext->getCompanyId()));

        return response()->json([
            'data' => TaskResource::collection($page['items'])->resolve($request),
            'meta' => [
                'total' => $page['total'],
                'page' => $page['page'],
                'per_page' => $page['per_page'],
                'last_page' => max(1, (int) ceil($page['total'] / $page['per_page'])),
            ],
        ]);
    }

    public function store(StoreTaskRequest $request, CreateTaskUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $task = $useCase($this->createDto($request, $companyContext));

        return (new TaskResource($task))->response()->setStatusCode(201);
    }

    /** A task recorded by an AI channel after the user asked for it (see RestrictMcpTokenScope). */
    public function storeFromAi(
        StoreTaskRequest $request,
        CreateTaskUseCase $useCase,
        ICompanyContext $companyContext,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        $task = $journal->within(
            $origins->resolve($request),
            AiWriteAction::TASK_CREATE,
            fn (): TaskEntity => $useCase($this->createDto($request, $companyContext)),
            static fn (TaskEntity $task): array => AiWriteSubjects::task($task),
        );

        return (new TaskResource($task))->response()->setStatusCode(201);
    }

    public function show(int $id, ShowTaskUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $task = $useCase($id, (int) $companyContext->getCompanyId());

        return $task !== null
            ? (new TaskResource($task))->response()
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    public function update(int $id, UpdateTaskRequest $request, UpdateTaskUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $task = $useCase($this->updateDto($id, $request, $companyContext));

        return $task !== null
            ? (new TaskResource($task))->response()
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    /** A task edited by an AI channel after the user asked for it (see RestrictMcpTokenScope). */
    public function updateFromAi(
        int $id,
        UpdateTaskRequest $request,
        UpdateTaskUseCase $useCase,
        ICompanyContext $companyContext,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        $task = $journal->within(
            $origins->resolve($request),
            AiWriteAction::TASK_UPDATE,
            fn (): ?TaskEntity => $useCase($this->updateDto($id, $request, $companyContext)),
            static fn (?TaskEntity $task): array => $task !== null ? AiWriteSubjects::task($task) : [],
        );

        return $task !== null
            ? (new TaskResource($task))->response()
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    public function destroy(int $id, Request $request, DeleteTaskUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $deleted = $useCase($id, (int) $companyContext->getCompanyId(), (int) $request->user()->getAuthIdentifier());

        return $deleted
            ? response()->json([], 204)
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    public function whatsappShare(
        int $id,
        Request $request,
        BuildTaskWhatsAppShareUseCase $useCase,
        ICompanyContext $companyContext,
    ): JsonResponse {
        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $employeeId = isset($validated['employee_id']) ? (int) $validated['employee_id'] : null;

        try {
            $payload = $useCase(
                $id,
                (int) $companyContext->getCompanyId(),
                (int) $request->user()->getAuthIdentifier(),
                $employeeId,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $payload !== null
            ? response()->json($payload)
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    public function recordWhatsAppNotification(
        int $id,
        RecordTaskWhatsAppNotificationRequest $request,
        RecordTaskWhatsAppNotificationUseCase $useCase,
        ICompanyContext $companyContext,
    ): JsonResponse {
        try {
            $task = $useCase(
                $id,
                (int) $companyContext->getCompanyId(),
                (int) $request->user()->getAuthIdentifier(),
                (int) $request->validated('employee_id'),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $task !== null
            ? (new TaskResource($task))->response()
            : response()->json(['message' => 'La tarea no existe.'], 404);
    }

    private function createDto(StoreTaskRequest $request, ICompanyContext $companyContext): CreateTaskDTO
    {
        return new CreateTaskDTO(
            companyId: (int) $companyContext->getCompanyId(),
            description: (string) $request->validated('description'),
            urgency: $request->urgency(),
            providerIds: $request->providerIds(),
            employeeId: $request->employeeId(),
            scheduledFor: $request->scheduledFor(),
            actorUserId: (int) $request->user()->getAuthIdentifier(),
        );
    }

    private function updateDto(int $id, UpdateTaskRequest $request, ICompanyContext $companyContext): UpdateTaskDTO
    {
        return new UpdateTaskDTO(
            taskId: $id,
            companyId: (int) $companyContext->getCompanyId(),
            description: $request->description(),
            urgency: $request->urgency(),
            providerIds: $request->providerIds(),
            changesAssignee: $request->changesAssignee(),
            employeeId: $request->employeeId(),
            changesSchedule: $request->changesSchedule(),
            scheduledFor: $request->scheduledFor(),
            status: $request->status(),
            actorUserId: (int) $request->user()->getAuthIdentifier(),
        );
    }
}
