<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\ServiceOrders\CloseServiceOrderByAiUseCase;
use App\Application\UseCases\ServiceOrders\GetServiceOrderDiagnosisUseCase;
use App\Application\UseCases\ServiceOrders\PreviewServiceOrderClosingUseCase;
use App\Application\UseCases\ServiceOrders\RecordAiDiagnosesUseCase;
use App\Core\Enums\AiWriteAction;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceOrders\CloseServiceOrderByAiRequest;
use App\Http\Requests\ServiceOrders\RecordAiDiagnosesRequest;
use App\Http\Resources\ServiceOrderResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tacto of a service order from an AI client (assistant, MCP): dictated verdicts, and the
 * closing with its decisions on bulls and empties, previewed first.
 */
class ServiceOrderAiController extends Controller
{
    public function __construct(
        private readonly RecordAiDiagnosesUseCase $recordDiagnoses,
        private readonly CloseServiceOrderByAiUseCase $closeOrder,
        private readonly GetServiceOrderDiagnosisUseCase $getDiagnosis,
        private readonly PreviewServiceOrderClosingUseCase $previewClosing,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
        private readonly IServiceOrderRepository $orders,
    ) {
    }

    /** Verdicts dictated for one order, and how its tacto stands after them. */
    public function diagnoses(RecordAiDiagnosesRequest $request, int $id): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-ID');
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        try {
            $dto = $request->toDto($id, $companyId, $userId);
            $results = $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::TACTO_DIAGNOSE,
                fn (): array => ($this->recordDiagnoses)($dto),
                fn (array $results): array => AiWriteSubjects::diagnoses($this->orderCode($id, $companyId), $dto->diagnosisDate, $results),
            );
            $detail = ($this->getDiagnosis)($id, $companyId);
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }

        $females = [];
        foreach ($detail['females'] as $female) {
            $females[(int) $female['female_caravan_id']] = $female;
        }

        return response()->json(['data' => [
            'order_id' => $id,
            'code' => $detail['code'],
            'batch_name' => $detail['batch_name'],
            'status' => $detail['status'],
            'diagnosis_date' => $dto->diagnosisDate,
            'results' => array_map(static function (array $result) use ($females): array {
                $female = $females[$result['caravan_id']] ?? [];

                return $result + [
                    'gestation_stage' => $female['gestation_stage'] ?? null,
                    'gestation_months' => $female['gestation_months'] ?? null,
                    'is_provisional_empty' => (bool) ($female['is_provisional_empty'] ?? false),
                ];
            }, $results),
            'summary' => $detail['summary'],
            'pending_if_closed_today' => $detail['pending_if_closed_today'],
            'ai_close_blocker' => $detail['ai_close_blocker'],
        ]], 201);
    }

    /** What closing the order on a day would leave and which decisions it needs; writes nothing. */
    public function closingPreview(Request $request, int $id): JsonResponse
    {
        $date = (string) $request->query('closing_date', date('Y-m-d'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $date > date('Y-m-d')) {
            return response()->json(['message' => 'La fecha de cierre tiene que ser hoy o anterior (AAAA-MM-DD).'], 422);
        }

        try {
            return response()->json(['data' => ($this->previewClosing)($id, (int) $request->header('X-Company-ID'), $date)]);
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }
    }

    /** Closes the order with the decisions the user stated. */
    public function close(CloseServiceOrderByAiRequest $request, int $id): JsonResponse
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        try {
            $result = $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::SERVICE_ORDER_CLOSE,
                fn (): array => ($this->closeOrder)($request->toDto($id, (int) $request->header('X-Company-ID'), $userId)),
                AiWriteSubjects::serviceOrderClose(...),
            );
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }

        $reference = static fn ($order): ?array => $order !== null ? ['id' => $order->getId(), 'code' => $order->getCode()] : null;

        return response()->json([
            'data' => new ServiceOrderResource($result['order']),
            'already_closed' => $result['already_closed'],
            'continuation_order' => $reference($result['continuation_order']),
            'transfer_order' => $reference($result['transfer_order']),
            'moved_female_count' => count($result['moved_female_ids']),
        ], $result['already_closed'] ? 200 : 201);
    }

    private function orderCode(int $orderId, int $companyId): string
    {
        return $this->orders->findById($orderId, $companyId)?->getCode() ?? "#{$orderId}";
    }

    private function domainError(ServiceOrderDomainException $e): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $e->getMessage(),
            'code' => $e->getReasonCode(),
        ] + $e->getContext(), static fn ($value) => $value !== null), 422);
    }
}
