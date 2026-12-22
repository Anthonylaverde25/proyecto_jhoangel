<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Entities\BatchEntity;
use App\Core\Entities\ExitOrderAnimalEntity;
use App\Core\Entities\ExitOrderDteEntity;
use App\Core\Entities\ExitOrderEntity;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IExitSaleReversalRepository;
use App\Core\Interfaces\IPaddockRepository;

/**
 * Reads what voiding a sale has to undo, without changing anything: the animals go back to the
 * batch they left on the day they left, as if they had never left. An animal that is no longer
 * where the sale put it (moved, bought back, died) cannot go back, and blocks the void.
 */
final class ExitSaleVoidPlanner
{
    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
        private readonly IExitSaleReversalRepository $reversal,
    ) {
    }

    public function plan(ExitOrderEntity $order): ExitSaleVoidPlan
    {
        $companyId = $order->getCompanyId();
        $lines = $order->exitedAnimals();
        $lastMovements = $this->reversal->lastMovementIds(array_map(fn (ExitOrderAnimalEntity $l) => $l->getCaravanId(), $lines));

        $blockers = [];
        $groups = [];
        $labels = [];
        $exitDates = [];
        $weighings = [];

        foreach ($lines as $index => $line) {
            $caravanId = $line->getCaravanId();
            $caravan = $this->caravans->findById($caravanId);
            $label = $caravan?->label() ?? $line->getLabel() ?? "Animal {$caravanId}";
            $batchId = $line->getSnapshot()?->fromBatchId;
            $batch = $batchId !== null ? $this->batches->findById($batchId) : null;
            $field = "lines.{$index}.caravan_id";

            if ($caravan === null || $batch === null) {
                $blockers[$field][] = "{$label}: no se encuentra el lote del que salió.";
                continue;
            }
            if (($lastMovements[$caravanId] ?? null) !== $line->getCaravanMovementId()) {
                $blockers[$field][] = "{$label} tuvo movimientos después de la venta: ya no está donde la dejó la venta y no puede volver.";
                continue;
            }

            $date = (string) $line->getExitedAt();
            $key = "{$batchId}|{$date}";
            $groups[$key] ??= ['batch' => $batch, 'date' => $date, 'caravans' => []];
            $groups[$key]['caravans'][$caravanId] = $caravan;
            $labels[$caravanId] = $label;
            $exitDates[$caravanId] = $date;

            if ($line->getCaravanWeightId() !== null) {
                $weighings[] = ['weight_id' => $line->getCaravanWeightId(), 'caravan_id' => $caravanId];
            }
        }

        $effects = [];
        $staysToReopen = [];
        foreach ($groups as $group) {
            $batch = $group['batch'];
            $count = count($group['caravans']);
            $effects[] = $count === 1
                ? "{$this->labelsOf(array_keys($group['caravans']), $labels)} vuelve a {$batch->getName()}."
                : "{$count} animales vuelven a {$batch->getName()}.";
            if (!$batch->isActive()) {
                $effects[] = "{$batch->getName()} se vuelve a activar.";
            }

            $stay = $this->stayEmptiedBySale($batch, $group['date'], $companyId);
            if ($stay !== null && !in_array($stay['id'], $staysToReopen, true)) {
                $staysToReopen[] = $stay['id'];
                $effects[] = "{$batch->getName()} vuelve a {$stay['paddock']}.";
            }
        }

        $exposures = $this->exposures($exitDates, $labels, $effects);
        [$bulls, $servedBatches, $serviceNotes] = $this->services($order->getCode(), $groups, $labels, $effects);

        $pregnancies = $this->reversal->pregnanciesClosedBySale($exitDates);
        if ($pregnancies !== []) {
            $ids = array_keys($pregnancies);
            $effects[] = $this->labelsOf($ids, $labels) . (count($ids) === 1 ? ' vuelve a estar preñada.' : ' vuelven a estar preñadas.');
        }

        $calvesThatLeft = $this->reversal->nursingEndedBySale($exitDates);
        if ($calvesThatLeft !== []) {
            $effects[] = $this->labelsOf($calvesThatLeft, $labels) . (count($calvesThatLeft) === 1 ? ' vuelve a estar al pie de su madre.' : ' vuelven a estar al pie de su madre.');
        }

        $weanedBySale = array_values(array_diff($this->reversal->calvesWeanedBySale($exitDates), $calvesThatLeft));
        if ($weanedBySale !== []) {
            $calfLabels = $this->calfLabels($weanedBySale);
            $effects[] = count($weanedBySale) === 1
                ? "{$calfLabels}, que se quedó destetada por la venta, vuelve al pie de su madre."
                : "{$calfLabels}, que se quedaron destetadas por la venta, vuelven al pie de su madre.";
        }

        if ($weighings !== []) {
            $effects[] = count($weighings) === 1 ? 'Se anula la pesada de la carga.' : 'Se anulan ' . count($weighings) . ' pesadas de la carga.';
        }

        return new ExitSaleVoidPlan(
            blockers: $blockers,
            returns: array_values($groups),
            staysToReopen: $staysToReopen,
            pregnancies: $pregnancies,
            nursing: array_values(array_unique([...$calvesThatLeft, ...$weanedBySale])),
            exposures: $exposures,
            weighings: $weighings,
            caravanIds: array_keys($exitDates),
            dteNumbers: array_map(fn (ExitOrderDteEntity $dte) => $dte->dteNumber, $order->getDtes()),
            effects: $effects,
            bulls: $bulls,
            servedBatches: $servedBatches,
            serviceNotes: $serviceNotes,
        );
    }

    /**
     * Bulls the sale took out of a service or a plan go back to it while it still runs or has not
     * started; an order whose service ended with the sale is not reopened. Served batches the sale
     * left without females serve again while their order runs.
     *
     * @param array<string, array{batch: BatchEntity, date: string, caravans: array<int, mixed>}> $groups
     * @param array<int, string> $labels
     * @param list<string> $effects
     * @return array{0: list<array{row_id: int, active: bool}>, 1: list<int>, 2: list<array{order_id: int, note: string}>}
     */
    private function services(string $saleCode, array $groups, array $labels, array &$effects): array
    {
        $byOrder = [];
        foreach ($this->reversal->bullsSoldBy(array_keys($labels), $saleCode) as $row) {
            $byOrder[$row['order_id']][] = $row;
        }

        $bulls = [];
        $notes = [];
        foreach ($byOrder as $orderId => $rows) {
            $status = ServiceOrderStatus::tryFrom($rows[0]['order_status']);
            $code = $rows[0]['order_code'];
            $who = $this->labelsOf(array_column($rows, 'caravan_id'), $labels);
            $one = count($rows) === 1;
            $active = in_array($status, [ServiceOrderStatus::APPROVED, ServiceOrderStatus::PLANNED, ServiceOrderStatus::DRAFT], true);
            $effect = match (true) {
                $status === ServiceOrderStatus::APPROVED => $who . ($one ? ' vuelve' : ' vuelven') . " a servir en {$code}.",
                $active => $who . ($one ? ' vuelve' : ' vuelven') . " al plan de {$code}.",
                default => "{$code} terminó su servicio con esta venta y no se reabre: {$who}" . ($one ? ' vuelve a su lote sin volver al servicio.' : ' vuelven a su lote sin volver al servicio.'),
            };
            $effects[] = $effect;
            $notes[] = ['order_id' => $orderId, 'note' => "Venta {$saleCode} anulada: {$effect}"];
            foreach ($rows as $row) {
                $bulls[] = ['row_id' => $row['row_id'], 'active' => $active];
            }
        }

        $batchDates = [];
        foreach ($groups as $group) {
            $batchDates[(int) $group['batch']->getId()] = $group['date'];
        }
        $served = [];
        foreach ($this->reversal->batchesStoppedBySale($batchDates) as $row) {
            if ($row['order_status'] === ServiceOrderStatus::APPROVED->value) {
                $served[] = $row['id'];
            }
        }

        return [$bulls, $served, $notes];
    }

    /**
     * The stay the sale closed by leaving the batch empty: closed by the system that day, and the
     * batch is not in any paddock since.
     *
     * @return array{id: int, paddock: string}|null
     */
    private function stayEmptiedBySale(BatchEntity $batch, string $date, int $companyId): ?array
    {
        $batchId = (int) $batch->getId();
        if ($this->paddocks->openStayOf($batchId, $companyId) !== null) {
            return null;
        }

        $last = $this->paddocks->lastStayOf($batchId, $companyId);
        if ($last === null || $last->exitSource !== PaddockStayExitSource::BATCH_EMPTIED || substr((string) $last->leftOn, 0, 10) !== $date) {
            return null;
        }

        return ['id' => $last->id, 'paddock' => $last->paddockName ?? 'su potrero'];
    }

    /**
     * Females the sale took out of a service: back with the bulls while they are in, into the
     * tacto when the bulls already left, and out of an order already closed.
     *
     * @param array<int, string> $exitDates
     * @param array<int, string> $labels
     * @param list<string> $effects
     * @return list<array{id: int, until: ?string, reason: ?string}>
     */
    private function exposures(array $exitDates, array $labels, array &$effects): array
    {
        $byOrder = [];
        $restore = [];

        foreach ($this->reversal->exposuresClosedBySale($exitDates) as $row) {
            $status = ServiceOrderStatus::tryFrom($row['order_status']);
            $outcome = match (true) {
                $status === ServiceOrderStatus::APPROVED => 'serving',
                $status !== null && $status->isOpen() => 'tacto',
                default => 'closed',
            };
            $byOrder[$row['order_code']][$outcome][] = $row['female_id'];

            if ($outcome === 'serving') {
                $restore[] = ['id' => $row['id'], 'until' => null, 'reason' => null];
            } elseif ($outcome === 'tacto') {
                $restore[] = [
                    'id' => $row['id'],
                    'until' => $row['bulls_out_on'] ?? $exitDates[$row['female_id']],
                    'reason' => ServiceExposureExitReason::BULLS_WITHDRAWN->value,
                ];
            }
        }

        foreach ($byOrder as $code => $outcomes) {
            foreach ($outcomes as $outcome => $ids) {
                $who = $this->labelsOf($ids, $labels);
                $one = count($ids) === 1;
                $effects[] = match ($outcome) {
                    'serving' => $who . ($one ? " vuelve a {$code}, con los toros." : " vuelven a {$code}, con los toros."),
                    'tacto' => $who . ($one ? " vuelve a {$code}, que ya retiró los toros: entra al tacto." : " vuelven a {$code}, que ya retiró los toros: entran al tacto."),
                    default => "{$code} ya se cerró: {$who}" . ($one ? ' no vuelve a esa orden y queda sin diagnóstico.' : ' no vuelven a esa orden y quedan sin diagnóstico.'),
                };
            }
        }

        return $restore;
    }

    /**
     * @param list<int> $ids
     * @param array<int, string> $labels
     */
    private function labelsOf(array $ids, array $labels): string
    {
        $names = array_map(fn (int $id) => $labels[$id] ?? "Animal {$id}", $ids);
        if (count($names) <= 1) {
            return $names[0] ?? '';
        }
        $last = array_pop($names);

        return implode(', ', $names) . " y {$last}";
    }

    /** @param list<int> $calfIds */
    private function calfLabels(array $calfIds): string
    {
        $labels = [];
        foreach ($calfIds as $calfId) {
            $labels[$calfId] = $this->caravans->findById($calfId)?->label() ?? "Cría {$calfId}";
        }

        return $this->labelsOf($calfIds, $labels);
    }
}
