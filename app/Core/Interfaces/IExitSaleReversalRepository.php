<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * What a sale wrote outside its own order, read and undone when the sale is voided (the animals
 * go back as if they had never left). Every method works on what the sale itself wrote, found by
 * the animal and the day it left.
 */
interface IExitSaleReversalRepository
{
    /**
     * The last movement of each animal: one still sitting where the sale put it has the sale's
     * movement as its last one.
     *
     * @param list<int> $caravanIds
     * @return array<int, int> caravan id => movement id
     */
    public function lastMovementIds(array $caravanIds): array;

    /**
     * Pregnancies the sale closed ("Vendida preñada" on the day it left).
     *
     * @param array<int, string> $exitDates caravan id => Y-m-d
     * @return array<int, int> caravan id => gestation id
     */
    public function pregnanciesClosedBySale(array $exitDates): array;

    public function reopenPregnancy(int $gestationId): void;

    /**
     * Animals that were nursing and stopped because they left (the calf sold with or without its mother).
     *
     * @param array<int, string> $exitDates caravan id => Y-m-d
     * @return list<int> caravan ids
     */
    public function nursingEndedBySale(array $exitDates): array;

    /**
     * Calves that stayed when their mother was sold and were weaned that day by the sale: weaned on
     * the day she left, with no weaning type, still alive and in the herd.
     *
     * @param array<int, string> $motherExitDates mother caravan id => Y-m-d
     * @return list<int> calf caravan ids
     */
    public function calvesWeanedBySale(array $motherExitDates): array;

    /** @param list<int> $caravanIds */
    public function restoreNursing(array $caravanIds): void;

    /**
     * Service exposures the sale closed, with their order.
     *
     * @param array<int, string> $exitDates caravan id => Y-m-d
     * @return list<array{id: int, female_id: int, order_id: int, order_code: string, order_status: string, bulls_out_on: ?string}>
     */
    public function exposuresClosedBySale(array $exitDates): array;

    /**
     * Puts the female back in the order: exposed until $until (null while the bulls are still in)
     * and still waiting for her verdict.
     */
    public function restoreExposure(int $exposureId, ?string $until, ?string $exitReason): void;

    /** Removes the weighing of the load and leaves the latest one left as the current weight. */
    public function removeWeighing(int $weightId, int $caravanId): void;

    /** @param list<int> $caravanIds */
    public function clearExitWeight(array $caravanIds): void;

    /**
     * Bulls the sale took out of a service or a plan ("Vendido", with the sale's code).
     *
     * @param list<int> $caravanIds
     * @return list<array{row_id: int, caravan_id: int, order_id: int, order_code: string, order_status: string}>
     */
    public function bullsSoldBy(array $caravanIds, string $saleCode): array;

    /** The bull back in his order: active again, or with his stay ended on the sale date. */
    public function restoreBull(int $rowId, bool $active): void;

    /**
     * Served batches the sale left without females, stopped that day.
     *
     * @param array<int, string> $batchDates batch id => Y-m-d
     * @return list<array{id: int, order_id: int, order_code: string, order_status: string}>
     */
    public function batchesStoppedBySale(array $batchDates): array;

    public function reopenServedBatch(int $rowId): void;
}
