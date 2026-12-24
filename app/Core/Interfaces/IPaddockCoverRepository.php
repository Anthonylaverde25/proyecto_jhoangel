<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\PaddockCoverEntity;

/** What each paddock was used for over time. Every query filters by company explicitly. */
interface IPaddockCoverRepository
{
    /** Every cover of a paddock, newest first; the one with an unknown start is the last. @return list<PaddockCoverEntity> */
    public function ofPaddock(int $paddockId, int $companyId): array;

    /** The current cover of each paddock that has one. @return array<int, PaddockCoverEntity> by paddock id */
    public function currentByPaddock(int $companyId): array;

    /** The cover with its forages. */
    public function create(PaddockCoverEntity $cover): PaddockCoverEntity;

    /** Leaves the cover with exactly the forages given; nothing else of it changes. */
    public function replaceForages(PaddockCoverEntity $cover): PaddockCoverEntity;

    public function close(int $coverId, int $companyId, string $endedOn): void;

    /** Undoes a close: the cover is current again. */
    public function reopen(int $coverId, int $companyId): void;

    public function delete(int $coverId, int $companyId): void;
}
