<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderDTO;
use App\Application\UseCases\ServiceOrders\CloseServiceOrderWithBullWithdrawalUseCase;
use App\Application\UseCases\Veterinary\RaiseSanitaryExposureAlertUseCase;
use App\Core\Enums\FemalesAfterService;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\IServiceSaleRepository;

/**
 * What a sale does to the services its animals were in. The caller holds the transaction and calls
 * it around the move: the exposed orders before (the move closes the exposures), the rest after.
 *
 * - A bull working a service leaves it on the sale date ("Vendido"). When he was the last bull of a
 *   natural service, the order withdraws its torada that day and goes on to the tacto.
 * - A bull planned for an order that has not started leaves the plan.
 * - An order whose last exposed females were sold, with its bulls still out, ends its service that
 *   day: the bulls stay alone in the paddock until they are withdrawn (as when the females leave
 *   the paddock).
 */
final class ExitServiceSettlement
{
    public function __construct(
        private readonly IServiceSaleRepository $sales,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IPaddockRepository $paddocks,
        private readonly CloseServiceOrderWithBullWithdrawalUseCase $withdrawal,
        private readonly RaiseSanitaryExposureAlertUseCase $raiseExposureAlert,
        private readonly ServiceJoining $joining,
    ) {
    }

    /**
     * A bull leaves a service on or after the day he joined it.
     *
     * @param list<int> $caravanIds
     * @return array<int, string> caravan id => error
     */
    public function dateErrors(array $caravanIds, string $date, int $companyId): array
    {
        $day = substr($date, 0, 10);
        $errors = [];
        foreach ($this->sales->bullsInOrders($caravanIds, $companyId) as $bull) {
            if ($bull['joined_at'] !== null && $day < $bull['joined_at']) {
                $errors[$bull['caravan_id']] = "{$bull['identification']} entró al servicio {$bull['order_code']} el "
                    . self::day($bull['joined_at']) . ': la venta no puede ser anterior.';
            }
        }

        return $errors;
    }

    /**
     * The running orders the females of the sale are exposed in, read before they move.
     *
     * @param list<int> $caravanIds
     * @return list<int> order ids
     */
    public function exposedOrders(array $caravanIds): array
    {
        return array_values(array_unique(array_column($this->sales->exposedFemales($caravanIds), 'order_id')));
    }

    /**
     * @param list<int> $caravanIds the animals that left
     * @param list<int> $exposedOrders from exposedOrders(), read before the move
     */
    public function settle(array $caravanIds, array $exposedOrders, string $date, string $saleCode, int $companyId, ?int $userId): void
    {
        $date = substr($date, 0, 10);
        $byOrder = [];
        foreach ($this->sales->bullsInOrders($caravanIds, $companyId) as $bull) {
            $byOrder[$bull['order_id']][] = $bull;
        }

        $running = false;
        foreach ($byOrder as $orderId => $bulls) {
            if ($bulls[0]['order_status'] === ServiceOrderStatus::APPROVED->value) {
                $this->leaveRunningService($orderId, $bulls, $date, $saleCode, $companyId, $userId);
                $running = true;
            } else {
                $this->sales->markSold(array_column($bulls, 'row_id'), $date, $saleCode);
                $this->orders->addHistoryNote($orderId, $companyId, $userId, self::tags($bulls) . " se vendi" . (count($bulls) > 1 ? 'eron' : 'ó')
                    . " con la venta {$saleCode}: sale" . (count($bulls) > 1 ? 'n' : '') . ' del plan.');
            }
        }
        if ($running) {
            // Females another order left with these bulls part from them.
            $this->joining->releaseStranded($date, $companyId, $userId);
        }

        foreach ($exposedOrders as $orderId) {
            $this->endServiceWithoutFemales($orderId, $date, $saleCode, $companyId, $userId);
        }
    }

    /** @param list<array<string, mixed>> $bulls */
    private function leaveRunningService(int $orderId, array $bulls, string $date, string $saleCode, int $companyId, ?int $userId): void
    {
        $sold = array_column($bulls, 'caravan_id');
        $remaining = array_diff($this->sales->activeBullIds($orderId), $sold);

        if ($remaining === [] && !$bulls[0]['insemination']) {
            // His last bulls leave: the torada is withdrawn that day and the order goes on to the tacto.
            // The sale takes only the bulls: females shared with another order's bulls stay with them.
            ($this->withdrawal)(new CloseServiceOrderDTO(
                serviceOrderId: $orderId,
                companyId: $companyId,
                // A sale is always somebody's: the API records it with the acting user.
                userId: (int) $userId,
                withdrawalDate: $date,
                observations: "Toros vendidos con la venta {$saleCode}",
                femalesAfterService: FemalesAfterService::STAY_WITH_BULLS,
            ));
            $this->sales->markSold(array_column($bulls, 'row_id'), $date, $saleCode);
        } else {
            $this->sales->markSold(array_column($bulls, 'row_id'), $date, $saleCode);
            $this->orders->addHistoryNote(
                $orderId,
                $companyId,
                $userId,
                'Venta de reproductor: ' . self::tags($bulls) . (count($bulls) > 1 ? ' salieron' : ' salió') . ' del servicio con la venta ' . $saleCode . '.'
                    . ($remaining === [] ? ' La inseminación sigue sin toros de repaso.' : '')
            );
        }

        foreach ($sold as $bullId) {
            // An open exposure alert of this bull now knows when he left the females.
            ($this->raiseExposureAlert)((int) $bullId, $companyId);
        }
    }

    private function endServiceWithoutFemales(int $orderId, string $date, string $saleCode, int $companyId, ?int $userId): void
    {
        $order = $this->orders->findById($orderId, $companyId);
        if ($order === null || $order->getStatus() !== ServiceOrderStatus::APPROVED
            || $this->sales->activeBullIds($orderId) === [] || $this->sales->openExposureCount($orderId) > 0) {
            return;
        }

        foreach ($this->places->runningBatchesOf($orderId, $companyId) as $row) {
            $this->places->stopServing($row->id, $companyId, $date, ServiceExposureExitReason::SALE);
        }
        $location = $this->places->currentLocationOf($orderId, $companyId);
        $paddock = $location?->paddockId !== null ? ($this->paddocks->findById($location->paddockId, $companyId)?->name ?? 'el potrero') : 'el lugar sin registrar';
        $this->orders->addHistoryNote(
            $orderId,
            $companyId,
            $userId,
            'Servicio terminado el ' . self::day($date) . ": sus hembras se vendieron con la venta {$saleCode} y los toros quedaron solos en {$paddock}. "
                . 'Sigue al tacto con lo que estuvo expuesto; los toros siguen en su torada hasta que se retiren.'
        );
    }

    /** @param list<array<string, mixed>> $bulls */
    private static function tags(array $bulls): string
    {
        $tags = array_map(static fn (array $bull): string => '#' . $bull['identification'], $bulls);
        $last = array_pop($tags);

        return $tags === [] ? (string) $last : implode(', ', $tags) . " y {$last}";
    }

    private static function day(string $isoDay): string
    {
        return date('d/m/Y', (int) strtotime($isoDay));
    }
}
