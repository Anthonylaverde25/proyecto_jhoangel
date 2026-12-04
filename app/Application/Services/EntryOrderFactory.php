<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\EntryOrders\StoreEntryOrderDTO;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Enums\BatchNameMode;
use App\Core\Enums\TransferOrderKind;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\ValueObjects\EntryTroop;

/**
 * Builds entry orders and confirms purchases. Shared by "Nueva orden de ingreso" (draft or
 * confirmed) and "Registrar ingreso" (confirmed and loaded with its DTE in the same transaction).
 * The animals go to the own batches the order declares; only what has no destination goes to a
 * transit batch, created when the purchase is confirmed if it was named, or by the first reception
 * that needs it, named after the order.
 *
 * Must run inside a transaction: the code and number are read with a lock, and confirming may
 * create the transit batch.
 */
final class EntryOrderFactory
{
    public function __construct(
        private readonly EntryOrderValidator $validator,
        private readonly EntryOrderCodeGenerator $codes,
        private readonly EntryOrderBatchNamer $namer,
        private readonly EntryOrderBatchFactory $batchFactory,
        private readonly EntryOrderDestinationValidator $destinationValidator,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @return array{order: EntryOrderEntity, warnings: list<array{code: string, message: string}>} not saved
     *
     * @throws EntryOrderDomainException
     */
    public function build(StoreEntryOrderDTO $dto, TransferOrderKind $kind, bool $confirm): array
    {
        $troop = $this->troopOf($dto);
        [$employeeId, $responsable] = $this->resolveAssignee($dto->employeeId, $dto->companyId, $troop->responsable);
        if ($employeeId !== null) {
            $troop = $troop->withResponsable($responsable);
        }
        $destinations = $dto->toDestinations();
        $this->destinationValidator->assertUsable($destinations->batchIds());
        $number = $this->codes->nextNumber($dto->companyId);

        $order = EntryOrderEntity::draft(
            companyId: $dto->companyId,
            code: $this->codes->nextCode($dto->companyId, new \DateTimeImmutable()),
            number: $number,
            kind: $kind,
            troop: $troop,
            batchName: $this->nameFor($dto, $troop, $number),
            batchNameMode: $dto->batchNameMode,
            requestedByUserId: $dto->userId,
            destinations: $destinations,
            employeeId: $employeeId
        );

        $warnings = $confirm ? $this->confirm($order) : $this->draftNameWarnings($order);

        return ['order' => $order, 'warnings' => $warnings];
    }

    /**
     * Resolves an optional staff assignee for the company and builds the text snapshot kept in
     * `responsable` for printed sheets and legacy readers.
     *
     * @return array{0: ?int, 1: ?string}
     *
     * @throws EntryOrderDomainException
     */
    public function resolveAssignee(?int $employeeId, int $companyId, ?string $fallbackResponsable): array
    {
        if ($employeeId === null) {
            return [null, $fallbackResponsable];
        }

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw EntryOrderDomainException::invalid(
                'El responsable no es un empleado de esta empresa.',
                'EMPLOYEE_NOT_FOUND',
                'employee_id'
            );
        }

        return [$employee->id, trim($employee->firstName . ' ' . $employee->lastName)];
    }

    /**
     * The troop of the form, checked against the catalogues.
     *
     * @throws EntryOrderDomainException
     */
    public function troopOf(StoreEntryOrderDTO $dto): EntryTroop
    {
        return $this->validator->assertValid($dto->toTroop(), $dto->companyId);
    }

    /**
     * The name of the transit batch the order will carry: composed from the auction in AUTO mode,
     * as written otherwise. Never demanded: without one, the batch is named after the order when a
     * reception creates it.
     *
     * @throws EntryOrderDomainException
     */
    public function nameFor(StoreEntryOrderDTO $dto, EntryTroop $troop, int $number): ?string
    {
        if ($dto->batchNameMode !== BatchNameMode::AUTO) {
            return $dto->batchName;
        }

        // Without an auction there is nothing to compose: the reception names it after the order.
        if ($troop->auctionNumber === null) {
            return null;
        }

        return EntryOrderBatchNamer::compose($troop->auctionNumber, $number);
    }

    /**
     * Draft → awaiting DTE: the destinations are checked again (a batch may have been closed since
     * the draft was saved). When some animal has none and the transit batch was named, it is created
     * empty; unnamed, the first reception that needs it creates it. Then the order is confirmed.
     *
     * @return list<array{code: string, message: string}>
     *
     * @throws EntryOrderDomainException
     */
    public function confirm(EntryOrderEntity $order): array
    {
        $order->assertReadyToConfirm();
        $this->destinationValidator->assertUsable($order->getDestinations()->batchIds());

        // Unnamed, where the animals go is decided at the reception: the batch waits for it.
        if (!$order->needsTransitBatch() || $order->getBatchName() === null) {
            $order->confirm(null);

            return [];
        }

        $warnings = $this->namer->check((string) $order->getBatchName(), $order->getTroop()->farmId);
        $order->confirm($this->batchFactory->create($order));

        return $warnings;
    }

    /**
     * The transit batch a confirmed order needs after a redistribution left animals without a
     * destination.
     *
     * @return list<array{code: string, message: string}>
     *
     * @throws EntryOrderDomainException
     */
    public function attachTransitBatchIfNeeded(EntryOrderEntity $order): array
    {
        return $order->lacksTransitBatch() ? $this->createTransitBatch($order) : [];
    }

    /**
     * The transit batch of a confirmed order, created now if it does not exist yet: named as the
     * purchase said, or after the order. Also when a reception sends animals there by its own choice.
     *
     * @return list<array{code: string, message: string}>
     *
     * @throws EntryOrderDomainException
     */
    public function createTransitBatch(EntryOrderEntity $order): array
    {
        if ($order->getBatchId() !== null) {
            return [];
        }

        $order->nameTransitBatchAfterOrder();
        $warnings = $this->namer->check((string) $order->getBatchName(), $order->getTroop()->farmId);
        $order->attachTransitBatch($this->batchFactory->create($order));

        return $warnings;
    }

    /**
     * A draft is not blocked by its name: it is checked for real when the purchase is confirmed.
     * Until then a clash is reported as advice. Without a transit batch to create, there is nothing
     * to check.
     *
     * @return list<array{code: string, message: string}>
     */
    public function draftNameWarnings(EntryOrderEntity $order): array
    {
        if ($order->getBatchName() === null || !$order->needsTransitBatch()) {
            return [];
        }

        try {
            return $this->namer->check($order->getBatchName(), $order->getTroop()->farmId);
        } catch (EntryOrderDomainException $e) {
            return [['code' => $e->getErrorCode(), 'message' => $e->getMessage() . ' Hay que cambiarlo antes de confirmar la compra.']];
        }
    }
}
