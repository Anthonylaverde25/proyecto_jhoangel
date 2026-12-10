<?php

declare(strict_types=1);

namespace App\Application\UseCases\WorkTemplates;

use App\Application\DTOs\Lser01\Lser01SubmissionDTO;
use App\Application\Services\Lser01\Lser01SheetChecker;
use App\Application\UseCases\ServiceOrders\StartPlannedServiceOrderUseCase;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\Lser01ValidationException;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;

/**
 * LSER-01 (Potreros 2.8): the sheet of a planned natural service. It is printed from the order with
 * its served batches, the planned paddock and the bulls; at the chute the operator crosses out and
 * adds. Scanning it starts that order, through the same path as «Iniciar» on screen.
 *
 * Rows are crossed against the order's batches: a female in no batch of the order, or a line with
 * a batch the order does not serve, blocks the sheet; a female of a served batch missing from the
 * sheet is only a warning (natural service exposes her anyway).
 *
 * All or nothing: every blocking problem is reported together and nothing is persisted until the
 * sheet is clean.
 */
final class ProcessLser01SubmissionUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IBatchRepository $batches,
        private readonly ICaravanRepository $caravans,
        private readonly Lser01SheetChecker $checker,
        private readonly StartPlannedServiceOrderUseCase $startPlanned,
    ) {
    }

    /**
     * @return array{
     *     order: ServiceOrderEntity,
     *     batch_names: list<string>,
     *     females_count: int,
     *     warnings: list<array{code: string, caravana: string, message: string}>
     * }
     *
     * @throws Lser01ValidationException
     */
    public function __invoke(Lser01SubmissionDTO $dto): array
    {
        $order = $this->orders->findById($dto->serviceOrderId, $dto->companyId);
        $orderError = $this->orderError($order, $dto->serviceOrderId);
        if ($orderError !== null) {
            throw new Lser01ValidationException([$orderError], []);
        }

        $batchNames = $this->batchNames($dto->serviceOrderId);
        [$bullIds, $headerErrors] = $this->checker->bulls($dto->bullTags, $dto->companyId);
        if ($dto->bullTags === []) {
            $headerErrors[] = ['field' => 'toros', 'code' => 'NO_BULLS', 'message' => 'La planilla no tiene toros: anotá las caravanas de los que salieron.'];
        }
        [$listedIds, $rowErrors, $mismatches] = $this->checker->rows($dto->rows, $batchNames, $dto->companyId);
        if ($listedIds === [] && $rowErrors === []) {
            $headerErrors[] = ['field' => 'rows', 'code' => 'NO_FEMALES', 'message' => 'La planilla no tiene vientres cargados.'];
        }

        if ($headerErrors !== [] || $rowErrors !== []) {
            throw new Lser01ValidationException($headerErrors, $rowErrors);
        }

        $unlisted = $this->unlistedWarnings(array_keys($batchNames), $listedIds);
        [$excluded, $accepted] = $this->excludedWarnings($batchNames);

        try {
            $result = ($this->startPlanned)(
                $dto->serviceOrderId,
                $dto->companyId,
                $dto->userId,
                $dto->startDate,
                $dto->paddockId !== null ? ServicePlaceChoice::paddock($dto->paddockId) : null,
                $this->sameBulls($bullIds, $order) ? null : $bullIds,
                // The sheet records a service already in the field and its excluded females were
                // shown as warnings before confirming: they stay exposed, with an incident (P12).
                $accepted,
            );
        } catch (ServicePlaceException $e) {
            // Another batch, fertile males or a quarantine in the paddock need a decision on screen.
            throw new Lser01ValidationException(array_map(
                static fn (array $messages): array => ['field' => 'place', 'code' => 'PLACE_NEEDS_DECISION', 'message' => $messages[0] ?? $e->getMessage()],
                array_values($e->getErrors())
            ), []);
        }

        $notices = array_map(
            static fn (string $message): array => ['code' => 'START_NOTICE', 'caravana' => '', 'message' => $message],
            $result['warnings']
        );

        return [
            'order' => $result['order'],
            'batch_names' => array_values($batchNames),
            'females_count' => count($result['order']->getFemaleCaravanIds()),
            'warnings' => array_merge($mismatches, $unlisted, $excluded, $notices),
        ];
    }

    /** @return array{field: string, code: string, message: string}|null */
    private function orderError(?ServiceOrderEntity $order, int $orderId): ?array
    {
        if ($order === null) {
            return ['field' => 'service_order_id', 'code' => 'ORDER_NOT_FOUND', 'message' => "No existe la orden de servicio con ID {$orderId}."];
        }
        if ($order->getStatus() !== ServiceOrderStatus::PLANNED) {
            return ['field' => 'service_order_id', 'code' => 'ORDER_NOT_PLANNED', 'message' => "La orden {$order->getCode()} no está planificada: la planilla sólo inicia órdenes planificadas."];
        }
        if (!$order->getServiceMethod()->needsBulls()) {
            return ['field' => 'service_order_id', 'code' => 'ORDER_NOT_NATURAL', 'message' => "La orden {$order->getCode()} es de inseminación: la LSER-01 es para monta natural."];
        }

        return null;
    }

    /** @return array<int, string> the order's batches by id, in the order they were planned */
    private function batchNames(int $orderId): array
    {
        $names = [];
        foreach ($this->orders->servedBatchIdsOf($orderId) as $batchId) {
            $names[$batchId] = $this->batches->findById($batchId)?->getName() ?? "Lote #{$batchId}";
        }

        return $names;
    }

    /** @param list<int> $bullIds */
    private function sameBulls(array $bullIds, ServiceOrderEntity $order): bool
    {
        $planned = array_map('intval', $order->getMaleCaravanIds());
        sort($planned);
        sort($bullIds);

        return $planned === $bullIds;
    }

    /**
     * @param list<int> $batchIds
     * @param list<int> $listedIds
     * @return list<array{code: string, caravana: string, message: string}>
     */
    private function unlistedWarnings(array $batchIds, array $listedIds): array
    {
        $warnings = [];
        foreach ($batchIds as $batchId) {
            foreach ($this->caravans->findServiceableFemaleIdsInBatch($batchId) as $femaleId) {
                if (!in_array($femaleId, $listedIds, true)) {
                    $tag = $this->tag($femaleId);
                    $warnings[] = [
                        'code' => 'IN_BATCH_NOT_LISTED',
                        'caravana' => $tag,
                        'message' => "La hembra '{$tag}' está en un lote de la orden pero no figura en la planilla: queda igualmente en servicio.",
                    ];
                }
            }
        }

        return $warnings;
    }

    /**
     * Females excluded from breeding still in a served batch: natural service exposes them. Each
     * batch with some is accepted as exposed (P12), as the operator confirmed the sheet seeing them.
     *
     * @param array<int, string> $batchNames
     * @return array{0: list<array{code: string, caravana: string, message: string}>, 1: list<PlaceDecision>}
     */
    private function excludedWarnings(array $batchNames): array
    {
        $warnings = [];
        $accepted = [];
        foreach ($batchNames as $batchId => $name) {
            $excluded = $this->caravans->findBreedingExcludedFemaleIdsInBatch($batchId);
            foreach ($excluded as $femaleId) {
                $tag = $this->tag($femaleId);
                $warnings[] = [
                    'code' => 'BREEDING_EXCLUDED_EXPOSED',
                    'caravana' => $tag,
                    'message' => "La hembra '{$tag}' está excluida de reproducción pero sigue en {$name}: queda expuesta a los toros. Apartala si no debe servirse.",
                ];
            }
            if ($excluded !== []) {
                $accepted[] = new PlaceDecision("unfit:{$batchId}", PlaceGroup::ACCEPT, reason: 'Anotada en la planilla LSER-01.');
            }
        }

        return [$warnings, $accepted];
    }

    private function tag(int $caravanId): string
    {
        return $this->caravans->findById($caravanId)?->getIdentification()->getValue() ?? "#{$caravanId}";
    }
}
