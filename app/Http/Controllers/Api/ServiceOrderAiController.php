<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\ServiceOrders\CloseServiceOrderByDictationUseCase;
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
        private readonly CloseServiceOrderByDictationUseCase $closeByDictation,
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

    /**
     * What closing the order on a day would leave and which decisions it needs; writes nothing.
     * `diagnoses` (POST): the verdicts that will be sent with the closing.
     */
    public function closingPreview(Request $request, int $id): JsonResponse
    {
        $date = (string) $request->input('closing_date', date('Y-m-d'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $date > date('Y-m-d')) {
            return response()->json(['message' => 'La fecha de cierre tiene que ser hoy o anterior (AAAA-MM-DD).'], 422);
        }

        $loading = [];
        foreach (array_filter((array) $request->input('diagnoses', []), 'is_array') as $row) {
            $loading[(int) ($row['caravan_id'] ?? 0)] = [
                'is_pregnant' => filter_var($row['is_pregnant'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'months' => is_numeric($row['gestation_months'] ?? null) ? (float) $row['gestation_months'] : null,
            ];
        }

        try {
            return response()->json(['data' => ($this->previewClosing)($id, (int) $request->header('X-Company-ID'), $date, $loading)]);
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }
    }

    /**
     * Closes the order with the decisions the user stated, by caravan tag as said. `dry_run`
     * answers what is missing (pending vientres nobody named, the bulls) or what the closing would
     * do; recording with something missing or in doubt closes nothing (422).
     */
    public function close(CloseServiceOrderByAiRequest $request, int $id): JsonResponse
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        try {
            $dto = $request->toDto($id, (int) $request->header('X-Company-ID'), $userId);
            $outcome = $dto->dryRun
                ? ($this->closeByDictation)($dto)
                : $this->journal->within(
                    $this->origins->resolve($request),
                    AiWriteAction::SERVICE_ORDER_CLOSE,
                    fn (): array => ($this->closeByDictation)($dto),
                    static fn (array $outcome): array => $outcome['result'] !== null ? AiWriteSubjects::serviceOrderClose($outcome['result']) : [],
                );
        } catch (ServiceOrderDomainException $e) {
            return $this->domainError($e);
        }

        $answer = $outcome['answer'];
        if (!$dto->dryRun && !$answer['closed']) {
            $reasons = array_merge(
                array_column($answer['problems'] ?? [], 'message'),
                ($answer['pending_unnamed'] ?? []) !== [] ? ['Faltan pendientes: ' . implode(', ', $answer['pending_unnamed']) . '.'] : [],
                in_array('BULLS', $answer['missing'] ?? [], true) ? ['Los toros siguen en el lote: falta decidir qué pasa con ellos.'] : [],
                in_array('BULL_DESTINATION', $answer['missing'] ?? [], true) ? ['Falta el lote al que van los toros.'] : [],
                in_array('CONCEPTION', $answer['missing'] ?? [], true) ? ['Falta que digas cuándo se preñaron las que estuvieron antes con otros toros.'] : [],
                ...array_map(static fn (array $q): array => array_values($q['missing'] ?? []), $answer['breeding_questions'] ?? []),
            );

            return response()->json(['message' => 'No se cerró la orden: ' . implode(' ', $reasons), 'data' => $answer], 422);
        }

        return response()->json(['data' => $answer], !$dto->dryRun && !($answer['already_closed'] ?? false) ? 201 : 200);
    }

    private function domainError(ServiceOrderDomainException $e): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $e->getMessage(),
            'code' => $e->getReasonCode(),
        ] + $e->getContext(), static fn ($value) => $value !== null), 422);
    }
}
