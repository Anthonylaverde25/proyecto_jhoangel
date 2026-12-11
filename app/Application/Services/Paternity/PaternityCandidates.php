<?php

declare(strict_types=1);

namespace App\Application\Services\Paternity;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\ConceptionWindow;

/**
 * The candidate sires of each calf, with the evidence to choose among them: the bulls kept on its
 * gestation at the chute or, for a gestation without them, the bulls of its service order that were
 * with the mother; and whether each one's stay crossed the estimated conception.
 */
final class PaternityCandidates
{
    public function __construct(
        private readonly IPaternityRepository $repository,
        private readonly IServiceOrderRepository $serviceOrderRepository
    ) {
    }

    /**
     * @param list<array<string, mixed>> $calves rows of IPaternityRepository::findCalves
     * @return list<array<string, mixed>> the rows with conception_window and candidates
     */
    public function attach(array $calves, int $companyId): array
    {
        $orderIds = array_values(array_unique(array_filter(array_column($calves, 'service_order_id'))));
        $stays = $orderIds !== [] ? $this->repository->findBullStays($orderIds) : [];
        $inseminations = $orderIds !== [] ? $this->repository->findInseminationEvents($orderIds) : [];
        /** @var array<int, ?ServiceOrderEntity> $orders */
        $orders = [];

        return array_map(function (array $calf) use ($stays, $inseminations, &$orders, $companyId): array {
            $orderId = $calf['service_order_id'];
            $orderStays = $orderId !== null ? ($stays[$orderId] ?? []) : [];
            $motherInseminations = $orderId !== null ? ($inseminations["{$orderId}:{$calf['mother_id']}"] ?? []) : [];
            $window = ConceptionWindow::forBirth($calf['birth_date']);

            // Bulls of another order that shared the paddock (a juntada): their stay is only those days.
            if ($orderId !== null) {
                $orders[$orderId] ??= $this->serviceOrderRepository->findById($orderId, $companyId);
                foreach ($orders[$orderId]?->getJoinedBullStays() ?? [] as $stay) {
                    $orderStays[$stay['male_caravan_id']] ??= [
                        'identification' => $stay['identification'],
                        'joined_at' => $stay['joined_at'],
                        'retired_at' => $stay['retired_at'],
                    ];
                }
            }

            $candidatesByKey = [];
            foreach ($calf['gestation_sires'] as $sire) {
                $key = ($sire['type'] ?? 'caravan') === 'semen_sire'
                    ? "sire:{$sire['semen_sire_id']}"
                    : "caravan:{$sire['id']}";
                $candidatesByKey[$key] = $sire;
            }

            if ($candidatesByKey === [] && $orderId !== null) {
                foreach ($motherInseminations as $ins) {
                    if ($ins['caravan_id'] !== null) {
                        $key = "caravan:{$ins['caravan_id']}";
                        $candidatesByKey[$key] = [
                            'type' => 'caravan',
                            'id' => (int) $ins['caravan_id'],
                            'semen_sire_id' => null,
                            'identification' => (string) ($ins['caravan_identification'] ?? $ins['sire_name']),
                        ];
                    } else {
                        $key = "sire:{$ins['semen_sire_id']}";
                        $candidatesByKey[$key] = [
                            'type' => 'semen_sire',
                            'id' => null,
                            'semen_sire_id' => (int) $ins['semen_sire_id'],
                            'identification' => (string) $ins['sire_name'],
                        ];
                    }
                }
                $orders[$orderId] ??= $this->serviceOrderRepository->findById($orderId, $companyId);
                foreach ($orders[$orderId]?->getSireCandidateIdsFor($calf['mother_id']) ?? [] as $bullId) {
                    $candidatesByKey["caravan:{$bullId}"] ??= [
                        'type' => 'caravan',
                        'id' => (int) $bullId,
                        'semen_sire_id' => null,
                        'identification' => $orderStays[$bullId]['identification'] ?? (string) $bullId,
                    ];
                }
            }

            $insDatesByKey = [];
            foreach ($motherInseminations as $ins) {
                $key = $ins['caravan_id'] !== null ? "caravan:{$ins['caravan_id']}" : "sire:{$ins['semen_sire_id']}";
                $insDatesByKey[$key][] = $ins['inseminated_on'];
            }

            $candidates = [];
            foreach ($candidatesByKey as $key => $candidate) {
                if (($candidate['type'] ?? 'caravan') === 'semen_sire') {
                    $dates = $insDatesByKey[$key] ?? [];
                    $compatible = $dates !== []
                        ? $this->anyInseminationInWindow($window, $dates)
                        : null;
                    $candidates[] = [
                        'type' => 'semen_sire',
                        'id' => null,
                        'semen_sire_id' => (int) $candidate['semen_sire_id'],
                        'identification' => (string) $candidate['identification'],
                        'joined_at' => null,
                        'retired_at' => null,
                        'inseminated_on' => $dates !== [] ? end($dates) : null,
                        'compatible_by_date' => $compatible,
                    ];
                    continue;
                }

                $bullId = (int) $candidate['id'];
                $stay = $orderStays[$bullId] ?? null;
                $dates = $insDatesByKey[$key] ?? [];
                $compatible = match (true) {
                    $stay !== null && $dates !== [] => ConceptionWindow::overlaps($window, $stay['joined_at'], $stay['retired_at'])
                        || $this->anyInseminationInWindow($window, $dates),
                    $stay !== null => ConceptionWindow::overlaps($window, $stay['joined_at'], $stay['retired_at']),
                    $dates !== [] => $this->anyInseminationInWindow($window, $dates),
                    default => null,
                };
                $candidates[] = [
                    'type' => 'caravan',
                    'id' => $bullId,
                    'semen_sire_id' => null,
                    'identification' => (string) $candidate['identification'],
                    'joined_at' => $stay['joined_at'] ?? null,
                    'retired_at' => $stay['retired_at'] ?? null,
                    'inseminated_on' => $dates !== [] ? end($dates) : null,
                    'compatible_by_date' => $compatible,
                ];
            }

            unset($calf['gestation_sires']);

            return $calf + ['conception_window' => $window, 'candidates' => $candidates];
        }, $calves);
    }

    /**
     * @param array{from: string, to: string} $window
     * @param list<string> $dates
     */
    private function anyInseminationInWindow(array $window, array $dates): bool
    {
        foreach ($dates as $day) {
            if ($day >= $window['from'] && $day <= $window['to']) {
                return true;
            }
        }

        return false;
    }
}
