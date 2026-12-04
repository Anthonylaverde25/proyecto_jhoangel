<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Core\Services\BatchWeightService;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;
use Illuminate\Support\Facades\DB;

/**
 * "Cargar pesos de destete": the weaning weight of calves weaned without being weighed, taken
 * within the days allowed after their weaning. It is recorded as a weaning weighing, on the day it
 * was taken, and each batch is recalculated once. All or none.
 */
final class RecordLateWeaningWeightsUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $orders,
        private readonly CaravanWeighingRecorder $recorder,
        private readonly BatchWeightService $batchWeights
    ) {
    }

    /**
     * @param array<int, float> $weightByCaravanId
     * @return array{recorded: int, calves: list<array{caravan_id: int, identification: string, weight: float, order_code: string}>}
     *
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $companyId, string $weighingDate, array $weightByCaravanId): array
    {
        if ($weightByCaravanId === []) {
            throw WeaningOrderDomainException::domainError('Cargá el peso de al menos un ternero.', 'NO_WEIGHTS');
        }

        $today = new \DateTimeImmutable('today');
        if ($weighingDate > $today->format('Y-m-d')) {
            throw WeaningOrderDomainException::domainError('La fecha de la pesada no puede ser posterior a hoy.', 'FUTURE_DATE');
        }

        $days = ListPendingWeaningWeightsUseCase::lateWeightDays();
        $pending = [];
        foreach ($this->orders->findPendingWeaningWeights($companyId, $today->modify("-{$days} days")->format('Y-m-d')) as $calf) {
            $pending[$calf['caravan_id']] = $calf;
        }

        $notPending = array_diff(array_keys($weightByCaravanId), array_keys($pending));
        if ($notPending !== []) {
            throw WeaningOrderDomainException::domainError(
                'Sólo se carga el peso de destete de terneros destetados sin pesar y todavía a tiempo; no lo están: #' . implode(', #', $notPending) . '.',
                'NOT_PENDING'
            );
        }

        $outOfWindow = [];
        foreach (array_keys($weightByCaravanId) as $caravanId) {
            $calf = $pending[$caravanId];
            $limit = (new \DateTimeImmutable($calf['weaned_on']))->modify("+{$days} days")->format('Y-m-d');
            if ($weighingDate < $calf['weaned_on'] || $weighingDate > $limit) {
                $outOfWindow[] = "{$calf['identification']} (destetado el " . date('d/m', (int) strtotime($calf['weaned_on'])) . ')';
            }
        }
        if ($outOfWindow !== []) {
            throw WeaningOrderDomainException::domainError(
                "La pesada tiene que ser desde el día del destete y dentro de los {$days} días siguientes: " . implode(', ', $outOfWindow) . '.',
                'OUT_OF_WINDOW'
            );
        }

        $date = new \DateTimeImmutable($weighingDate);

        return DB::transaction(function () use ($weightByCaravanId, $pending, $date): array {
            $calves = [];
            $batchIds = [];

            foreach ($weightByCaravanId as $caravanId => $weight) {
                $calf = $pending[$caravanId];
                $this->recorder->record($caravanId, WeighingReading::typical(
                    $weight,
                    $date,
                    WeighingTypeCode::WEANING,
                    WeighingSource::WEANING,
                    "Peso al destete tomado después ({$calf['order_code']})"
                ));
                $calves[] = ['caravan_id' => $caravanId, 'identification' => $calf['identification'], 'weight' => $weight, 'order_code' => $calf['order_code']];
                if ($calf['batch_id'] !== null) {
                    $batchIds[$calf['batch_id']] = true;
                }
            }

            foreach (array_keys($batchIds) as $batchId) {
                $this->batchWeights->recalculateBatchWeight($batchId, BatchWeightCause::CONTROL, $date, WeighingTypeCode::WEANING);
            }

            return ['recorded' => count($calves), 'calves' => $calves];
        });
    }
}
