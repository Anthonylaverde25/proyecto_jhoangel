<?php

declare(strict_types=1);

namespace App\Application\UseCases\Forages;

use App\Core\Entities\ForageEntity;
use App\Core\Interfaces\IForageRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Switches a forage on or off for the selectors. One in use can be switched off too: the paddocks
 * that have it keep it.
 */
final class SetForageActiveUseCase
{
    public function __construct(
        private readonly IForageRepository $forages,
    ) {
    }

    public function __invoke(int $id, int $companyId, bool $active): ForageEntity
    {
        $forage = $this->forages->findById($id, $companyId) ?? throw new ModelNotFoundException('El forraje no existe.');

        return $this->forages->save($forage->withActive($active));
    }
}
