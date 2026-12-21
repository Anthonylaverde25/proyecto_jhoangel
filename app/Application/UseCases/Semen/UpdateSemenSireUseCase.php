<?php

declare(strict_types=1);

namespace App\Application\UseCases\Semen;

use App\Application\DTOs\Semen\SemenSireDTO;
use App\Application\UseCases\Caravans\RecalculateBreedCompositionUseCase;
use App\Core\Entities\SemenSireEntity;
use App\Core\Interfaces\ISemenSireRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Edits a sire; an own bull keeps its caravan, name and breed (SS2). Correcting the breed of an
 * outside sire recalculates the calves it passed it on to (3.7, DU6).
 */
final class UpdateSemenSireUseCase
{
    public function __construct(
        private readonly ISemenSireRepository $sires,
        private readonly SemenSireFactory $factory,
        private readonly RecalculateBreedCompositionUseCase $recalculateBreed,
    ) {
    }

    public function __invoke(int $id, SemenSireDTO $dto, int $companyId): SemenSireEntity
    {
        $current = $this->sires->findById($id, $companyId) ?? throw new ModelNotFoundException("Semen sire {$id} not found.");

        return DB::transaction(function () use ($dto, $companyId, $current): SemenSireEntity {
            $saved = $this->sires->save($this->factory->build($dto, $companyId, $current));

            // An own bull's semen follows the bull (D16): only an outside sire passes on its own breed.
            if ($saved->caravanId === null && $saved->breedId !== $current->breedId) {
                $this->recalculateBreed->afterSemenSireCorrection((int) $saved->id, $companyId);
            }

            return $saved;
        });
    }
}
