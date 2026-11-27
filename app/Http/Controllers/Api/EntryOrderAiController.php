<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\EntryOrders\LoadDteDTO;
use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\EntryOrders\EntryOrderUseCases;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Enums\AiWriteAction;
use App\Core\Exceptions\EntryDteValidationException;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\EntryOrders\AttachEntryOrderDteDocumentRequest;
use App\Http\Requests\EntryOrders\CorrectEntryOrderDteHeadCountRequest;
use App\Http\Requests\EntryOrders\IdentifyEntryOrderCaravansByAiRequest;
use App\Http\Requests\EntryOrders\LoadEntryOrderDteRequest;
use App\Http\Requests\EntryOrders\ReceiveEntryOrderHeadsByAiRequest;
use App\Http\Resources\EntryOrderResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The entry of bought livestock from an AI client (assistant, MCP, WhatsApp): load a DTE, correct
 * the head it declares, and receive its head by count. The same use cases and rules as the screen;
 * each write leaves its trace (ai_client_writes) with the channel it came through.
 */
final class EntryOrderAiController extends Controller
{
    public function __construct(
        private readonly EntryOrderUseCases $useCases,
        private readonly ICompanyContext $companyContext,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /** "Cargar DTE" on an order still waiting for the head it bought. */
    public function loadDte(LoadEntryOrderDteRequest $request, int $id): JsonResponse
    {
        $dto = LoadDteDTO::fromArray($request->validated());

        return $this->write($request, AiWriteAction::ENTRY_DTE_LOAD, 201, fn (): array => ($this->useCases->loadDte)(
            $id,
            $this->companyId(),
            $this->userId($request),
            $dto
        ), fn (array $result): array => $this->dteLoadedSubject($result, (string) $dto->dteNumber, $dto));
    }

    /** "Cargar DTE" on head that moved without it (rows loaded before the DT-e was required). */
    public function attachDteDocument(AttachEntryOrderDteDocumentRequest $request, int $id, int $dteId): JsonResponse
    {
        $dto = LoadDteDTO::fromArray($request->validated());

        return $this->write($request, AiWriteAction::ENTRY_DTE_LOAD, 200, fn (): array => ($this->useCases->attachDteDocument)(
            $id,
            $this->companyId(),
            $this->userId($request),
            $dteId,
            $dto
        ), fn (array $result): array => $this->dteLoadedSubject($result, (string) $dto->dteNumber, $dto));
    }

    /** "Corregir cabezas" of a DTE loaded wrong. */
    public function correctDteHeadCount(CorrectEntryOrderDteHeadCountRequest $request, int $id, int $dteId): JsonResponse
    {
        $headCount = (int) $request->validated('head_count');
        $reason = trim((string) $request->validated('reason'));
        $from = null;

        return $this->write($request, AiWriteAction::ENTRY_DTE_CORRECT, 200, function () use ($request, $id, $dteId, $headCount, $reason, &$from): array {
            $from = ($this->useCases->get)($id, $this->companyId())?->findDte($dteId)->getHeadCount();

            return ($this->useCases->correctDteHeadCount)($id, $this->companyId(), $this->userId($request), $dteId, $headCount, $reason);
        }, function (array $result) use ($dteId, $headCount, $reason, &$from): array {
            $order = $result['order'];
            $dte = $order->findDte($dteId);

            return AiWriteSubjects::entryOrder(
                $order,
                sprintf('%s: %s → %d cab. · Motivo: %s', $dte->label(), $from ?? '?', $headCount, $reason),
                [
                    'dte_number' => $dte->getDteNumber(),
                    'from_head_count' => $from,
                    'head_count' => $headCount,
                    'reason' => $reason,
                    'warnings' => self::messages($result['warnings']),
                ]
            );
        });
    }

    /** "Recibir": the head of one DTE that arrived, by count, and the batches they went to. */
    public function receive(ReceiveEntryOrderHeadsByAiRequest $request, int $id): JsonResponse
    {
        $dto = $request->toDto();

        return $this->write($request, AiWriteAction::ENTRY_RECEIVE, 200, fn (): array => ($this->useCases->receive)(
            $id,
            $this->companyId(),
            $this->userId($request),
            $dto
        ), function (array $result) use ($request, $dto): array {
            /** @var EntryOrderEntity $order */
            $order = $result['order'];
            $dte = $order->findDte((int) $dto->dteId);
            $resource = (new EntryOrderResource($order))->resolve($request);
            $names = [];
            foreach ($resource['dtes'] ?? [] as $row) {
                if ((int) $row['id'] === (int) $dto->dteId) {
                    foreach ($row['pending_by_batch'] as $pending) {
                        $names[(int) $pending['batch']['id']] = (string) ($pending['batch']['name'] ?? '');
                    }
                }
            }
            $split = [];
            foreach ($dte->getPendingByBatch() as $batchId => $head) {
                $split[] = ['batch' => $names[(int) $batchId] ?? "#{$batchId}", 'head_count' => (int) $head];
            }

            $summary = sprintf(
                '%s · %d de %d cab. el %s',
                $dte->label(),
                (int) $dto->receivedHeadCount,
                $dte->getHeadCount(),
                AiWriteSubjects::dayOf($dto->receivedAt)
            );
            if ($split !== []) {
                $summary .= ' · ' . implode(', ', array_map(fn (array $s) => "{$s['batch']} {$s['head_count']}", $split));
            }

            return AiWriteSubjects::entryOrder($order, $summary, [
                'dte_number' => $dte->getDteNumber(),
                'received_at' => $dto->receivedAt,
                'received_head_count' => $dto->receivedHeadCount,
                'declared_head_count' => $dte->getHeadCount(),
                'heads_by_batch' => $split,
                'reason' => $dto->reason,
                'destination_reason' => $dto->destinationReason,
                'warnings' => self::messages($result['warnings']),
            ]);
        });
    }

    /** Register caravans for animals already received by count on one DTE. */
    public function identify(IdentifyEntryOrderCaravansByAiRequest $request, int $id): JsonResponse
    {
        $dto = $request->toDto();

        return $this->write($request, AiWriteAction::ENTRY_IDENTIFY, 200, function () use ($request, $id, $dto): array {
            $current = ($this->useCases->get)($id, $this->companyId());

            if ($current !== null) {
                $dte = $current->findDte((int) $dto->dteId);

                if ($dte->getUncaravanedHeadCount() <= 0) {
                    throw EntryOrderDomainException::invalid(
                        "El {$dte->label()} no tiene cabezas recibidas pendientes de registrar.",
                        'NO_PENDING_HEADS',
                        'dte_id'
                    );
                }
            }

            return ($this->useCases->receive)(
                $id,
                $this->companyId(),
                $this->userId($request),
                $dto
            );
        }, function (array $result) use ($dto): array {
            /** @var EntryOrderEntity $order */
            $order = $result['order'];
            $dte = $order->findDte((int) $dto->dteId);
            $tags = array_values(array_map(fn (array $animal): string => (string) $animal['caravana'], $dto->animals));

            return AiWriteSubjects::entryOrder(
                $order,
                sprintf('%s · %s', $dte->label(), implode(', ', $tags)),
                [
                    'dte_number' => $dte->getDteNumber(),
                    'caravans' => $tags,
                    'warnings' => self::messages($result['warnings']),
                ]
            );
        });
    }

    /**
     * @param callable(): array{order: EntryOrderEntity, warnings: list<array{code: string, message: string}>} $write
     * @param callable(array): list<\App\Core\ValueObjects\AiWriteSubject> $subjectsOf
     */
    private function write(Request $request, AiWriteAction $action, int $status, callable $write, callable $subjectsOf): JsonResponse
    {
        try {
            // A dry run answers before the user says yes: the same use case and rules, nothing kept.
            if ($request->boolean('dry_run')) {
                return response()->json(['dry_run' => true, 'warnings' => $this->withoutSaving($write)['warnings']]);
            }

            $result = $this->journal->within($this->origins->resolve($request), $action, $write, $subjectsOf);
        } catch (EntryDteValidationException $e) {
            return response()->json([
                'status' => 'invalid',
                'message' => $e->getMessage(),
                'header_errors' => $e->getHeaderErrors(),
                'row_errors' => $e->getRowErrors(),
            ], 422);
        } catch (EntryOrderDomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->getErrorCode(),
                'field' => $e->getField(),
            ], $e->getErrorCode() === 'ENTRY_ORDER_NOT_FOUND' ? 404 : 422);
        }

        return response()->json([
            'order' => (new EntryOrderResource($result['order']))->resolve($request),
            'warnings' => $result['warnings'],
        ], $status);
    }

    /**
     * @param array{order: EntryOrderEntity, warnings: list<array{code: string, message: string}>} $result
     * @return list<\App\Core\ValueObjects\AiWriteSubject>
     */
    private function dteLoadedSubject(array $result, string $dteNumber, LoadDteDTO $dto): array
    {
        $order = $result['order'];

        return AiWriteSubjects::entryOrder(
            $order,
            sprintf('DTE %s · %d cab. · del %s', $dteNumber, $dto->headCount, AiWriteSubjects::dayOf((string) $dto->dteDate)),
            [
                'dte_number' => $dteNumber,
                'dte_date' => $dto->dteDate,
                'head_count' => $dto->headCount,
                'observations' => $dto->observations,
                'excess_reason' => $dto->excessReason,
                'warnings' => self::messages($result['warnings']),
            ]
        );
    }

    /**
     * Runs the write and throws it away: its validation errors and warnings are the real ones,
     * and nothing is kept (no trace either, since nothing was recorded).
     *
     * @param callable(): array{order: EntryOrderEntity, warnings: list<array{code: string, message: string}>} $write
     * @return array{order: EntryOrderEntity, warnings: list<array{code: string, message: string}>}
     */
    private function withoutSaving(callable $write): array
    {
        DB::beginTransaction();

        try {
            return $write();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param list<array{code: string, message: string}> $warnings
     * @return list<string>
     */
    private static function messages(array $warnings): array
    {
        return array_values(array_map(fn (array $w) => (string) $w['message'], $warnings));
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }

    private function userId(Request $request): ?int
    {
        return $request->user()?->id !== null ? (int) $request->user()->id : null;
    }
}
