<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\AiDeathResultDTO;
use App\Application\DTOs\AiWeighingResultDTO;
use App\Application\DTOs\Stock\AiConsumptionResultDTO;
use App\Application\UseCases\ServiceOrders\RecordAiDiagnosesUseCase;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Entities\ItemDocumentLineEntity;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Entities\TaskEntity;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Entities\WeighingOrderEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\ValueObjects\AiWriteSubject;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * Turns the result of each AI write into the records it touched, with the line a person reads in
 * Configuración → Registros de IA. Built only from what the write returned: nothing is re-read.
 */
final class AiWriteSubjects
{
    /** @return list<AiWriteSubject> */
    public static function weighing(AiWeighingResultDTO $result): array
    {
        $summary = sprintf('%s kg el %s', self::kg($result->newWeight), self::day($result->weighingDate));
        if ($result->previousWeight !== null && $result->previousDate !== null) {
            $summary .= sprintf(' (antes %s kg el %s)', self::kg($result->previousWeight), self::day($result->previousDate));
        }

        return [new AiWriteSubject(AiWriteSubject::CARAVAN, $result->caravanId, $result->identification, $summary, $result->toArray())];
    }

    /**
     * @param array{caravan_id: int, identification: string, from_category_name: ?string, from_subcategory_name: ?string, to_category_name: string, to_subcategory_name: ?string, changed: bool}|null $result
     *
     * @return list<AiWriteSubject>
     */
    public static function categoryChange(?array $result): array
    {
        if ($result === null || !($result['changed'] ?? false)) {
            return [];
        }

        $from = self::category($result['from_category_name'] ?? null, $result['from_subcategory_name'] ?? null) ?? 'sin categoría';
        $to = self::category($result['to_category_name'], $result['to_subcategory_name'] ?? null);

        return [new AiWriteSubject(AiWriteSubject::CARAVAN, (int) $result['caravan_id'], (string) $result['identification'], "{$from} → {$to}", $result)];
    }

    /** @return list<AiWriteSubject> */
    public static function death(AiDeathResultDTO $result): array
    {
        $summary = sprintf('Muerte el %s · %s', self::day($result->deathDate), $result->causeName !== '' ? $result->causeName : 'sin causa');
        if ($result->fromBatchName !== null) {
            $summary .= " · estaba en {$result->fromBatchName}";
        }

        return [new AiWriteSubject(AiWriteSubject::CARAVAN, $result->caravanId, $result->identification, $summary, $result->toArray())];
    }

    /** @return list<AiWriteSubject> */
    public static function consumption(AiConsumptionResultDTO $result): array
    {
        if ($result->ledger->replayed) {
            return [];
        }

        $document = $result->ledger->document;
        $lines = array_map(static fn (ItemDocumentLineEntity $line): string => trim(sprintf(
            '%s %s de %s',
            $line->getInputLabel() ?? $line->getQuantity(),
            $line->getInputLabel() !== null ? '' : (string) $line->getItemUnitSymbol(),
            (string) $line->getItemName(),
        )), $document->getLines());

        $summary = implode(', ', array_map(static fn (string $line): string => preg_replace('/\s+/', ' ', $line) ?? $line, $lines));
        if ($document->getBatchName() !== null) {
            $summary .= " al lote {$document->getBatchName()}";
        }

        return [new AiWriteSubject(
            AiWriteSubject::ITEM_DOCUMENT,
            (int) $document->getId(),
            'Consumo N° ' . $document->getNumber(),
            $summary,
            [
                'number' => $document->getNumber(),
                'batch_name' => $document->getBatchName(),
                'warehouse_name' => $document->getWarehouseName(),
                'occurred_at' => $document->getOccurredAt(),
                'transfers' => $result->transfers,
            ],
        )];
    }

    /**
     * One subject per vientre whose verdict was recorded now; a repeated verdict was not written again.
     *
     * @param array{recorded: bool, diagnosis_date: string, results: list<array{caravan_id: int, identification: string, order_code: string, verdict: string, previous_verdict: string, outcome: string, conception_warning?: string}>} $answer
     *
     * @return list<AiWriteSubject>
     */
    public static function diagnoses(array $answer): array
    {
        if (!$answer['recorded']) {
            return [];
        }

        $diagnosisDate = $answer['diagnosis_date'];
        $subjects = [];
        foreach ($answer['results'] as $result) {
            if (($result['outcome'] ?? '') !== RecordAiDiagnosesUseCase::RECORDED) {
                continue;
            }

            $orderCode = (string) $result['order_code'];

            $verdict = $result['verdict'] === FemaleReproductiveVerdict::PREGNANT->value ? 'Preñada' : 'Vacía';
            $subjects[] = new AiWriteSubject(
                AiWriteSubject::CARAVAN,
                (int) $result['caravan_id'],
                (string) $result['identification'],
                sprintf('%s el %s · orden %s', $verdict, self::day($diagnosisDate), $orderCode),
                $result + ['diagnosis_date' => $diagnosisDate],
            );
        }

        return $subjects;
    }

    /**
     * The withdrawn torada, on its service order: the day and where each bull went.
     *
     * @param array<string, mixed> $answer
     * @return list<AiWriteSubject>
     */
    public static function bullsWithdraw(array $answer): array
    {
        if (!($answer['recorded'] ?? false)) {
            return [];
        }

        $moves = array_map(
            static fn (array $bull): string => "{$bull['identification']} a {$bull['destination_batch_name']}",
            $answer['bulls']
        );

        return [new AiWriteSubject(
            AiWriteSubject::SERVICE_ORDER,
            (int) $answer['order_id'],
            (string) $answer['code'],
            sprintf('Toros retirados el %s · %s', self::day((string) $answer['withdrawal_date']), implode(', ', $moves)),
            ['withdrawal_date' => $answer['withdrawal_date'], 'bulls' => $answer['bulls']],
        )];
    }

    /**
     * @param array{order: ServiceOrderEntity, already_closed: bool, continuation_order: ?ServiceOrderEntity, transfer_order: ?TransferOrderEntity, moved_female_ids: int[]} $result
     *
     * @return list<AiWriteSubject>
     */
    public static function serviceOrderClose(array $result): array
    {
        if ($result['already_closed']) {
            return [];
        }

        $order = $result['order'];
        $parts = ['Orden cerrada'];
        $moved = count($result['moved_female_ids']);
        if ($moved > 0) {
            $parts[] = $moved === 1 ? '1 vientre movido' : "{$moved} vientres movidos";
        }
        if ($result['continuation_order'] !== null) {
            $parts[] = 'continúa en ' . $result['continuation_order']->getCode();
        }
        $transferCode = $result['transfer_order']?->getCode();
        if ($transferCode !== null) {
            $parts[] = "traslado {$transferCode}";
        }
        foreach ($result['breeding_steps'] as $step) {
            $parts[] = rtrim($step['message'], '.');
        }

        return [new AiWriteSubject(
            AiWriteSubject::SERVICE_ORDER,
            (int) $order->getId(),
            $order->getCode(),
            implode(' · ', $parts),
            [
                'batch_name' => $order->getServedBatchesLabel(),
                'moved_female_ids' => $result['moved_female_ids'],
                'continuation_order_code' => $result['continuation_order']?->getCode(),
                'transfer_order_code' => $transferCode,
            ],
        )];
    }

    /**
     * An entry order touched through one of its DTEs (loaded, corrected or received): the order is
     * what a person opens; the line says what was done on which DTE.
     *
     * @param array<string, mixed> $details
     * @return list<AiWriteSubject>
     */
    public static function entryOrder(EntryOrderEntity $order, string $summary, array $details): array
    {
        $summary = mb_strlen($summary) > 255 ? mb_substr($summary, 0, 254) . '…' : $summary;

        return [new AiWriteSubject(AiWriteSubject::ENTRY_ORDER, (int) $order->getId(), $order->getCode(), $summary, $details)];
    }

    /** "24/11/2026" from an ISO day. */
    public static function dayOf(string $date): string
    {
        return self::day($date);
    }

    /** @return list<AiWriteSubject> */
    public static function task(TaskEntity $task): array
    {
        $description = $task->getDescription();
        $label = mb_strlen($description) > 60 ? mb_substr($description, 0, 59) . '…' : $description;

        $parts = [self::URGENCY_LABELS[$task->getUrgency()->value] ?? $task->getUrgency()->value];
        if ($task->getAssignee() !== null) {
            $parts[] = 'responsable ' . $task->getAssignee()->name;
        }
        if ($task->getScheduledFor() !== null) {
            $parts[] = 'para el ' . $task->getScheduledFor()->format('d/m/Y');
        }

        return [new AiWriteSubject(AiWriteSubject::TASK, (int) $task->getId(), $label, implode(' · ', $parts), [
            'description' => $description,
            'urgency' => $task->getUrgency()->value,
            'assignee' => $task->getAssignee()?->name,
            'scheduled_for' => $task->getScheduledFor()?->format('Y-m-d'),
        ])];
    }

    private const URGENCY_LABELS = ['not_urgent' => 'No urgente', 'urgent' => 'Urgente', 'very_urgent' => 'Muy urgente'];

    private static function category(?string $name, ?string $subcategory): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        return $subcategory !== null && $subcategory !== '' ? "{$name} ({$subcategory})" : $name;
    }

    /**
     * One subject per mother whose calving was registered now, on its birth order.
     *
     * @param array{recorded: bool, results: list<array<string, mixed>>, orders: list<array<string, mixed>>} $answer
     * @return list<AiWriteSubject>
     */
    public static function births(array $answer): array
    {
        if (!$answer['recorded']) {
            return [];
        }

        $outcomes = ['LIVE' => 'Parió', 'STILLBORN' => 'Nació muerto', 'PERINATAL_DEATH' => 'Murió al pie'];
        $sexes = ['M' => 'macho', 'H' => 'hembra'];
        $codes = implode(', ', array_column($answer['orders'], 'code'));

        return array_map(static function (array $result) use ($outcomes, $sexes, $codes): AiWriteSubject {
            $calf = $result['outcome'] === 'LIVE' && isset($sexes[$result['calf_sex'] ?? ''])
                ? ' ' . $sexes[$result['calf_sex']] . ($result['calf_weight'] !== null ? ' de ' . self::kg((float) $result['calf_weight']) . ' kg' : '')
                : '';

            return new AiWriteSubject(
                AiWriteSubject::CARAVAN,
                (int) $result['caravan_id'],
                (string) $result['identification'],
                sprintf('%s%s el %s · orden %s', $outcomes[$result['outcome']] ?? $result['outcome'], $calf, self::day((string) $result['birth_date']), $codes),
                $result,
            );
        }, $answer['results']);
    }

    /**
     * One subject per calf tagged now: the calf, by its new tag.
     *
     * @param array{recorded: bool, tagged_at: string, results: list<array<string, mixed>>} $answer
     * @return list<AiWriteSubject>
     */
    public static function calfTags(array $answer): array
    {
        if (!$answer['recorded']) {
            return [];
        }

        return array_map(static fn (array $result): AiWriteSubject => new AiWriteSubject(
            AiWriteSubject::CARAVAN,
            (int) $result['calf_id'],
            (string) $result['tag'],
            sprintf('Caravaneada %s · %s el %s', $result['tag'], $result['calf_label'], self::day($answer['tagged_at'])),
            $result + ['tagged_at' => $answer['tagged_at']],
        ), $answer['results']);
    }

    /**
     * One subject per female whose abortion was registered now, with the "pasa a vaca" decision.
     *
     * @param array{recorded: bool, results: list<array<string, mixed>>} $answer
     * @return list<AiWriteSubject>
     */
    public static function abortions(array $answer): array
    {
        if (!$answer['recorded']) {
            return [];
        }

        return array_map(static fn (array $result): AiWriteSubject => new AiWriteSubject(
            AiWriteSubject::CARAVAN,
            (int) $result['caravan_id'],
            (string) $result['identification'],
            sprintf('Aborto el %s%s', self::day((string) $result['aborted_on']), $result['becomes_cow'] === true ? ' · pasa a vaca' : ''),
            $result,
        ), $answer['results']);
    }

    /**
     * One subject per weaned calf: where it went and, when said, its weight and new category.
     *
     * @param array<string, mixed> $answer
     * @return list<AiWriteSubject>
     */
    public static function weanings(array $answer): array
    {
        if (!$answer['recorded']) {
            return [];
        }

        $codes = $answer['order']['code'] ?? implode(', ', array_filter(array_column($answer['orders'] ?? [], 'code')));

        return array_map(static fn (array $result): AiWriteSubject => new AiWriteSubject(
            AiWriteSubject::CARAVAN,
            (int) $result['caravan_id'],
            (string) $result['identification'],
            sprintf(
                'Destete el %s%s%s%s',
                self::day((string) $answer['weaning_date']),
                $codes !== '' ? " · {$codes}" : '',
                $result['new_category_name'] !== null ? " · pasa a {$result['new_category_name']}" : '',
                $result['weight'] !== null ? ' · ' . self::kg((float) $result['weight']) . ' kg' : ''
            ),
            $result,
        ), $answer['results']);
    }

    /**
     * A paddock weighing: one line per batch weighed, with the average of each of its categories, e.g.
     * "Vaca Adulta 448 kg (30 cab.) · Ternero 82 kg (12 cab.) · PS-20261211-0001 en Potrero Norte".
     *
     * @return list<AiWriteSubject>
     */
    public static function paddockWeighing(WeighingOrderEntity $order): array
    {
        $byBatch = [];
        foreach ($order->getMeasure()?->averagesByCategory() ?? [] as $average) {
            $byBatch[(int) $average->batchId][] = $average;
        }

        $subjects = [];
        foreach ($byBatch as $batchId => $averages) {
            $subjects[] = new AiWriteSubject(
                AiWriteSubject::BATCH,
                $batchId,
                (string) $averages[0]->batchName,
                sprintf('%s · %s en %s el %s', self::averages($averages), $order->getCode(), $order->getPaddockName() ?? 'el potrero', self::day($order->getWeighingDate())),
                [
                    'weighing_order_id' => $order->getId(),
                    'code' => $order->getCode(),
                    'paddock' => $order->getPaddockName(),
                    'averages' => array_map(static fn (CategoryAverageWeighing $a): array => [
                        ...self::averageDetail($a),
                        'weighed_together' => $a->weighedTogether,
                    ], $averages),
                ],
            );
        }

        return $subjects;
    }

    /**
     * A batch weighing, e.g. "Vaca Adulta 450 kg (30 cab.) · Ternero · machos 92 kg (6 cab.) · PS-20261217-0001 el 17/12/2026".
     *
     * @return list<AiWriteSubject>
     */
    public static function batchWeighing(WeighingOrderEntity $order): array
    {
        $averages = $order->getMeasure()?->averagesByCategory() ?? [];

        return [new AiWriteSubject(
            AiWriteSubject::BATCH,
            (int) $order->getBatchId(),
            (string) $order->getBatchName(),
            sprintf('%s · %s el %s', self::averages($averages), $order->getCode(), self::day($order->getWeighingDate())),
            [
                'weighing_order_id' => $order->getId(),
                'code' => $order->getCode(),
                'averages' => array_map(self::averageDetail(...), array_values($averages)),
            ],
        )];
    }

    /**
     * A step to Cría dictated from the batch.
     *
     * @param array{recorded: bool, step: ?array<string, mixed>} $answer
     * @return list<AiWriteSubject>
     */
    public static function breedingStep(array $answer): array
    {
        $step = $answer['step'];
        if (!$answer['recorded'] || $step === null) {
            return [];
        }

        return [new AiWriteSubject(AiWriteSubject::BATCH, (int) $step['batch_id'], (string) $step['batch_name'], (string) $step['message'], $step)];
    }

    /** @param CategoryAverageWeighing[] $averages */
    private static function averages(array $averages): string
    {
        return implode(' · ', array_map(
            static fn (CategoryAverageWeighing $a): string => sprintf('%s %s kg (%d cab.)', $a->label(), self::kg($a->averageWeight), $a->headCount),
            $averages
        ));
    }

    /** @return array{category: ?string, sex: ?string, heads: int, average_kg: float} */
    private static function averageDetail(CategoryAverageWeighing $average): array
    {
        return [
            'category' => $average->categoryName,
            'sex' => $average->sex,
            'heads' => $average->headCount,
            'average_kg' => $average->averageWeight,
        ];
    }

    private static function kg(float $weight): string
    {
        return rtrim(rtrim(number_format($weight, 2, ',', '.'), '0'), ',');
    }

    /**
     * One line per batch that changed paddock: "Potrero Sur → Potrero Norte el 08/12/2026".
     *
     * @param list<PaddockMovePreview> $moves
     *
     * @return list<AiWriteSubject>
     */
    public static function paddockMoves(array $moves): array
    {
        return array_map(static function (PaddockMovePreview $move): AiWriteSubject {
            $from = $move->from?->paddockName ?? 'sin potrero';
            $to = $move->to?->name ?? 'sin potrero';

            return new AiWriteSubject(
                AiWriteSubject::BATCH,
                $move->batch->id,
                $move->batch->name,
                sprintf('%s → %s el %s', $from, $to, self::day($move->date)),
                ['from_paddock' => $move->from?->paddockName, 'to_paddock' => $move->to?->name, 'date' => $move->date, 'heads' => $move->batch->heads],
            );
        }, $moves);
    }

    /**
     * An unplanned crossing registered as a service: one subject per order it created.
     *
     * @param array<string, mixed> $answer RegisterServiceFromIncidentByAiUseCase's answer
     * @return list<AiWriteSubject>
     */
    public static function unplannedService(array $answer): array
    {
        if (!($answer['recorded'] ?? false)) {
            return [];
        }

        return array_map(static fn (array $order): AiWriteSubject => new AiWriteSubject(
            AiWriteSubject::SERVICE_ORDER,
            (int) $order['order_id'],
            (string) $order['code'],
            sprintf(
                'Cruce del %s al %s registrado como servicio · %s · %d vientre(s) · toros %s',
                self::day((string) $answer['start_date']),
                self::day((string) $answer['end_date']),
                (string) ($order['batch_name'] ?? 'sin lote'),
                (int) $order['females'],
                implode(', ', $answer['bulls']) ?: '—'
            ),
            ['incident_id' => $answer['incident_id'], 'start_date' => $answer['start_date'], 'end_date' => $answer['end_date'], 'bulls' => $answer['bulls']],
        ), $answer['orders']);
    }

    private static function day(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));

        return $parsed !== false ? $parsed->format('d/m/Y') : $date;
    }
}
