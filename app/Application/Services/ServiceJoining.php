<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Two services that share a paddock (a juntada). Nothing is blocked and nothing merges: each order
 * keeps its batches and its bulls, and while they are together the females of both are exposed to
 * the bulls of both, which the sire candidates read from the orders' places. What is recorded here is
 * the notice: before confirming (preview) and as an incident on both orders (record). Heifers that end
 * up with bulls that were not chosen for them get their own warning. When they split up, each order
 * keeps its own bulls unless the user says some went with the other rodeo (separate).
 */
final class ServiceJoining
{
    public function __construct(
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /**
     * What happens if the bulls of the order arrive at the paddock today, one entry per order already there.
     *
     * @return list<array{order_id: int, code: string, message: string, heifer_warnings: list<string>}>
     */
    public function preview(int $orderId, int $paddockId, string $date, int $companyId): array
    {
        $arriving = $this->orders->findById($orderId, $companyId);
        if ($arriving === null) {
            return [];
        }

        $notices = [];
        foreach ($this->othersIn($paddockId, $orderId, $companyId) as $other) {
            $notices[] = [
                'order_id' => (int) $other->getId(),
                'code' => $other->getCode(),
                'message' => $this->message($arriving, $other, $paddockId, $date, $companyId),
                'heifer_warnings' => $this->heiferWarnings($arriving, $other, $companyId),
            ];
        }

        return $notices;
    }

    /** Call after the order's new location was opened: an incident on both orders per order already there. */
    public function record(int $orderId, ?int $paddockId, string $date, int $companyId, ?int $userId): void
    {
        if ($paddockId === null) {
            return;
        }
        $arriving = $this->orders->findById($orderId, $companyId);
        if ($arriving === null) {
            return;
        }

        foreach ($this->othersIn($paddockId, $orderId, $companyId) as $other) {
            $warnings = implode(' ', $this->heiferWarnings($arriving, $other, $companyId));
            $text = $this->message($arriving, $other, $paddockId, $date, $companyId) . ($warnings !== '' ? " {$warnings}" : '');
            foreach ([[$arriving, $other], [$other, $arriving]] as [$own, $partner]) {
                $this->incidents->raise(
                    $companyId,
                    (int) $own->getId(),
                    null,
                    ServiceOrderIncidentType::SERVICES_JOINED,
                    $text,
                    ['other_order_id' => (int) $partner->getId(), 'other_order_code' => $partner->getCode(), 'paddock_id' => $paddockId, 'date' => $date],
                    $userId,
                    $paddockId
                );
            }
        }
    }

    /**
     * The bulls of each side if the order leaves the paddock it shares now: its own go, the others'
     * stay. Empty when it shares nothing.
     *
     * @return list<array{order_id: int, code: string, own_bulls: list<array{id: int, tag: string}>, other_bulls: list<array{id: int, tag: string}>}>
     */
    public function separationPreview(int $orderId, int $companyId): array
    {
        $order = $this->orders->findById($orderId, $companyId);
        $paddockId = $this->places->currentLocationOf($orderId, $companyId)?->paddockId;
        if ($order === null || $paddockId === null) {
            return [];
        }

        $sides = [];
        foreach ($this->othersIn($paddockId, $orderId, $companyId) as $other) {
            $sides[] = [
                'order_id' => (int) $other->getId(),
                'code' => $other->getCode(),
                'own_bulls' => $this->activeBulls($order),
                'other_bulls' => $this->activeBulls($other),
            ];
        }

        return $sides;
    }

    /**
     * Call when the order's bulls leave the paddock they share, before its location closes. Without
     * an answer each order keeps its own bulls; with one, the bulls marked as going serve this order
     * from the day and the rest the order that stays. The juntada's incidents are settled with what
     * happened.
     *
     * @param list<int>|null $bullIdsGoing
     */
    public function separate(int $orderId, string $date, int $companyId, ?int $userId, ?array $bullIdsGoing): void
    {
        $sides = $this->separationPreview($orderId, $companyId);
        if ($sides === []) {
            if ($bullIdsGoing !== null) {
                throw PaddockException::on('bull_ids_going', 'Los toros de ese servicio no comparten potrero con otro: no hay toros para repartir.');
            }

            return;
        }
        $order = $this->orders->findById($orderId, $companyId);
        $day = date('d/m/Y', (int) strtotime($date));

        if ($bullIdsGoing !== null) {
            $known = array_merge(
                array_column($sides[0]['own_bulls'], 'id'),
                ...array_map(static fn (array $side): array => array_column($side['other_bulls'], 'id'), $sides)
            );
            if (array_diff($bullIdsGoing, $known) !== []) {
                throw PaddockException::on('bull_ids_going', 'Hay toros marcados que no están en esos servicios.');
            }
            // Own bulls that stay go to the order that stays (the first one, if there are several).
            foreach ($sides[0]['own_bulls'] as $bull) {
                if (!in_array($bull['id'], $bullIdsGoing, true)) {
                    $this->places->passBull($bull['id'], $orderId, $sides[0]['order_id'], $date, $companyId, "Quedó con {$sides[0]['code']} al separarse los servicios el {$day}.");
                }
            }
            foreach ($sides as $side) {
                foreach ($side['other_bulls'] as $bull) {
                    if (in_array($bull['id'], $bullIdsGoing, true)) {
                        $this->places->passBull($bull['id'], $side['order_id'], $orderId, $date, $companyId, "Se fue con {$order?->getCode()} al separarse los servicios el {$day}.");
                    }
                }
            }
        }

        $after = $this->orders->findById($orderId, $companyId);
        foreach ($sides as $side) {
            $partner = $this->orders->findById($side['order_id'], $companyId);
            $text = "Se separaron el {$day}: {$after?->getCode()} sale con " . $this->tagsOrNone($after)
                . "; {$side['code']} queda con " . $this->tagsOrNone($partner) . '.';
            foreach ([$orderId, $side['order_id']] as $id) {
                $incidentId = $this->incidents->openForOrder($id, ServiceOrderIncidentType::SERVICES_JOINED);
                if ($incidentId !== null) {
                    $this->incidents->resolve($incidentId, $text, $userId);
                }
            }
        }
    }

    /** @return list<array{id: int, tag: string}> */
    private function activeBulls(ServiceOrderEntity $order): array
    {
        $bulls = [];
        foreach ($order->getMaleDetails() as $male) {
            if (($male['status'] ?? 'ACTIVE') === 'ACTIVE') {
                $bulls[] = ['id' => (int) $male['male_caravan_id'], 'tag' => (string) ($male['identification'] ?? $male['male_caravan_id'])];
            }
        }

        return $bulls;
    }

    private function tagsOrNone(?ServiceOrderEntity $order): string
    {
        $tags = $order !== null ? $this->bullTags($order) : '';

        return $tags !== '' ? $tags : 'ningún toro';
    }

    /** @return list<ServiceOrderEntity> */
    private function othersIn(int $paddockId, int $orderId, int $companyId): array
    {
        $others = [];
        foreach ($this->places->ordersInPaddock($paddockId, $companyId) as $otherId) {
            if ($otherId !== $orderId && ($other = $this->orders->findById($otherId, $companyId)) !== null) {
                $others[] = $other;
            }
        }

        return $others;
    }

    private function message(ServiceOrderEntity $arriving, ServiceOrderEntity $other, int $paddockId, string $date, int $companyId): string
    {
        $paddock = $this->paddocks->findById($paddockId, $companyId)?->name ?? 'ese potrero';
        $day = date('d/m/Y', (int) strtotime($date));

        return "En {$paddock} están los toros de {$other->getCode()}. {$arriving->getCode()} y {$other->getCode()} quedan juntas desde el {$day}: "
            . 'cada orden sigue con sus lotes y sus toros, y mientras estén juntas las hembras de las dos quedan expuestas a los toros de ambas.';
    }

    /**
     * Heifers usually go with bulls chosen for them (light calves at birth): say so when they meet
     * the other order's bulls. One warning per side that has heifers.
     *
     * @return list<string>
     */
    private function heiferWarnings(ServiceOrderEntity $a, ServiceOrderEntity $b, int $companyId): array
    {
        $warnings = [];
        foreach ([[$a, $b], [$b, $a]] as [$own, $partner]) {
            $batches = $this->places->runningBatchesOf((int) $own->getId(), $companyId);
            $heifers = $this->places->heifersIn(array_map(static fn ($row): int => $row->batchId, $batches), $companyId);
            if ($heifers === []) {
                continue;
            }
            $names = [];
            foreach ($batches as $row) {
                if (isset($heifers[$row->batchId])) {
                    $names[] = $row->batchName ?? "#{$row->batchId}";
                }
            }
            $bulls = $this->bullTags($partner);
            $warnings[] = 'Las vaquillonas de ' . implode(', ', $names) . " ({$own->getCode()}) quedan con toros que no eran los suyos"
                . ($bulls !== '' ? ": {$bulls} de {$partner->getCode()}" : " (los de {$partner->getCode()})")
                . '. Revisá que sean aptos para vaquillonas.';
        }

        return $warnings;
    }

    private function bullTags(ServiceOrderEntity $order): string
    {
        $tags = [];
        foreach ($order->getMaleDetails() as $male) {
            if (($male['status'] ?? 'ACTIVE') === 'ACTIVE' && ($male['identification'] ?? null) !== null) {
                $tags[] = (string) $male['identification'];
            }
        }

        return implode(', ', $tags);
    }
}
