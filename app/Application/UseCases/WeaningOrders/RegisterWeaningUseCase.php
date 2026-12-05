<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\DTOs\Dest01\Dest01SubmissionDTO;
use App\Application\DTOs\WeaningOrders\EmitWeaningOrderDTO;
use App\Application\DTOs\WeaningOrders\WeaningFieldData;
use App\Application\Services\WeaningOrderFactory;
use App\Application\Services\WeaningOrderRosterBuilder;
use App\Application\Services\WeaningOrderSubmissionBuilder;
use App\Application\UseCases\WorkTemplates\ProcessDest01SubmissionUseCase;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Enums\TransferOrderCategoryMode;
use App\Core\Enums\TransferOrderKind;
use App\Core\Exceptions\Dest01ValidationException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IWeaningOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * "Registrar destete": the calves were already weaned and the system learns it afterwards. The
 * order is born executed, dated on the day the weaning happened.
 *
 * It is created issued and executed through the one path that weans, inside a single transaction:
 * if the weaning fails, the order never existed. A calf committed to another open order refuses it.
 * Calves that went to batches of two activities are two orders, registered together — all or none.
 */
final class RegisterWeaningUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly WeaningOrderFactory $factory,
        private readonly WeaningOrderSubmissionBuilder $submissions,
        private readonly ProcessDest01SubmissionUseCase $processDest01,
        private readonly WeaningOrderRosterBuilder $roster
    ) {
    }

    /**
     * @param array<int, WeaningFieldData> $fieldDataByCaravanId weight and notes per calf
     * @param array{type: string, detail: ?string}|null $weighingIncident a problem with the weighing, declared
     * @return array{order: WeaningOrderEntity, orders: list<WeaningOrderEntity>, warnings: list<array{code: string, message: string}>}
     *
     * @throws WeaningOrderDomainException
     * @throws Dest01ValidationException
     * @throws DomainException
     */
    public function __invoke(EmitWeaningOrderDTO $dto, array $fieldDataByCaravanId = [], ?array $weighingIncident = null): array
    {
        $this->assertResolved($dto);

        $parts = $this->roster->splitByActivity($dto);

        return DB::transaction(function () use ($dto, $parts, $fieldDataByCaravanId, $weighingIncident): array {
            $orders = [];
            $warnings = [];

            foreach ($parts as $part) {
                $order = $this->factory->create($part, TransferOrderKind::REGISTERED, 'Destete registrado después del hecho');

                $result = ($this->processDest01)($this->submissions->fromOrder(
                    $order,
                    $dto->weaningDate,
                    Dest01SubmissionDTO::ORIGIN_REGISTRATION,
                    $dto->requestedByUserId,
                    $fieldDataByCaravanId,
                    weighingIncident: $weighingIncident,
                    completedByEmployeeId: $dto->completedByEmployeeId
                ));

                $orders[] = $this->repository->findById((int) $order->getId(), $dto->companyId)
                    ?? throw WeaningOrderDomainException::notFound();
                $warnings = [...$warnings, ...array_values($result['warnings'] ?? [])];
            }

            return ['order' => $orders[0], 'orders' => $orders, 'warnings' => $warnings];
        });
    }

    /**
     * The chute already happened: there is no "decided later". Every calf has its weaning batch,
     * every batch to be created its management system, and the category is kept or declared.
     *
     * @throws WeaningOrderDomainException
     */
    private function assertResolved(EmitWeaningOrderDTO $dto): void
    {
        if ($dto->categoryMode === TransferOrderCategoryMode::AT_CHUTE) {
            throw WeaningOrderDomainException::domainError(
                'En un destete registrado la categoría ya se decidió: declarala por cría o indicá que no cambia.',
                'CATEGORY_MODE_NOT_ALLOWED'
            );
        }

        if ($dto->destinationMode === WeaningOrderEntity::MODE_PER_ANIMAL) {
            $unassigned = count(array_filter($dto->animals, fn (array $animal) => $animal['destination_key'] === null));

            if ($unassigned > 0) {
                throw WeaningOrderDomainException::domainError(
                    "{$unassigned} cría(s) sin lote de destete: en un destete registrado cada cría dice adónde fue.",
                    'DESTINATION_MISSING'
                );
            }

            // A registered weaning is what happened: a batch no calf went to did not happen, and a new
            // one would be created empty. The operator removes it; it is never dropped silently.
            $usedKeys = array_flip(array_map(fn (array $animal) => (string) $animal['destination_key'], $dto->animals));
            $unused = array_values(array_filter($dto->destinations, fn (array $destination) => !isset($usedKeys[(string) $destination['key']])));

            if ($unused !== []) {
                $names = implode(', ', array_map(fn (array $d) => "'".$this->roster->destinationName($d)."'", $unused));

                throw WeaningOrderDomainException::domainError(
                    count($unused) === 1
                        ? "El destino {$names} no recibe ninguna cría: quitalo de los destinos o asignale crías."
                        : "Los destinos {$names} no reciben ninguna cría: quitalos de los destinos o asignales crías.",
                    'UNUSED_DESTINATION'
                );
            }
        }

        foreach ($dto->destinations as $destination) {
            if (!($destination['stays_in_place'] ?? false) && $destination['target_batch_id'] === null && $destination['is_confined'] === null) {
                $name = $destination['new_batch_name'] ?? $destination['label'];

                throw WeaningOrderDomainException::domainError(
                    "Al lote de destete nuevo '{$name}' le falta el sistema de manejo.",
                    'NEW_BATCH_INCOMPLETE'
                );
            }
        }
    }
}
