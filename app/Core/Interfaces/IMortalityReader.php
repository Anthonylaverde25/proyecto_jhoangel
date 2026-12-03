<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Read model of mortality: one row per registered death, with the cause and the batch (and its
 * activity) the animal died from, plus the live heads of today as the base of a rate. Company-scoped.
 */
interface IMortalityReader
{
    /**
     * Deaths between two dates (inclusive), newest first.
     *
     * @return list<array{
     *     death_id: int,
     *     caravan_id: int,
     *     identification: ?string,
     *     sex: ?string,
     *     category_name: ?string,
     *     age_months: ?int,
     *     death_date: string,
     *     cause_id: int,
     *     cause_name: ?string,
     *     batch_id: ?int,
     *     batch_name: ?string,
     *     activity_name: ?string,
     *     observations: ?string,
     *     source: string
     * }>
     */
    public function deaths(int $companyId, ?string $from, ?string $to, ?int $batchId, ?int $causeId): array;

    /**
     * Live own heads today, in total and in each of the given batches.
     *
     * @param list<int> $batchIds
     * @return array{total: int, by_batch: array<int, int>}
     */
    public function liveHeads(int $companyId, array $batchIds): array;
}
