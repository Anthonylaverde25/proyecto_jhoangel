<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\DehorningMethod;
use App\Core\ValueObjects\DehorningRecord;

interface ICaravanDehorningRepository
{
    /**
     * Returns the active (non-voided) dehorning record for each caravan ID provided.
     *
     * @param list<int> $caravanIds
     * @return array<int, DehorningRecord> caravanId => active DehorningRecord
     */
    public function activeByCaravans(array $caravanIds): array;

    /**
     * Persists a dehorning record.
     */
    public function save(
        int $companyId,
        int $caravanId,
        string $dehornedOn,
        ?DehorningMethod $method,
        ?string $notes,
        ?int $categoryId,
        ?int $userId
    ): int;

    /**
     * Finds an active dehorning record by its ID.
     *
     * @return array{
     *     id: int,
     *     company_id: int,
     *     caravan_id: int,
     *     dehorned_on: string,
     *     method: ?DehorningMethod,
     *     notes: ?string,
     *     category_id: ?int,
     *     category_code: ?string,
     *     category_name: ?string
     * }|null
     */
    public function findActive(int $dehorningId): ?array;

    /**
     * Marks an active dehorning as voided.
     */
    public function void(int $dehorningId, ?string $reason, ?int $userId): void;

    /**
     * Living male candidates in a batch across all male life stages without an active dehorning.
     *
     * @return list<array{
     *     id: int,
     *     caravan_number: string,
     *     tag_number: ?string,
     *     category_id: ?int,
     *     category_code: ?string,
     *     category_name: ?string,
     *     birth_date: ?string,
     *     is_nursing: ?bool,
     *     castration_status: ?string,
     *     castration_status_label: ?string
     * }>
     */
    public function candidatesByBatch(int $companyId, int $batchId): array;

    /**
     * Total count of dehorning candidates in a batch.
     */
    public function countCandidatesByBatch(int $companyId, int $batchId): int;
}
