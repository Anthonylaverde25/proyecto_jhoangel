<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\ForageEntity;

/** The company's forage list. Every query filters by company explicitly. */
interface IForageRepository
{
    public function findById(int $id, int $companyId): ?ForageEntity;

    /** Active ones first, then by name. @return list<ForageEntity> */
    public function findAll(int $companyId, bool $onlyActive = false): array;

    /**
     * Which of these ids belong to the company.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function existingIds(array $ids, int $companyId): array;

    public function create(ForageEntity $forage): ForageEntity;

    public function save(ForageEntity $forage): ForageEntity;

    public function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool;
}
