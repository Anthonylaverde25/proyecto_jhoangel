<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\JoinableServices;
use App\Application\Services\PlaceBatchReader;
use App\Application\Services\PlannedOrderAbsorber;
use App\Application\Services\ServiceJoining;
use App\Application\Services\ServiceOrderPaddockFollower;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Entities\PaddockCoverEntity;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\ValueObjects\PaddockMoveService;
use App\Core\Services\PaddockMovePolicy;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * Reads what a move needs and asks the policy what it will do. Shared by the preview, the move and
 * the rotation, so the screen, the AI and the write see the same result.
 */
final class PaddockMovePlanner
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePolicy $policy,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
        private readonly PlannedOrderAbsorber $plannedOrders,
        private readonly ServiceJoining $joining,
        private readonly JoinableServices $services,
        private readonly PlaceBatchReader $placeBatches,
        private readonly PaddockOccupancyPolicy $occupancy,
        private readonly IPaddockCoverRepository $covers,
        private readonly IPaddockWaterloggingRepository $waterloggings,
    ) {
    }

    /**
     * @param list<int> $alsoArriving batches that enter the same paddock in the same operation (a rotation)
     * @param int|null $joinOrderId with several orders' bulls in the paddock, the one the batch joins
     */
    public function plan(int $batchId, ?int $paddockId, string $date, int $companyId, array $alsoArriving = [], ?int $joinOrderId = null): PaddockMovePreview
    {
        $batch = $this->paddocks->findBatch($batchId, $companyId)
            ?? throw PaddockException::on('batch_id', 'El lote no existe.');

        $target = null;
        $occupants = [];
        if ($paddockId !== null) {
            $target = $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $occupants = array_values(array_filter(
                $this->paddocks->batchesIn($paddockId, $companyId),
                fn (PaddockBatch $b) => $b->id !== $batchId,
            ));
            foreach ($alsoArriving as $otherId) {
                if ($otherId !== $batchId && ($other = $this->paddocks->findBatch($otherId, $companyId)) !== null) {
                    $occupants[] = $other;
                }
            }
        }

        $preview = $this->policy->preview(
            $batch,
            $this->paddocks->openStayOf($batchId, $companyId),
            $this->paddocks->lastStayOf($batchId, $companyId),
            $target,
            $occupants,
            $date,
            now()->toDateString(),
            $paddockId !== null ? $this->coverOn($paddockId, $date, $companyId) : null,
            $paddockId !== null ? $this->waterloggingOn($paddockId, $date, $companyId) : null,
        );

        $preview = $preview->withService($this->serviceOf($batchId, array_merge([$batchId], $alsoArriving), $paddockId, $date, $companyId));

        return $paddockId === null ? $preview : $this->joining($preview, $paddockId, array_merge([$batchId], $alsoArriving), $date, $companyId, $joinOrderId);
    }

    /** What the paddock was used for on the day of the move, which may be registered later. */
    private function coverOn(int $paddockId, string $date, int $companyId): ?PaddockCoverEntity
    {
        foreach ($this->covers->ofPaddock($paddockId, $companyId) as $cover) {
            if ($cover->standsOn($date)) {
                return $cover;
            }
        }

        return null;
    }

    /** The water the paddock had on the day of the move. */
    private function waterloggingOn(int $paddockId, string $date, int $companyId): ?PaddockWaterloggingEntity
    {
        foreach ($this->waterloggings->ofPaddock($paddockId, $companyId) as $waterlogging) {
            if ($waterlogging->standsOn($date)) {
                return $waterlogging;
            }
        }

        return null;
    }

    /**
     * Entering where another order's bulls are, the batch ends up with them (the same conditions
     * ServiceOrderPaddockFollower::join applies on write): the place review asks how. If it enters
     * the service, its planned order gives way (H1).
     * With several orders' bulls there (a juntada) and none of them arriving with the batch, the
     * user chooses which one it joins: until then the preview offers the options.
     *
     * @param list<int> $moving
     */
    private function joining(PaddockMovePreview $preview, int $paddockId, array $moving, string $date, int $companyId, ?int $joinOrderId): PaddockMovePreview
    {
        $batchId = $preview->batch->id;
        $here = $this->places->ordersInPaddock($paddockId, $companyId);
        $own = $preview->service?->orderId;
        if ($here === [] || ($own !== null && in_array($own, $here, true)) || $this->places->runningOrderServing($batchId, $companyId) !== null) {
            return $preview;
        }
        // Bulls arriving with this operation (a rotation of a served paddock): the batch goes with them.
        foreach ($moving as $otherId) {
            $serving = $this->places->runningOrderServing($otherId, $companyId);
            if ($serving !== null && !in_array($serving, $here, true) && array_diff(
                array_map(static fn (ServiceOrderBatchEntity $b): int => $b->batchId, $this->places->runningBatchesOf($serving, $companyId)),
                $moving
            ) === []) {
                return $preview;
            }
        }

        $open = $this->services->in($paddockId, $companyId);
        $arriving = $this->placeBatches->read([$batchId], [$batchId], $companyId)[0];
        if ($open === [] && ($this->occupancy->exposableFemales($arriving) !== [] || $arriving->waitsForFemales())) {
            foreach ($here as $hereId) {
                $lone = $this->orders->findById($hereId, $companyId);
                $endedOn = $lone?->getBullsLeftAlone()['ended_on'] ?? null;
                if ($lone !== null && $endedOn !== null) {
                    $bulls = [];
                    foreach ($lone->getMaleDetails() as $male) {
                        if (($male['status'] ?? 'ACTIVE') === 'ACTIVE') {
                            $bulls[] = ['id' => (int) $male['male_caravan_id'], 'tag' => (string) ($male['identification'] ?? $male['male_caravan_id'])];
                        }
                    }

                    return $preview->withLoneBulls(['order_id' => $hereId, 'code' => $lone->getCode(), 'ended_on' => $endedOn, 'bulls' => $bulls]);
                }
            }
        }
        if ($open === [] || ($this->occupancy->exposableFemales($arriving) === [] && !$arriving->waitsForFemales())) {
            return $preview; // nobody there for the bulls: it shares the paddock and joins nothing
        }
        $orderId = ServiceOrderPaddockFollower::orderToJoin(array_keys($open), [], $joinOrderId);
        if ($orderId === null && count($open) > 1) {
            $codes = array_map(static fn ($order): string => $order->getCode(), array_values($open));
            $options = array_map(fn ($order): array => $this->joinOption($order), array_values($open));

            return $preview->withJoin(
                ['order_id' => null, 'code' => null, 'options' => $options, 'planned_orders' => []],
                'Ahí están los toros de ' . implode(' y ', $codes) . ": elegí con cuál queda {$preview->batch->name}."
            );
        }
        $order = $orderId !== null ? ($open[$orderId] ?? null) : null;
        if ($order === null) {
            return $preview;
        }

        $plans = $this->plannedOrders->preview($batchId, $order, $moving, $date, $companyId);
        $warning = "Ahí están los toros de {$order->getCode()}.";
        $options = count($open) > 1
            ? array_map(fn ($o): array => $this->joinOption($o), array_values($open))
            : [];

        return $preview->withJoin(['order_id' => $orderId, 'code' => $order->getCode(), 'options' => $options, 'planned_orders' => $plans], $warning);
    }

    /**
     * A service the batch can join in a juntada, with the bulls it has there today: the batch meets
     * all of them, whichever order takes it to the tacto.
     *
     * @return array{order_id: int, code: string, bulls: list<string>}
     */
    private function joinOption(ServiceOrderEntity $order): array
    {
        $bulls = [];
        foreach ($order->getMaleDetails() as $male) {
            if (($male['status'] ?? 'ACTIVE') === 'ACTIVE') {
                $bulls[] = (string) ($male['identification'] ?? $male['male_caravan_id']);
            }
        }

        return ['order_id' => (int) $order->getId(), 'code' => $order->getCode(), 'bulls' => $bulls];
    }

    /**
     * The order serving the batch, if any, and whether its bulls go by default: the same rule the
     * write applies when nobody answers (every served batch moves).
     *
     * Bulls that would land where another order's bulls are get the juntada notice.
     *
     * @param list<int> $moving every batch moving in this operation
     */
    private function serviceOf(int $batchId, array $moving, ?int $paddockId, string $date, int $companyId): ?PaddockMoveService
    {
        $orderId = $this->places->runningOrderServing($batchId, $companyId);
        $order = $orderId !== null ? $this->orders->findById($orderId, $companyId) : null;
        if ($order === null) {
            return null;
        }

        $served = $this->places->runningBatchesOf($orderId, $companyId);
        $staying = array_filter($served, static fn (ServiceOrderBatchEntity $b) => !in_array($b->batchId, $moving, true));

        return new PaddockMoveService(
            $orderId,
            $order->getCode(),
            array_map(static fn (ServiceOrderBatchEntity $b) => ['id' => $b->batchId, 'name' => $b->batchName], $served),
            $staying === [],
            $paddockId !== null && $this->places->currentLocationOf($orderId, $companyId)?->paddockId !== $paddockId
                ? $this->joining->preview($orderId, $paddockId, $date, $companyId)
                : [],
            $this->places->currentLocationOf($orderId, $companyId)?->paddockId !== $paddockId
                ? $this->joining->separationPreview($orderId, $companyId, $date)
                : [],
        );
    }
}
