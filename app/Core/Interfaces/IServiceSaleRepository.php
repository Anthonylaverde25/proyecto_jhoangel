<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * What a sale needs to know about the services its animals take part in: bulls working or planned
 * in an order, and females still exposed to bulls.
 */
interface IServiceSaleRepository
{
    /**
     * Bulls still in an order that has not ended: working in a running service (APPROVED) or
     * planned for one (PLANNED, DRAFT). Null ids: every such bull of the company.
     *
     * @param list<int>|null $caravanIds
     * @return list<array{caravan_id: int, identification: string, row_id: int, order_id: int, order_code: string, order_status: string, insemination: bool, joined_at: ?string, paddock: ?string}>
     */
    public function bullsInOrders(?array $caravanIds, int $companyId): array;

    /** @return list<int> caravan ids of the bulls still active in the order */
    public function activeBullIds(int $orderId): array;

    /**
     * Females exposed today in a running service.
     *
     * @param list<int> $caravanIds
     * @return list<array{caravan_id: int, identification: string, order_id: int, order_code: string, reproductive_status: ?string}>
     */
    public function exposedFemales(array $caravanIds): array;

    /** The paddock where the order serves today, if recorded. */
    public function currentPaddockOf(int $orderId): ?string;

    /** Females of the order still exposed to its bulls. */
    public function openExposureCount(int $orderId): int;

    /**
     * Ends the stays of sold bulls in their orders on the sale date.
     *
     * @param list<int> $rowIds service order male rows
     */
    public function markSold(array $rowIds, string $date, string $saleCode): void;
}
