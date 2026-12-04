<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\WeighingMilestone;
use App\Core\Enums\WeighingSource;
use App\Core\Exceptions\MilestoneWeighingException;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\Services\BatchWeightService;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\MilestoneWeighingWindow;
use App\Core\ValueObjects\WeighingReading;
use Illuminate\Support\Facades\DB;

/**
 * "Cargar pesos": the birth or weaning weight of calves left pending, taken later but within the
 * company's scale. Each is recorded with its milestone type on the day it was taken (the recorder
 * closes the milestone and keeps the days elapsed); each batch is recalculated once. All or none.
 */
final class RecordMilestoneWeightsUseCase
{
    public function __construct(
        private readonly IMilestoneWeighingRepository $milestones,
        private readonly ExpireMilestoneWeighingsUseCase $expire,
        private readonly CaravanWeighingRecorder $recorder,
        private readonly BatchWeightService $batchWeights,
    ) {
    }

    /**
     * @param array<int, float> $weightByCaravanId
     * @return array{recorded: int, calves: list<array{caravan_id: int, identification: string, weight: float, milestone: string, elapsed_days: int, stage: string}>}
     *
     * @throws MilestoneWeighingException
     */
    public function __invoke(int $companyId, string $weighingDate, array $weightByCaravanId): array
    {
        if ($weightByCaravanId === []) {
            throw new MilestoneWeighingException('Cargá el peso de al menos un ternero.', 'NO_WEIGHTS');
        }

        $weighingDate = substr($weighingDate, 0, 10);
        if ($weighingDate > (new \DateTimeImmutable('today'))->format('Y-m-d')) {
            throw new MilestoneWeighingException('La fecha de la pesada no puede ser posterior a hoy.', 'FUTURE_DATE');
        }

        ($this->expire)($companyId);

        $pending = [];
        foreach ($this->milestones->pending($companyId) as $row) {
            $pending[$row['caravan_id']] = $row;
        }

        $notPending = array_diff(array_keys($weightByCaravanId), array_keys($pending));
        if ($notPending !== []) {
            throw new MilestoneWeighingException(
                'Sólo se cargan pesos de terneros que nacieron o se destetaron sin pesar y siguen a tiempo; no lo están: #' . implode(', #', $notPending) . '.',
                'NOT_PENDING'
            );
        }

        $problems = [];
        $plan = [];
        foreach ($weightByCaravanId as $caravanId => $weight) {
            $calf = $pending[$caravanId];
            $milestone = $calf['milestone'];
            $elapsed = MilestoneWeighingWindow::daysBetween($calf['event_date'], $weighingDate);
            $eventOn = date('d/m', (int) strtotime($calf['event_date']));
            $event = $milestone === WeighingMilestone::WEANING ? "se destetó el {$eventOn}" : "nació el {$eventOn}";

            if ($elapsed < 0) {
                $problems[] = "{$calf['identification']} {$event}: la pesada no puede ser anterior";
                continue;
            }

            $stage = $this->milestones->window($companyId, $milestone)->stageFor($elapsed);
            if (!$stage->countsAsMilestone()) {
                $problems[] = "{$calf['identification']} {$event}: a los {$elapsed} días ya no es {$milestone->weightLabel()} (cargalo como pesada de control)";
                continue;
            }

            $plan[] = ['calf' => $calf, 'weight' => $weight, 'elapsed' => $elapsed, 'stage' => $stage];
        }

        if ($problems !== []) {
            throw new MilestoneWeighingException(implode('; ', $problems) . '.', 'OUT_OF_WINDOW');
        }

        $date = new \DateTimeImmutable($weighingDate);

        return DB::transaction(function () use ($plan, $date): array {
            $calves = [];
            $batchTypes = [];

            foreach ($plan as $item) {
                $calf = $item['calf'];
                $milestone = $calf['milestone'];
                $where = $calf['order_code'] !== null ? " ({$calf['order_code']})" : '';
                $this->recorder->record($calf['caravan_id'], WeighingReading::typical(
                    (float) $item['weight'],
                    $date,
                    $milestone->weighingType(),
                    WeighingSource::MANUAL,
                    ucfirst($milestone->weightLabel()) . " tomado a los {$item['elapsed']} días{$where}"
                ));
                $calves[] = [
                    'caravan_id' => $calf['caravan_id'],
                    'identification' => $calf['identification'],
                    'weight' => (float) $item['weight'],
                    'milestone' => $milestone->value,
                    'elapsed_days' => $item['elapsed'],
                    'stage' => $item['stage']->value,
                ];
                if ($calf['batch_id'] !== null) {
                    $batchTypes[$calf['batch_id']] = $milestone->weighingType();
                }
            }

            foreach ($batchTypes as $batchId => $type) {
                $this->batchWeights->recalculateBatchWeight($batchId, BatchWeightCause::CONTROL, $date, $type);
            }

            return ['recorded' => count($calves), 'calves' => $calves];
        });
    }
}
