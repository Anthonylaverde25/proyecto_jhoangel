<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IBirthOrderRepository;
use App\Core\Interfaces\ICalvingProgressRepository;
use DateTimeImmutable;

/**
 * How the calving goes, by batch: who is still to calve (overdue, due soon, waiting, without a due
 * date), the calvings of the period with their outcome, and the calves still untagged. Every figure
 * is a count of rows; a female whose service order is still open cannot calve on the record yet.
 */
final class GetCalvingProgressUseCase
{
    /** "Partos próximos": due within this many days, as Monitoreo counts them. */
    public const DUE_SOON_DAYS = 45;

    public const OVERDUE = 'OVERDUE';
    public const DUE_SOON = 'DUE_SOON';
    public const WAITING = 'WAITING';
    public const NO_DUE_DATE = 'NO_DUE_DATE';

    public function __construct(
        private readonly ICalvingProgressRepository $progress,
        private readonly IBirthOrderRepository $birthOrders,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $companyId, ?int $batchId, string $from, string $to, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $heldBy = $this->birthOrders->openMothers($companyId);
        $openStatuses = ServiceOrderStatus::openValues();

        $pending = array_map(function (array $row) use ($today, $heldBy, $openStatuses): array {
            $days = $row['due_date'] !== null
                ? (int) $today->diff(new DateTimeImmutable($row['due_date']))->format('%r%a')
                : null;

            return $row + [
                'days_to_due' => $days,
                'status' => match (true) {
                    $days === null => self::NO_DUE_DATE,
                    $days < 0 => self::OVERDUE,
                    $days <= self::DUE_SOON_DAYS => self::DUE_SOON,
                    default => self::WAITING,
                },
                'service_order_open' => in_array($row['service_order_status'], $openStatuses, true),
                'birth_order_code' => $heldBy[$row['caravan_id']] ?? null,
            ];
        }, $this->progress->pendingFemales($companyId, $batchId));

        $calvings = $this->progress->calvings($companyId, $batchId, $from, $to);
        $untagged = $this->progress->untaggedCalves($companyId, $batchId);

        $batches = [];
        $touch = function (?int $id, ?string $name) use (&$batches): string {
            $key = (string) ($id ?? 0);
            $batches[$key] ??= [
                'batch_id' => $id, 'batch_name' => $name ?? 'Sin lote',
                'pending' => 0, 'overdue' => 0, 'due_soon' => 0, 'waiting' => 0, 'no_due_date' => 0,
                'service_order_open' => 0, 'next_due_date' => null,
                'calved' => 0, 'live' => 0, 'stillborn' => 0, 'perinatal_death' => 0, 'males' => 0, 'females' => 0,
                'untagged_calves' => 0,
            ];

            return $key;
        };

        foreach ($pending as $row) {
            $key = $touch($row['batch_id'], $row['batch_name']);
            $batches[$key]['pending']++;
            $batches[$key][strtolower($row['status'])]++;
            $batches[$key]['service_order_open'] += $row['service_order_open'] ? 1 : 0;
            if ($row['due_date'] !== null && ($batches[$key]['next_due_date'] === null || $row['due_date'] < $batches[$key]['next_due_date']) && $row['due_date'] >= $today->format('Y-m-d')) {
                $batches[$key]['next_due_date'] = $row['due_date'];
            }
        }
        foreach ($calvings as $row) {
            $key = $touch($row['batch_id'], $row['batch_name']);
            $batches[$key]['calved']++;
            $batches[$key][match ($row['outcome']) { 'STILLBORN' => 'stillborn', 'PERINATAL_DEATH' => 'perinatal_death', default => 'live' }]++;
            // Males and females among the calves born alive and still at foot.
            if ($row['outcome'] === 'LIVE' && in_array($row['calf_sex'], ['M', 'H'], true)) {
                $batches[$key][$row['calf_sex'] === 'M' ? 'males' : 'females']++;
            }
        }
        foreach ($untagged as $row) {
            $batches[$touch($row['batch_id'], $row['batch_name'])]['untagged_calves']++;
        }

        $batches = array_values($batches);
        $totals = [];
        foreach (['pending', 'overdue', 'due_soon', 'waiting', 'no_due_date', 'service_order_open', 'calved', 'live', 'stillborn', 'perinatal_death', 'males', 'females', 'untagged_calves'] as $field) {
            $totals[$field] = array_sum(array_column($batches, $field));
        }

        return [
            'today' => $today->format('Y-m-d'),
            'from' => $from,
            'to' => $to,
            'due_soon_days' => self::DUE_SOON_DAYS,
            'totals' => $totals,
            'batches' => $batches,
            'pending' => $pending,
            'calvings' => $calvings,
            'untagged_calves' => $untagged,
        ];
    }
}
