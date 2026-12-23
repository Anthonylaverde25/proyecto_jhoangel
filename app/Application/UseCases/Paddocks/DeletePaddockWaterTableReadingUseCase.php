<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Takes out a reading recorded by mistake. */
final class DeletePaddockWaterTableReadingUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableRepository $readings,
    ) {
    }

    public function __invoke(int $paddockId, int $readingId, int $companyId): void
    {
        DB::transaction(function () use ($paddockId, $readingId, $companyId): void {
            $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if (!in_array($readingId, array_column($this->readings->ofPaddock($paddockId, $companyId), 'id'), true)) {
                throw new ModelNotFoundException('Esa medición no existe.');
            }

            $this->readings->delete($readingId, $companyId);
        });
    }
}
