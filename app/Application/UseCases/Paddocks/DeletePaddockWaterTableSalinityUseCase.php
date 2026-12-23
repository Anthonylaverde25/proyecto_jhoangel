<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableSalinityRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Takes out a salinity sample recorded by mistake. */
final class DeletePaddockWaterTableSalinityUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableSalinityRepository $samples,
    ) {
    }

    public function __invoke(int $paddockId, int $sampleId, int $companyId): void
    {
        DB::transaction(function () use ($paddockId, $sampleId, $companyId): void {
            $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if (!in_array($sampleId, array_column($this->samples->ofPaddock($paddockId, $companyId), 'id'), true)) {
                throw new ModelNotFoundException('Esa medición no existe.');
            }

            $this->samples->delete($sampleId, $companyId);
        });
    }
}
