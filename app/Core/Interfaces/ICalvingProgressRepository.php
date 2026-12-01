<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Read model of a calving season: the pregnant females still to calve, the calvings of a period
 * and the calves still waiting for their tag. One flat row per fact; the summary is built above.
 */
interface ICalvingProgressRepository
{
    /**
     * Every female with a current gestation (alive, of the company), with her due date and the
     * service order that left her pregnant.
     *
     * @return list<array{caravan_id: int, identification: ?string, batch_id: ?int, batch_name: ?string, due_date: ?string, overdue_reported_at: ?string, service_order_code: ?string, service_order_status: ?string}>
     */
    public function pendingFemales(int $companyId, ?int $batchId): array;

    /**
     * Every calving closed in the period (live, stillborn or died at foot; abortions are not
     * calvings), in the batch the mother calved in.
     *
     * @return list<array{gestation_id: int, mother_id: int, mother_identification: ?string, batch_id: ?int, batch_name: ?string, birth_date: string, outcome: string, calf_id: ?int, calf_identification: ?string, calf_sex: ?string}>
     */
    public function calvings(int $companyId, ?int $batchId, string $from, string $to): array;

    /**
     * Calves born alive, still without tag and not dead, in the batch they are in.
     *
     * @return list<array{calf_id: int, label: string, sex: ?string, birth_date: string, mother_identification: ?string, batch_id: ?int, batch_name: ?string}>
     */
    public function untaggedCalves(int $companyId, ?int $batchId): array;
}
