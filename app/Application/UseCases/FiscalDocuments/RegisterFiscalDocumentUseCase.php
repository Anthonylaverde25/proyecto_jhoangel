<?php

declare(strict_types=1);

namespace App\Application\UseCases\FiscalDocuments;

use App\Application\DTOs\Stock\FiscalDocumentDTO;
use App\Application\Services\Stock\FiscalDocumentBuilder;
use App\Application\Services\Stock\PriceCreditPlanner;
use App\Application\Services\Stock\StockLedger;
use App\Application\Services\Stock\ValuationEntry;
use App\Core\Entities\FiscalDocumentEntity;
use App\Core\Entities\FiscalDocumentLineEntity;
use App\Core\Entities\ItemDocumentEntity;
use App\Core\Entities\ItemDocumentLineEntity;
use App\Core\Enums\CreditEffect;
use App\Core\Enums\FiscalDocumentKind;
use App\Core\Enums\ItemDocumentType;
use App\Core\Interfaces\IFiscalDiscrepancyRepository;
use App\Core\Interfaces\IFiscalDocumentRepository;
use App\Core\Interfaces\IItemDocumentRepository;
use App\Core\Interfaces\IUnvaluedLotRepository;
use App\Core\Interfaces\IWarehouseRepository;
use App\Core\Services\DeliveryNoteInvoiceComparator;
use Illuminate\Support\Facades\DB;

/**
 * Registers an invoice, credit note, ticket or delivery note (plan 5.3). In the same transaction, its
 * stock-tracked lines become one purchase receipt (invoice, ticket), one return (credit note) or one
 * delivery receipt (delivery note); services and non-stock articles stay on the document, charged to
 * their batch (DS14). A credit note returns only the lines that say so: a "price only" line moves nothing
 * and lowers the average cost where the credited invoice entered (delivery J, H2). An invoice
 * converted from delivery notes moves no quantities (DC1): it values
 * what arrived unpriced and records every difference with the notes (delivery C, part 5 §5.4). What a
 * provider document moves always goes to the company's default warehouse: the paper names none (DD5).
 */
final class RegisterFiscalDocumentUseCase
{
    public function __construct(
        private readonly IFiscalDocumentRepository $documents,
        private readonly IWarehouseRepository $warehouses,
        private readonly FiscalDocumentBuilder $builder,
        private readonly StockLedger $ledger,
        private readonly IUnvaluedLotRepository $lots,
        private readonly DeliveryNoteInvoiceComparator $comparator,
        private readonly IFiscalDiscrepancyRepository $discrepancies,
        private readonly IItemDocumentRepository $operations,
        private readonly PriceCreditPlanner $priceCredits,
    ) {
    }

    public function __invoke(FiscalDocumentDTO $dto, int $companyId): FiscalRegistration
    {
        $existing = $this->documents->findByIdempotencyKey($dto->idempotencyKey, $companyId);
        if ($existing !== null) {
            return new FiscalRegistration($existing, [], false);
        }

        return DB::transaction(function () use ($dto, $companyId) {
            $built = $this->builder->build($dto, $companyId, now()->toDateString());
            $saved = $this->documents->create($built);

            $incidents = [];
            $noteIds = $built->getDeliveryNoteIds();
            if ($noteIds !== []) {
                $this->documents->markInvoiced($noteIds, (int) $saved->getId(), $companyId);
                $incidents = $this->convert($saved, $noteIds, $companyId, $dto->createdBy);
            } elseif ($saved->getType()->kind === FiscalDocumentKind::CREDIT_NOTE) {
                $incidents = $this->credit($saved, $companyId, $dto->createdBy);
            } else {
                $operation = $saved->getType()->kind->stockOperation();
                $stocked = $saved->stockedLines();
                if ($operation !== null && $stocked !== []) {
                    $draft = $this->operation($saved, $operation, $stocked, $companyId, $dto->createdBy);
                    $result = $operation === ItemDocumentType::RETURN_TO_PROVIDER
                        ? $this->ledger->issue($draft, $dto->createdBy)
                        : $this->ledger->receive($draft, $dto->createdBy);
                    $incidents = $result->incidents;
                }
            }

            return new FiscalRegistration($this->documents->findById((int) $saved->getId(), $companyId) ?? $saved, $incidents, true);
        });
    }

    /**
     * Values the lots of the unvalued notes and the non-recoverable taxes of the valued ones (Q3), and
     * records the differences (DC7). Returns the stock notices of the valuation.
     *
     * @param list<int> $noteIds
     * @return list<\App\Core\Entities\StockIncidentEntity>
     */
    private function convert(FiscalDocumentEntity $invoice, array $noteIds, int $companyId, ?int $userId): array
    {
        $notes = [];
        $origins = [];
        foreach ($this->documents->lockDeliveryNotes($noteIds, $companyId) as $note) {
            $notes[] = $note;
            foreach ($note->getLines() as $line) {
                $origins[(int) $line->id] = $note;
            }
        }
        $lots = $this->lots->lockByDeliveryNoteLines(array_keys($origins), $companyId);

        // Each lot is valued where it entered, and each tax where its note entered (delivery D, H1): one
        // VALUATION per warehouse, in warehouse order.
        $byWarehouse = [];
        $receiptWarehouses = [];
        foreach ($invoice->getLines() as $line) {
            $note = $line->deliveryNoteLineId === null ? null : ($origins[$line->deliveryNoteLineId] ?? null);
            if ($note === null) {
                continue;
            }
            $lot = $lots[$line->deliveryNoteLineId] ?? null;
            if ($note->isValued() === false && $lot !== null && $lot->isPending()) {
                $byWarehouse[$lot->getWarehouseId()][] = new ValuationEntry($line, $lot);
            } elseif ($note->isValued() === true && bccomp($line->nonRecoverableTaxAmount, '0', 4) > 0) {
                $noteId = (int) $note->getId();
                $warehouseId = $receiptWarehouses[$noteId] ??= $this->operations->receiptWarehouseOf($noteId, $companyId)
                    ?? $this->warehouses->ensureDefault($companyId)->id;
                $byWarehouse[$warehouseId][] = new ValuationEntry($line, taxAmount: $line->nonRecoverableTaxAmount);
            }
        }
        ksort($byWarehouse);

        $incidents = [];
        foreach ($byWarehouse as $warehouseId => $entries) {
            $result = $this->ledger->valuate(
                $companyId,
                $warehouseId,
                (int) $invoice->getId(),
                $invoice->getIssuedAt() . ' 00:00:00',
                $entries,
                $userId,
            );
            array_push($incidents, ...($result?->incidents ?? []));
        }

        $this->discrepancies->createMany($this->comparator->compare($invoice, $notes, $userId));

        return $incidents;
    }

    /**
     * H2: the RETURN lines leave the default warehouse at the average, as any return; the PRICE lines
     * lower the cost in the warehouse each item entered through the credited invoices (the default one
     * when none says), one PRICE_CREDIT per warehouse, by the part of those purchases still there
     * (PriceCreditPlanner). The rest belongs to what already left and is only reported.
     *
     * @return list<\App\Core\Entities\StockIncidentEntity>
     */
    private function credit(FiscalDocumentEntity $note, int $companyId, ?int $userId): array
    {
        $returns = [];
        $prices = [];
        foreach ($note->stockedLines() as $line) {
            if ($line->creditEffect === CreditEffect::PRICE) {
                $prices[] = $line;
            } else {
                $returns[] = $line;
            }
        }

        $incidents = [];
        if ($returns !== []) {
            $draft = $this->operation($note, ItemDocumentType::RETURN_TO_PROVIDER, $returns, $companyId, $userId);
            array_push($incidents, ...$this->ledger->issue($draft, $userId)->incidents);
        }
        if ($prices === []) {
            return $incidents;
        }

        foreach ($this->priceCredits->plan($note->getCreditedInvoiceIds(), $prices, $companyId) as $warehouseId => $planned) {
            $result = $this->ledger->creditPrice(
                $companyId, $warehouseId, (int) $note->getId(), $note->getIssuedAt() . ' 00:00:00', $planned['lines'], $userId, $planned['shares'],
            );
            array_push($incidents, ...($result?->incidents ?? []));
        }

        return $incidents;
    }

    /** @param list<FiscalDocumentLineEntity> $stocked */
    private function operation(FiscalDocumentEntity $document, ItemDocumentType $type, array $stocked, int $companyId, ?int $userId): ItemDocumentEntity
    {
        // A receipt enters at the line's cost (none on an unvalued delivery note); a return leaves at the average.
        $entersAtCost = $type !== ItemDocumentType::RETURN_TO_PROVIDER;
        $lines = [];
        foreach ($stocked as $index => $line) {
            $lines[] = new ItemDocumentLineEntity(
                $index + 1,
                $line->itemId,
                $line->inputQuantity,
                $line->inputUnitId,
                $line->inputPresentationId,
                $line->quantity,
                unitCost: $entersAtCost ? $line->unitCost : null,
                totalCost: $entersAtCost ? $line->costAmount : null,
                fiscalDocumentLineId: $line->id,
            );
        }

        return new ItemDocumentEntity(
            null,
            $companyId,
            null,
            $type,
            $this->warehouses->ensureDefault($companyId)->id,
            $document->getIssuedAt() . ' 00:00:00',
            $lines,
            fiscalDocumentId: $document->getId(),
            createdBy: $userId,
        );
    }
}
