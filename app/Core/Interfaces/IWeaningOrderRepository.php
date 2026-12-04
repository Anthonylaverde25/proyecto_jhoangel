<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\WeaningOrderEntity;

interface IWeaningOrderRepository
{
    /**
     * Persists the order, its destinations and its roll. A history line is written when the order
     * is new, when its status changes, or when `$metadata` is given.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function save(WeaningOrderEntity $order, ?int $actionUserId, ?string $reason = null, ?array $metadata = null): WeaningOrderEntity;

    public function findById(int $id, int $companyId): ?WeaningOrderEntity;

    public function findByCode(string $code, int $companyId): ?WeaningOrderEntity;

    /**
     * @return WeaningOrderEntity[] newest first, without history
     */
    public function list(int $companyId, ?string $status = null, ?string $kind = null): array;

    /**
     * The highest code already issued with this prefix (e.g. "DS-20260928-"), or null.
     */
    public function lastCodeWithPrefix(string $prefix, int $companyId): ?string;

    /**
     * Calves of the list still PENDING in an open weaning order, with that order's code.
     *
     * @param int[] $caravanIds
     * @return array<int, string> caravan id => order code
     */
    public function findCommittedCaravans(array $caravanIds, int $companyId): array;

    /**
     * Each calf of the list that belongs to the company: where it is, its sex, whether it is still
     * nursing, when it was born and whether it has an active castration. What an order is checked
     * against before it commits a calf.
     *
     * @param int[] $caravanIds
     * @return array<int, array{identification: ?string, label: string, death_date: ?string, batch_id: ?int, sex: string, is_nursing: ?bool, birth_date: ?string, is_castrated: bool, category_id: ?int, subcategory_id: ?int}> caravan id => facts (identification null: the calf waits for its tag)
     */
    public function calfFacts(array $caravanIds, int $companyId): array;

    /**
     * Calves with their tag that are no longer at foot and did not die: where they are now and, when the weaning
     * left a movement, its day and the order it was recorded with. What tells a tag said for a
     * weaning that the calf was already weaned.
     *
     * @return list<array{caravan_id: int, identification: string, batch_name: ?string, weaned_on: ?string, order_code: ?string}>
     */
    public function weanedCalves(int $companyId): array;

    /**
     * Calves weaned with the declaration that they were not weighed, weaned on or after $since and
     * with no weighing since their weaning: their weaning weight can still be taken.
     *
     * @return list<array{caravan_id: int, identification: string, sex: ?string, weaned_on: string, order_id: int, order_code: string, batch_id: ?int, batch_name: ?string}>
     */
    public function findPendingWeaningWeights(int $companyId, string $since, ?int $orderId = null): array;
}
