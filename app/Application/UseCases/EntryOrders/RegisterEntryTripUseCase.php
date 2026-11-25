<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Application\DTOs\EntryOrders\LoadDteDTO;
use App\Application\DTOs\EntryOrders\ReceiveDTO;
use App\Application\Services\EntryOrderDteService;
use App\Application\Services\EntryOrderReceptionService;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Exceptions\EntryDteValidationException;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEntryOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * "Registrar viaje": another truck of a purchase already on record came off at the chute. Like
 * "Registrar ingreso", it records what happened: its DTE — loaded now, or the one already loaded
 * whose head were in transit — and a caravan for every animal that came off, in one transaction.
 * Head of the DTE that did not come off are declared with why; nothing is left in transit.
 */
final class RegisterEntryTripUseCase
{
    public function __construct(
        private readonly EntryOrderDteService $dteService,
        private readonly EntryOrderReceptionService $receptionService,
        private readonly IEntryOrderRepository $repository
    ) {
    }

    /**
     * @param LoadDteDTO|null $newDte the DTE of this trip, when it is not loaded yet
     * @param ReceiveDTO $reception the animals: on `dteId` (already loaded) or on the new DTE's number
     * @return array{order: EntryOrderEntity, warnings: list<array{code: string, message: string, row?: int}>}
     *
     * @throws EntryOrderDomainException
     * @throws EntryDteValidationException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?LoadDteDTO $newDte, ReceiveDTO $reception): array
    {
        return DB::transaction(function () use ($id, $companyId, $userId, $newDte, $reception): array {
            $order = $this->repository->findById($id, $companyId) ?? throw EntryOrderDomainException::notFound();
            $loaded = $newDte !== null ? $this->dteService->load($order, $newDte, $userId) : ['metadata' => [], 'warnings' => []];

            $received = $this->receptionService->receive($order, $reception, $userId);
            $dte = $reception->dteId !== null
                ? $order->findDte($reception->dteId)
                : $order->findDteByNumber((string) $reception->dteNumber);
            if ($dte !== null) {
                EntryOrderReceptionService::assertNothingLeftInTransit($dte);
            }

            $saved = $this->repository->save(
                $order,
                $userId,
                $reception->reason ?? 'Viaje registrado con su DTE',
                [...$loaded['metadata'], ...$received['metadata']]
            );
            $this->receptionService->settleBatch($saved, $received['metadata']);

            return [
                'order' => $saved,
                'warnings' => [...$loaded['warnings'], ...$received['warnings']],
            ];
        });
    }
}
