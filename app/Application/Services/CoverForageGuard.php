<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IForageRepository;
use App\Core\ValueObjects\CoverForage;

/**
 * The plants of a paddock's use come from its company's list. A switched-off forage is accepted: the
 * paddock may have had it before.
 */
final class CoverForageGuard
{
    public function __construct(private readonly IForageRepository $forages)
    {
    }

    /** @param list<CoverForage> $forages */
    public function assertInList(array $forages, int $companyId): void
    {
        $ids = array_map(static fn (CoverForage $f): int => $f->forageId, $forages);
        if ($ids !== [] && array_diff($ids, $this->forages->existingIds($ids, $companyId)) !== []) {
            throw PaddockException::on('forages', 'Uno de los forrajes no está en la lista de la empresa.');
        }
    }
}
