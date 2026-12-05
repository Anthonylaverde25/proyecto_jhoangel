<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\WeighingOrderEntity;

interface IWeighingOrderRepository
{
    /** Persists a new order with its loads, lines and first history entry; returns it with its id. */
    public function create(WeighingOrderEntity $order, ?int $userId): WeighingOrderEntity;

    /**
     * Persists updates to an existing weighing order (responsibility, notifications, status) and
     * records a history entry when status changed or notes/metadata are provided.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function save(
        WeighingOrderEntity $order,
        ?int $userId,
        ?string $notes = null,
        ?array $metadata = null
    ): WeighingOrderEntity;

    /** Writes back the status of each line: which weight fulfilled it. */
    public function saveAnimalLines(WeighingOrderEntity $order): void;

    public function findById(int $id, int $companyId): ?WeighingOrderEntity;

    /** @return WeighingOrderEntity[] newest first */
    public function findByBatch(int $batchId, int $companyId): array;

    public function lastCodeWithPrefix(string $prefix, int $companyId): ?string;
}
