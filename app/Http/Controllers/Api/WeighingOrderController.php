<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\RegisterBatchWeighingDTO;
use App\Application\DTOs\RegisterPaddockWeighingDTO;
use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\WeighingOrders\AssignWeighingOrderUseCase;
use App\Application\UseCases\WeighingOrders\BuildWeighingOrderWhatsAppShareUseCase;
use App\Application\UseCases\WeighingOrders\GetPaddockWeighingCompositionUseCase;
use App\Application\UseCases\WeighingOrders\GetWeighingOrderUseCase;
use App\Application\UseCases\WeighingOrders\ListBatchWeighingsUseCase;
use App\Application\UseCases\WeighingOrders\PreviewBatchWeighingUseCase;
use App\Application\UseCases\WeighingOrders\PreviewPaddockWeighingUseCase;
use App\Application\UseCases\WeighingOrders\RecordWeighingOrderWhatsAppNotificationUseCase;
use App\Application\UseCases\WeighingOrders\RegisterAiBatchWeighingUseCase;
use App\Application\UseCases\WeighingOrders\RegisterBatchWeighingUseCase;
use App\Application\UseCases\WeighingOrders\RegisterPaddockWeighingUseCase;
use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\Enums\AiWriteAction;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\WeighingOrders\AiBatchWeighingRequest;
use App\Http\Requests\WeighingOrders\AiPaddockWeighingRequest;
use App\Http\Requests\WeighingOrders\AssignWeighingOrderRequest;
use App\Http\Requests\WeighingOrders\RecordWeighingOrderNotificationRequest;
use App\Http\Requests\WeighingOrders\RegisterBatchWeighingRequest;
use App\Http\Requests\WeighingOrders\RegisterPaddockWeighingRequest;
use App\Http\Resources\WeighingOrderResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeighingOrderController extends Controller
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function show(int $id, GetWeighingOrderUseCase $useCase): JsonResponse
    {
        $order = $useCase($id, $this->companyId());

        if ($order === null) {
            return response()->json([
                'message' => 'La orden de pesaje no existe.',
                'code' => 'WEIGHING_ORDER_NOT_FOUND',
            ], 404);
        }

        return response()->json(new WeighingOrderResource($order));
    }

    public function registerBatch(RegisterBatchWeighingRequest $request, RegisterBatchWeighingUseCase $useCase): JsonResponse
    {
        try {
            $dto = RegisterBatchWeighingDTO::fromArray($request->validated(), $this->companyId(), $request->user()?->id);
            $order = $useCase($dto);
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order), 201);
    }

    public function registerPaddock(RegisterPaddockWeighingRequest $request, int $id, RegisterPaddockWeighingUseCase $useCase): JsonResponse
    {
        try {
            $dto = RegisterPaddockWeighingDTO::fromArray($request->validated(), $id, $this->companyId(), $request->user()?->id);
            $order = $useCase($dto);
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order), 201);
    }

    /**
     * A batch weighing from an AI channel: with `dry_run` the review the user confirms (nothing is
     * written); without it, the same write as the screen, journaled as an AI write.
     */
    public function aiRegisterBatch(
        AiBatchWeighingRequest $request,
        int $id,
        PreviewBatchWeighingUseCase $preview,
        RegisterAiBatchWeighingUseCase $register,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        try {
            $dto = RegisterBatchWeighingDTO::fromArray([...$request->validated(), 'batch_id' => $id], $this->companyId(), $request->user()?->id);
            if ($request->dryRun()) {
                return response()->json($preview($dto));
            }
            $order = $journal->within(
                $origins->resolve($request),
                AiWriteAction::BATCH_WEIGHING,
                fn () => $register($dto),
                AiWriteSubjects::batchWeighing(...),
            );
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order), 201);
    }

    /**
     * A paddock weighing from an AI channel: with `dry_run` the review the user confirms (nothing is
     * written); without it, the same write as the screen, journaled as an AI write.
     */
    public function aiRegisterPaddock(
        AiPaddockWeighingRequest $request,
        int $id,
        PreviewPaddockWeighingUseCase $preview,
        RegisterPaddockWeighingUseCase $register,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        try {
            $dto = RegisterPaddockWeighingDTO::fromArray($request->validated(), $id, $this->companyId(), $request->user()?->id);
            if ($request->dryRun()) {
                return response()->json($preview($dto));
            }
            $order = $journal->within(
                $origins->resolve($request),
                AiWriteAction::PADDOCK_WEIGHING,
                fn () => $register($dto),
                AiWriteSubjects::paddockWeighing(...),
            );
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order), 201);
    }

    public function paddockComposition(int $id, GetPaddockWeighingCompositionUseCase $useCase): JsonResponse
    {
        try {
            $rows = $useCase($id, $this->companyId());
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(array_map(static fn (PaddockCategoryWeight $row): array => [
            'batch_id' => $row->batchId,
            'batch_name' => $row->batchName,
            'category_id' => $row->categoryId,
            'category_name' => $row->name,
            'sex' => $row->sex,
            'heads' => $row->heads,
            'weighed' => $row->weighed,
            'average_kg' => $row->averageKg,
        ], $rows));
    }

    public function byBatch(int $batchId, ListBatchWeighingsUseCase $useCase): JsonResponse
    {
        return response()->json(WeighingOrderResource::collection($useCase($batchId, $this->companyId())));
    }

    public function assign(AssignWeighingOrderRequest $request, int $id, AssignWeighingOrderUseCase $useCase): JsonResponse
    {
        try {
            $employeeId = $request->validated('employee_id');
            $order = $useCase(
                $id,
                $this->companyId(),
                $request->user()?->id,
                $employeeId !== null ? (int) $employeeId : null
            );
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order));
    }

    public function whatsappShare(Request $request, int $id, BuildWeighingOrderWhatsAppShareUseCase $useCase): JsonResponse
    {
        try {
            $rawEmployeeId = $request->query('employee_id');
            $employeeId = is_numeric($rawEmployeeId) ? (int) $rawEmployeeId : null;

            $payload = $useCase($id, $this->companyId(), $employeeId);
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json($payload);
    }

    public function recordWhatsAppNotification(
        RecordWeighingOrderNotificationRequest $request,
        int $id,
        RecordWeighingOrderWhatsAppNotificationUseCase $useCase
    ): JsonResponse {
        try {
            $order = $useCase(
                $id,
                $this->companyId(),
                $request->user()?->id,
                (int) $request->validated('employee_id')
            );
        } catch (WeighingOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeighingOrderResource($order));
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }

    private function domainError(WeighingOrderDomainException $e): JsonResponse
    {
        $status = in_array($e->getErrorCode(), ['WEIGHING_ORDER_NOT_FOUND', 'PADDOCK_NOT_FOUND', 'BATCH_NOT_FOUND'], true) ? 404 : 422;

        return response()->json(['message' => $e->getMessage(), 'code' => $e->getErrorCode()], $status);
    }
}
