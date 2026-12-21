<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockBoundaryRepository;
use App\Core\Interfaces\IPaddockRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Removes a paddock's outline by closing its current version: the paddock stays, without a drawing,
 * and the history is kept. Without an outline there is nothing to do (DI7).
 */
final class RemovePaddockBoundaryUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockBoundaryRepository $boundaries,
    ) {
    }

    public function __invoke(int $paddockId, int $companyId): void
    {
        DB::transaction(function () use ($paddockId, $companyId): void {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if (!$paddock->isActive) {
                throw PaddockException::on('geometry', 'El potrero está archivado: reactivalo para cambiar su contorno.');
            }

            $current = $this->boundaries->currentOf($paddockId, $companyId);
            if ($current !== null) {
                $this->boundaries->supersede($current->superseded(new \DateTimeImmutable()));
            }
        });
    }
}
