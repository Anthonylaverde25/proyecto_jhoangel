<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\Dest01\Dest01SubmissionDTO;
use App\Application\DTOs\WeaningOrders\EmitWeaningOrderDTO;
use App\Application\DTOs\WeaningOrders\WeaningExecutionDeclarationDTO;
use App\Application\DTOs\WeaningOrders\WeaningFieldData;
use App\Application\UseCases\WeaningOrders\WeaningOrderUseCases;
use App\Core\Enums\TransferOrderKind;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Exceptions\Dest01ValidationException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\TransferOrders\CancelTransferOrderRequest;
use App\Http\Requests\TransferOrders\TransferOrderReasonRequest;
use App\Http\Requests\WeaningOrders\AssignWeaningOrderRequest;
use App\Http\Requests\WeaningOrders\EmitWeaningOrderRequest;
use App\Http\Requests\WeaningOrders\ExecuteWeaningOrderRequest;
use App\Http\Requests\WeaningOrders\RecordWeaningOrderNotificationRequest;
use App\Http\Requests\WeaningOrders\RegisterWeaningRequest;
use App\Http\Resources\Dest01ResultResource;
use App\Http\Resources\WeaningOrderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Weaning orders, in both directions: issued before the chute and executed later (from the screen or
 * by scanning their DEST-01 sheet), or registered after the weaning already happened.
 */
final class WeaningOrderController extends Controller
{
    public function __construct(
        private readonly WeaningOrderUseCases $useCases,
        private readonly ICompanyContext $companyContext
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $status = is_string($status) ? TransferOrderStatus::tryFrom(strtoupper($status))?->value : null;
        $kind = $request->query('kind');
        $kind = is_string($kind) ? TransferOrderKind::tryFrom(strtoupper($kind))?->value : null;

        $orders = ($this->useCases->list)($this->companyId(), $status, $kind);

        return response()->json(array_map(
            fn ($order) => (new WeaningOrderResource($order))->summary()->resolve($request),
            $orders
        ));
    }

    public function store(EmitWeaningOrderRequest $request): JsonResponse
    {
        try {
            $dto = EmitWeaningOrderDTO::fromArray($request->validated(), $this->companyId(), $request->user()?->id);
            $orders = ($this->useCases->create)($dto);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        // The first order, as always; the others, when the calves went to several activities.
        return response()->json([
            ...(new WeaningOrderResource($orders[0]))->resolve($request),
            'related_orders' => $this->relatedOrders($orders),
        ], 201);
    }

    /**
     * "Registrar destete": an order born executed, for a weaning that already happened.
     */
    public function register(RegisterWeaningRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $dto = EmitWeaningOrderDTO::fromArray([...$validated, 'issue' => true], $this->companyId(), $request->user()?->id);
            $result = ($this->useCases->register)(
                $dto,
                WeaningFieldData::mapFromAnimals($validated['animals'], (bool) ($validated['not_weighed_rest'] ?? false)),
                Dest01SubmissionDTO::weighingIncidentFrom($validated['weighing_incident'] ?? null)
            );
        } catch (Dest01ValidationException $e) {
            return $this->sheetError($e);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        } catch (DomainException $e) {
            return response()->json(['status' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'order' => (new WeaningOrderResource($result['order']))->resolve($request),
            'related_orders' => $this->relatedOrders($result['orders']),
            'warnings' => $result['warnings'],
        ], 201);
    }

    public function update(EmitWeaningOrderRequest $request, int $id): JsonResponse
    {
        try {
            $dto = EmitWeaningOrderDTO::fromArray($request->validated(), $this->companyId(), $request->user()?->id);
            $order = ($this->useCases->updateDraft)($id, $dto);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function issue(Request $request, int $id): JsonResponse
    {
        try {
            $order = ($this->useCases->issue)($id, $this->companyId(), $request->user()?->id);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function show(int $id): JsonResponse
    {
        $order = ($this->useCases->get)($id, $this->companyId());

        if ($order === null) {
            return response()->json(['message' => 'La orden de destete no existe.', 'code' => 'WEANING_ORDER_NOT_FOUND'], 404);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function byCode(string $code): JsonResponse
    {
        $order = ($this->useCases->findByCode)($code, $this->companyId());

        if ($order === null) {
            return response()->json(['message' => "No existe la orden de destete {$code}.", 'code' => 'WEANING_ORDER_NOT_FOUND'], 404);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function printed(Request $request, int $id): JsonResponse
    {
        try {
            $order = ($this->useCases->markPrinted)($id, $this->companyId(), $request->user()?->id);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function closeIncomplete(TransferOrderReasonRequest $request, int $id): JsonResponse
    {
        try {
            $completedBy = $request->validated('completed_by_employee_id');
            $order = ($this->useCases->closeIncomplete)(
                $id,
                $this->companyId(),
                $request->user()?->id,
                (string) $request->validated('reason'),
                $completedBy !== null ? (int) $completedBy : null
            );
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function assign(AssignWeaningOrderRequest $request, int $id): JsonResponse
    {
        try {
            $employeeId = $request->validated('employee_id');
            $order = ($this->useCases->assign)(
                $id,
                $this->companyId(),
                $request->user()?->id,
                $employeeId !== null ? (int) $employeeId : null
            );
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function whatsappShare(Request $request, int $id): JsonResponse
    {
        try {
            $rawEmployeeId = $request->query('employee_id');
            $employeeId = is_numeric($rawEmployeeId) ? (int) $rawEmployeeId : null;

            $payload = ($this->useCases->whatsappShare)($id, $this->companyId(), $employeeId);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json($payload);
    }

    public function recordWhatsAppNotification(RecordWeaningOrderNotificationRequest $request, int $id): JsonResponse
    {
        try {
            $order = ($this->useCases->recordWhatsAppNotification)(
                $id,
                $this->companyId(),
                $request->user()?->id,
                (int) $request->validated('employee_id')
            );
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    public function cancel(CancelTransferOrderRequest $request, int $id): JsonResponse
    {
        try {
            $order = ($this->useCases->cancel)($id, $this->companyId(), $request->user()?->id, $request->validated('reason'));
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        }

        return response()->json(new WeaningOrderResource($order));
    }

    /**
     * Executes the order from the screen. Answers with the same shape as the DEST-01 endpoint,
     * because it is the same weaning.
     */
    public function execute(ExecuteWeaningOrderRequest $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = ($this->useCases->execute)(
                $id,
                $this->companyId(),
                $request->user()?->id,
                $validated['weaning_date'] ?? null,
                WeaningFieldData::mapFromAnimals($validated['animals'] ?? [], (bool) ($validated['not_weighed_rest'] ?? false)),
                isset($validated['caravan_ids']) ? array_map('intval', $validated['caravan_ids']) : null,
                WeaningExecutionDeclarationDTO::fromArray($validated),
                (bool) ($validated['not_weighed_rest'] ?? false),
                Dest01SubmissionDTO::weighingIncidentFrom($validated['weighing_incident'] ?? null),
                isset($validated['completed_by_employee_id']) ? (int) $validated['completed_by_employee_id'] : null
            );
        } catch (Dest01ValidationException $e) {
            return $this->sheetError($e);
        } catch (WeaningOrderDomainException $e) {
            return $this->domainError($e);
        } catch (DomainException $e) {
            return response()->json(['status' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => Dest01ResultResource::message($result),
            'data' => (new Dest01ResultResource($result))->resolve($request),
        ], 201);
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }

    private function sheetError(Dest01ValidationException $e): JsonResponse
    {
        return response()->json([
            'status' => 'invalid',
            'message' => $e->getMessage(),
            'header_errors' => $e->getHeaderErrors(),
            'row_errors' => $e->getRowErrors(),
        ], 422);
    }

    private function domainError(WeaningOrderDomainException $e): JsonResponse
    {
        $status = $e->getErrorCode() === 'WEANING_ORDER_NOT_FOUND' ? 404 : 422;
        $body = ['message' => $e->getMessage(), 'code' => $e->getErrorCode()];

        // A refusal that names calves: each one on its own row, for the grid to mark.
        if ($e->getRowErrors() !== []) {
            $body['row_errors'] = $e->getRowErrors();
        }

        return response()->json($body, $status);
    }

    /**
     * The orders created besides the first, one per other destination activity.
     *
     * @param list<\App\Core\Entities\WeaningOrderEntity> $orders
     * @return list<array{id: ?int, code: string, destination_activity: array{id: int, name: ?string}}>
     */
    private function relatedOrders(array $orders): array
    {
        return array_map(fn ($order) => [
            'id' => $order->getId(),
            'code' => $order->getCode(),
            'destination_activity' => ['id' => $order->getDestinationActivityId(), 'name' => $order->getDestinationActivityName()],
        ], array_slice($orders, 1));
    }
}
