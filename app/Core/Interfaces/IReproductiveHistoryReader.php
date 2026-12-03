<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Read model of a female's reproductive history: every service she was in, with its verdict, and
 * every pregnancy, with how it ended. Company-scoped.
 */
interface IReproductiveHistoryReader
{
    /**
     * Newest first.
     *
     * @return list<array{
     *     date: ?string,
     *     kind: string,
     *     title: string,
     *     detail: ?string,
     *     service_order_id: ?int,
     *     service_order_code: ?string,
     *     gestation_id: ?int,
     *     calf: array{id: int, identification: ?string}|null,
     *     gestation_months: ?float
     * }>
     */
    public function forCaravan(int $caravanId, int $companyId): array;
}
