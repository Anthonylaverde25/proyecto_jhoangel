<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Application\DTOs\EntryOrders\LoadDteDTO;
use App\Application\DTOs\EntryOrders\ReceiveDTO;
use App\Application\DTOs\EntryOrders\StoreEntryOrderDTO;
use App\Application\Services\EntryOrderDteService;
use App\Application\Services\EntryOrderFactory;
use App\Application\Services\EntryOrderReceptionService;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Enums\TransferOrderKind;
use App\Core\Exceptions\EntryDteValidationException;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEntryOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * "Registrar ingreso": what already happened at the chute. The order, its batch, the DTE with the
 * head it declares and a caravan for every animal that came off the truck are created in one
 * transaction: if any row fails, nothing exists. Nothing is left in transit: head of the DTE that
 * did not come off are declared with why (an incident), more than declared raise one too. If the
 * DTE covers fewer head than were bought, the rest come in another trip ("Registrar viaje") and the
 * order stays AWAITING_DTE, unless a closing reason closes it incomplete right away.
 */
final class RegisterEntryUseCase
{
    public function __construct(
        private readonly EntryOrderFactory $factory,
        private readonly EntryOrderDteService $dteService,
        private readonly EntryOrderReceptionService $receptionService,
        private readonly IEntryOrderRepository $repository
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $animals the animals received, one per caravan
     * @param int $missingHeadCount head of the DTE that did not come off the truck, with `$missingReason`
     * @return array{order: EntryOrderEntity, warnings: list<array{code: string, message: string, row?: int}>}
     *
     * @throws EntryOrderDomainException
     * @throws EntryDteValidationException
     */
    public function __invoke(
        StoreEntryOrderDTO $dto,
        LoadDteDTO $dte,
        string $enteredAt,
        array $animals,
        ?string $closeIncompleteReason = null,
        int $missingHeadCount = 0,
        ?string $missingReason = null
    ): array {
        return DB::transaction(function () use ($dto, $dte, $enteredAt, $animals, $closeIncompleteReason, $missingHeadCount, $missingReason): array {
            $built = $this->factory->build($dto, TransferOrderKind::REGISTERED, true);
            $order = $built['order'];
            $loaded = $this->dteService->load($order, $dte, $dto->userId);

            $received = $this->receptionService->receive(
                $order,
                ReceiveDTO::wholeDte($dte->dteNumber, $enteredAt, $animals, $missingHeadCount, $missingReason),
                $dto->userId
            );
            $loadedDte = $dte->dteNumber !== null ? $order->findDteByNumber($dte->dteNumber) : null;
            if ($loadedDte !== null) {
                EntryOrderReceptionService::assertNothingLeftInTransit($loadedDte);
            }

            $reason = trim((string) $closeIncompleteReason);

            if ($reason !== '' && $order->getStatus()->acceptsReception()) {
                $order->closeIncomplete($reason, $dto->userId);
            }

            $saved = $this->repository->save(
                $order,
                $dto->userId,
                $order->getClosingReason() ?? ($dte->dteNumber !== null ? 'Ingreso registrado con su DTE' : 'Ingreso registrado sin DTE'),
                [...$loaded['metadata'], 'received_at' => $enteredAt, 'received' => $received['metadata']['received']]
            );
            $this->receptionService->settleBatch($saved, $received['metadata']);

            return [
                'order' => $saved,
                'warnings' => [...$built['warnings'], ...$loaded['warnings'], ...$received['warnings']],
            ];
        });
    }
}
