<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\FemalesAfterService;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Enums\ServiceOrderStatus;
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
            foreach ([[$arriving, $other, true], [$other, $arriving, false]] as [$own, $partner, $moved]) {
                $text = $this->incidentText($own, $partner, $moved, $paddockId, $date, $companyId) . ($warnings !== '' ? " {$warnings}" : '');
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
     * With $date, same_day says the juntada began that very day: splitting it up asks whether they
     * were together at all.
     *
     * @return list<array{order_id: int, code: string, own_bulls: list<array{id: int, tag: string}>, other_bulls: list<array{id: int, tag: string}>, joined_on: ?string, same_day: bool}>
     */
    public function separationPreview(int $orderId, int $companyId, ?string $date = null): array
    {
        $order = $this->orders->findById($orderId, $companyId);
        $paddockId = $this->places->currentLocationOf($orderId, $companyId)?->paddockId;
        if ($order === null || $paddockId === null) {
            return [];
        }

        $sides = [];
        foreach ($this->othersIn($paddockId, $orderId, $companyId) as $other) {
            $joinedOn = $this->joinedOn($orderId, (int) $other->getId(), $companyId);
            $sides[] = [
                'order_id' => (int) $other->getId(),
                'code' => $other->getCode(),
                'own_bulls' => $this->activeBulls($order),
                'other_bulls' => $this->activeBulls($other),
                'joined_on' => $joinedOn,
                'same_day' => $date !== null && $joinedOn !== null && $joinedOn === substr($date, 0, 10),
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
     * A juntada that splits up the day it began asks first whether they were together at all
     * ($sameDayTogether): yes, for some hours, makes the other order's bulls candidates for that day;
     * no, a loading mistake, leaves the juntada out of the sire candidates. Never assumed.
     *
     * @param list<int>|null $bullIdsGoing
     */
    public function separate(int $orderId, string $date, int $companyId, ?int $userId, ?array $bullIdsGoing, ?bool $sameDayTogether = null): void
    {
        $sides = $this->separationPreview($orderId, $companyId, $date);
        if ($sides === []) {
            if ($bullIdsGoing !== null) {
                throw PaddockException::on('bull_ids_going', 'Los toros de ese servicio no comparten potrero con otro: no hay toros para repartir.');
            }

            return;
        }
        $order = $this->orders->findById($orderId, $companyId);
        $day = date('d/m/Y', (int) strtotime($date));

        $sameDay = array_values(array_filter($sides, static fn (array $side): bool => $side['same_day']));
        if ($sameDay !== [] && $sameDayTogether === null) {
            $codes = implode(' y ', [$order?->getCode() ?? "#{$orderId}", ...array_column($sameDay, 'code')]);
            throw PaddockException::on('same_day_together', "{$codes} se juntaron y se separan el mismo día, {$day}. ¿Llegaron a estar juntos?");
        }
        // A loading mistake: they were never together, so no bull changes rodeo.
        if ($sameDayTogether === false && count($sameDay) === count($sides)) {
            $bullIdsGoing = null;
        }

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
            $note = [];
            if ($side['same_day'] && $sameDayTogether === true) {
                $text = "Se juntaron y se separaron el mismo día ({$day}): estuvieron juntos unas horas, así que los toros de las dos órdenes cuentan como posibles padres ese día. " . $text;
                $note = ['same_day_together' => true];
            } elseif ($side['same_day'] && $sameDayTogether === false) {
                $text = "Error de carga: se juntaron y se separaron el {$day} sin llegar a estar juntos. La juntada no cuenta para los posibles padres.";
                $note = ['load_error' => true];
            }
            foreach ([[$orderId, $side['order_id']], [$side['order_id'], $orderId]] as [$id, $partnerId]) {
                $incidentId = $this->incidents->openForOrder($id, ServiceOrderIncidentType::SERVICES_JOINED, $partnerId);
                if ($incidentId !== null) {
                    if ($note !== []) {
                        $this->incidents->annotate($incidentId, $note);
                    }
                    $this->incidents->resolve($incidentId, $text, $userId);
                }
            }
        }
    }

    /** The day the juntada between the two orders began, from its open incident. */
    private function joinedOn(int $orderId, int $otherOrderId, int $companyId): ?string
    {
        $incidentId = $this->incidents->openForOrder($orderId, ServiceOrderIncidentType::SERVICES_JOINED, $otherOrderId);
        $date = $incidentId !== null ? ($this->incidents->find($incidentId, $companyId)['metadata']['date'] ?? null) : null;

        return is_string($date) && $date !== '' ? substr($date, 0, 10) : null;
    }

    /**
     * The order lost its last bull while it shares a paddock: its service goes on with the other
     * order's bulls. Null when it shares nothing.
     */
    public function withoutOwnBullsNotice(int $orderId, int $companyId): ?string
    {
        $sides = $this->separationPreview($orderId, $companyId);
        $paddockId = $this->places->currentLocationOf($orderId, $companyId)?->paddockId;
        if ($sides === [] || $paddockId === null) {
            return null;
        }
        $order = $this->orders->findById($orderId, $companyId);
        $paddock = $this->paddocks->findById($paddockId, $companyId)?->name ?? 'el potrero';
        $with = implode(' y ', array_map(static function (array $side): string {
            $tags = implode(', ', array_column($side['other_bulls'], 'tag'));

            return ($tags !== '' ? "{$tags} de " : 'los toros de ') . $side['code'];
        }, $sides));

        return "{$order?->getCode()} quedó sin toros propios: sus vacas siguen en {$paddock} con {$with}, que cuentan como padres posibles. "
            . 'El servicio sigue; podés sumarle un toro o terminarlo.';
    }

    /**
     * What ending the order's service means where it shares a paddock: the paddock, the other orders
     * there with their bulls, and the order's batches still in it. A choice about those females is
     * needed only when there are both (requires_choice).
     *
     * @return array{paddock: array{id: int, name: ?string}|null, sides: list<array{order_id: int, code: string, own_bulls: list<array{id: int, tag: string}>, other_bulls: list<array{id: int, tag: string}>}>, batches: list<array{id: int, name: string}>, requires_choice: bool}
     */
    public function endPreview(int $orderId, int $companyId): array
    {
        $paddockId = $this->places->currentLocationOf($orderId, $companyId)?->paddockId;
        $sides = $this->separationPreview($orderId, $companyId);
        if ($paddockId === null || $sides === []) {
            return ['paddock' => null, 'sides' => [], 'batches' => [], 'requires_choice' => false];
        }

        $names = [];
        foreach ($this->places->runningBatchesOf($orderId, $companyId) as $row) {
            $names[$row->batchId] = $row->batchName ?? "#{$row->batchId}";
        }
        $batches = [];
        foreach ($this->places->batchesStillIn(array_keys($names), $paddockId, $companyId) as $batchId) {
            $batches[] = ['id' => $batchId, 'name' => $names[$batchId]];
        }

        return [
            'paddock' => ['id' => $paddockId, 'name' => $this->paddocks->findById($paddockId, $companyId)?->name],
            'sides' => $sides,
            'batches' => $batches,
            'requires_choice' => $batches !== [],
        ];
    }

    /**
     * Call after the order's torada was withdrawn while it shared a paddock, with the endPreview taken
     * before the withdrawal. MOVE_OUT: its batches left that day (the caller moved them). STAY_WITH_BULLS:
     * they remain with the other order's bulls, who stay possible sires for their females until they
     * part (EloquentServiceOrderPlaceRepository reads that from the incident raised here on both
     * orders). The juntada's incidents are settled with what happened.
     *
     * @param array{paddock: array{id: int, name: ?string}|null, sides: list<array<string, mixed>>, batches: list<array{id: int, name: string}>, requires_choice: bool} $before
     */
    public function settleEnd(int $orderId, array $before, string $date, ?FemalesAfterService $choice, ?string $toPaddockName, int $companyId, ?int $userId): void
    {
        if ($before['sides'] === [] || $before['paddock'] === null) {
            return;
        }
        $order = $this->orders->findById($orderId, $companyId);
        $code = $order?->getCode() ?? "#{$orderId}";
        $paddock = $before['paddock']['name'] ?? 'el potrero';
        $paddockId = $before['paddock']['id'];
        $day = date('d/m/Y', (int) strtotime($date));
        $batchNames = implode(', ', array_column($before['batches'], 'name'));

        foreach ($before['sides'] as $side) {
            $partner = $this->orders->findById((int) $side['order_id'], $companyId);
            $bulls = $partner !== null ? $this->tagsOrNone($partner) : 'sus toros';
            $females = match (true) {
                $before['batches'] === [] => 'sus lotes ya no estaban en el potrero',
                $choice === FemalesAfterService::STAY_WITH_BULLS => "{$batchNames} siguen en {$paddock} con {$bulls} de {$side['code']}",
                default => "{$batchNames} pasaron a " . ($toPaddockName ?? 'otro potrero'),
            };
            $text = "{$code} terminó su servicio el {$day}: {$females}.";

            foreach ([[$orderId, (int) $side['order_id']], [(int) $side['order_id'], $orderId]] as [$id, $partnerId]) {
                $incidentId = $this->incidents->openForOrder($id, ServiceOrderIncidentType::SERVICES_JOINED, $partnerId);
                if ($incidentId !== null) {
                    $this->incidents->resolve($incidentId, $text, $userId);
                }
            }

            if ($choice !== FemalesAfterService::STAY_WITH_BULLS || $before['batches'] === [] || $partner === null) {
                continue;
            }
            $heifers = $this->places->heifersIn(array_column($before['batches'], 'id'), $companyId);
            $detail = "{$code} terminó su servicio el {$day} y {$batchNames} quedaron en {$paddock} con {$bulls} de {$side['code']}: "
                . 'siguen expuestas a esos toros, que cuentan como padres posibles hasta que salgan del potrero o los toros se retiren.'
                . ($heifers !== [] ? ' Hay vaquillonas: revisá que esos toros sean aptos para ellas.' : '');
            $metadata = [
                'left_order_id' => $orderId,
                'left_order_code' => $code,
                'other_order_id' => (int) $side['order_id'],
                'other_order_code' => $side['code'],
                'batch_ids' => array_column($before['batches'], 'id'),
                'paddock_id' => $paddockId,
                'date' => $date,
            ];
            foreach ([$orderId, (int) $side['order_id']] as $id) {
                $this->incidents->raise($companyId, $id, null, ServiceOrderIncidentType::FEMALES_LEFT_WITH_BULLS, $detail, $metadata, $userId, $paddockId);
            }
        }
    }

    /**
     * Females left with another order's bulls stop being exposed when they part: their batches left
     * the paddock, or those bulls did (moved or withdrawn). Settles those incidents. Call after any
     * move or withdrawal.
     */
    public function releaseStranded(string $date, int $companyId, ?int $userId): void
    {
        $day = date('d/m/Y', (int) strtotime($date));
        foreach ($this->incidents->openOfType($companyId, ServiceOrderIncidentType::FEMALES_LEFT_WITH_BULLS) as $incident) {
            $meta = $incident['metadata'];
            $paddockId = (int) ($meta['paddock_id'] ?? $incident['paddock_id'] ?? 0);
            $otherId = (int) ($meta['other_order_id'] ?? 0);
            $batchIds = array_map('intval', (array) ($meta['batch_ids'] ?? []));

            $batchesThere = $this->places->batchesStillIn($batchIds, $paddockId, $companyId) !== [];
            $other = $this->orders->findById($otherId, $companyId);
            $bullsThere = $other !== null
                && $other->getStatus() === ServiceOrderStatus::APPROVED
                && $other->getActiveMaleCaravanIds() !== []
                && in_array($otherId, $this->places->ordersInPaddock($paddockId, $companyId), true);
            if ($batchesThere && $bullsThere) {
                continue;
            }

            $this->incidents->resolve($incident['id'], $batchesThere
                ? "Los toros de {$meta['other_order_code']} dejaron de estar con esas hembras el {$day}."
                : "Las hembras salieron del potrero el {$day}.", $userId);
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
     * The juntada told from the order that holds the incident: whether it was this order that moved
     * in, or the other one that arrived where this one was.
     */
    private function incidentText(ServiceOrderEntity $own, ServiceOrderEntity $partner, bool $moved, int $paddockId, string $date, int $companyId): string
    {
        $paddock = $this->paddocks->findById($paddockId, $companyId)?->name ?? 'ese potrero';
        $day = date('d/m/Y', (int) strtotime($date));
        $what = $moved
            ? "Esta orden pasó a {$paddock}, donde están los toros de {$partner->getCode()}."
            : "Los toros de {$partner->getCode()} llegaron a {$paddock}, donde está esta orden.";

        return "{$what} Desde el {$day} las dos quedan juntas: cada orden sigue con sus lotes y sus toros, "
            . 'y mientras estén juntas las hembras de las dos quedan expuestas a los toros de ambas.';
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
