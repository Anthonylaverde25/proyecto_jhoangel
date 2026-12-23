<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Takes out a waterlogging recorded by mistake. When the water is gone it is ended, not deleted. */
final class DeletePaddockWaterloggingUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterloggingRepository $waterloggings,
    ) {
    }

    public function __invoke(int $paddockId, int $waterloggingId, int $companyId): void
    {
        DB::transaction(function () use ($paddockId, $waterloggingId, $companyId): void {
            $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if (!in_array($waterloggingId, array_column($this->waterloggings->ofPaddock($paddockId, $companyId), 'id'), true)) {
                throw new ModelNotFoundException('Ese anegamiento no existe.');
            }

            $this->waterloggings->delete($waterloggingId, $companyId);
        });
    }
}
