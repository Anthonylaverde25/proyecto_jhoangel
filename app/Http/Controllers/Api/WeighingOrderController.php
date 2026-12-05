<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\RegisterBatchWeighingDTO;
use App\Application\UseCases\WeighingOrders\AssignWeighingOrderUseCase;
use App\Application\UseCases\WeighingOrders\BuildWeighingOrderWhatsAppShareUseCase;
use App\Application\UseCases\WeighingOrders\GetWeighingOrderUseCase;
use App\Application\UseCases\WeighingOrders\ListBatchWeighingsUseCase;
use App\Application\UseCases\WeighingOrders\RecordWeighingOrderWhatsAppNotificationUseCase;
use App\Application\UseCases\WeighingOrders\RegisterBatchWeighingUseCase;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\WeighingOrders\AssignWeighingOrderRequest;
use App\Http\Requests\WeighingOrders\RecordWeighingOrderNotificationRequest;
use App\Http\Requests\WeighingOrders\RegisterBatchWeighingRequest;
use App\Http\Resources\WeighingOrderResource;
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
        $status = $e->getErrorCode() === 'WEIGHING_ORDER_NOT_FOUND' ? 404 : 422;

        return response()->json(['message' => $e->getMessage(), 'code' => $e->getErrorCode()], $status);
    }
}
