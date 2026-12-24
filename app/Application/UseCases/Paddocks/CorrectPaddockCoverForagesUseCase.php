<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\CoverForageGuard;
use App\Core\Entities\PaddockCoverEntity;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\CoverForage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Corrects which plants the current use of a paddock has, without closing it: one that was missing,
 * one loaded by mistake, a sowing date. The paddock did not change, so its history does not either.
 */
final class CorrectPaddockCoverForagesUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockCoverRepository $covers,
        private readonly CoverForageGuard $forages,
    ) {
    }

    /** @param list<CoverForage> $forages the whole list the use is left with */
    public function __invoke(int $paddockId, int $coverId, int $companyId, array $forages): PaddockCoverEntity
    {
        return DB::transaction(function () use ($paddockId, $coverId, $companyId, $forages): PaddockCoverEntity {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $cover = $this->cover($paddockId, $coverId, $companyId);
            if (!$paddock->isActive) {
                throw PaddockException::on('forages', "{$paddock->name} está archivado: reactivalo para corregir sus plantas.");
            }
            $corrected = $cover->withForages($forages, now()->toDateString());
            $this->forages->assertInList($forages, $companyId);

            return $this->covers->replaceForages($corrected);
        });
    }

    private function cover(int $paddockId, int $coverId, int $companyId): PaddockCoverEntity
    {
        foreach ($this->covers->ofPaddock($paddockId, $companyId) as $cover) {
            if ($cover->id === $coverId) {
                return $cover;
            }
        }

        throw new ModelNotFoundException('Ese uso del potrero no existe.');
    }
}
