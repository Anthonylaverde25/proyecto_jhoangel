<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\ServiceOrders\CloseServiceOrderByAiUseCase;
use App\Application\UseCases\ServiceOrders\ListEmptiesToConfirmUseCase;
use App\Application\UseCases\ServiceOrders\PreviewServiceOrderClosingUseCase;
use App\Application\UseCases\ServiceOrders\RecordAiDiagnosesUseCase;
use App\Application\UseCases\ServiceOrders\WithdrawBullsByAiUseCase;
use App\Core\Enums\AiWriteAction;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceOrders\CloseServiceOrderByAiRequest;
use App\Http\Requests\ServiceOrders\RecordAiDiagnosesRequest;
use App\Http\Requests\ServiceOrders\WithdrawBullsByAiRequest;
use App\Http\Resources\ServiceOrderResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tacto from an AI client (assistant, MCP, WhatsApp): dictated verdicts, checked before they
 * are recorded, and the closing with its decisions on bulls and empties, previewed first.
 */
class ServiceOrderAiController extends Controller
{
    public function __construct(
        private readonly RecordAiDiagnosesUseCase $recordDiagnoses,
        private readonly CloseServiceOrderByAiUseCase $closeOrder,
        private readonly PreviewServiceOrderClosingUseCase $previewClosing,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
        private readonly ListEmptiesToConfirmUseCase $emptiesToConfirm,
        private readonly WithdrawBullsByAiUseCase $withdrawBulls,
    ) {
    }

    /**
     * Verdicts dictated by caravan tag, for one order or for whichever open order each tag belongs
     * to. `dry_run` answers what recording would do and writes nothing (no trace either); a
     * recording with a tag in doubt or a rule refused records nothing and answers 422.
     */
    public function diagnoses(RecordAiDiagnosesRequest $request): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-ID');
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        try {
            $dto = $request->toDto($companyId, $userId);
            $answer = $dto->dryRun
                ? ($this->recordDiagnoses)($dto)
                : $this->journal->within(
                    $this->origins->resolve($request),
                    AiWriteAction::TACTO_DIAGNOSE,
                    fn (): array => ($this->recordDiagnoses)($dto),
                    AiWriteSubjects::diagnoses(...),
                );
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }

        if (!$dto->dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => 'No se registró ningún tacto: ' . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dto->dryRun ? 200 : 201);
    }

    /**
     * "Sacamos los toros": the whole torada leaves, each bull to the batch said or back to his
     * origin; the order stays open for the tacto. `dry_run` answers what it would do, writing
     * nothing; a bull without a known destination is a problem (422 when recording).
     */
    public function withdrawBulls(WithdrawBullsByAiRequest $request): JsonResponse
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        try {
            $dto = $request->toDto((int) $request->header('X-Company-ID'), $userId);
            $answer = $dto->dryRun
                ? ($this->withdrawBulls)($dto)
                : $this->journal->within(
                    $this->origins->resolve($request),
                    AiWriteAction::BULLS_WITHDRAW,
                    fn (): array => ($this->withdrawBulls)($dto),
                    AiWriteSubjects::bullsWithdraw(...),
                );
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }

        if (!$dto->dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => 'No se retiraron los toros: ' . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dto->dryRun ? 200 : 201);
    }

    /** Suggested re-checks: empties scanned too early, in every open order or in one (?service_order_id=). */
    public function emptiesToConfirm(Request $request): JsonResponse
    {
        $orderId = $request->query('service_order_id');

        try {
            return response()->json(['data' => ($this->emptiesToConfirm)(
                (int) $request->header('X-Company-ID'),
                is_numeric($orderId) ? (int) $orderId : null
            )]);
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }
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

    private function domainError(ServiceOrderDomainException $e): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $e->getMessage(),
            'code' => $e->getReasonCode(),
        ] + $e->getContext(), static fn ($value) => $value !== null), 422);
    }
}
