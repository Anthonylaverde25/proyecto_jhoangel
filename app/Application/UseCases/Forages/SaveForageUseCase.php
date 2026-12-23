<?php

declare(strict_types=1);

namespace App\Application\UseCases\Forages;

use App\Core\Entities\ForageEntity;
use App\Core\Enums\ForageFamily;
use App\Core\Enums\ForageLifeCycle;
use App\Core\Exceptions\ForageException;
use App\Core\Interfaces\IForageRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Adds a forage of the company (null id) or corrects one. Its name is unique per company. */
final class SaveForageUseCase
{
    public function __construct(
        private readonly IForageRepository $forages,
    ) {
    }

    public function __invoke(?int $id, int $companyId, string $name, ?string $scientificName, ForageFamily $family, ForageLifeCycle $lifeCycle): ForageEntity
    {
        $forage = $id === null
            ? ForageEntity::draft($companyId, $name, $scientificName, $family, $lifeCycle)
            : $this->existing($id, $companyId)->edited($name, $scientificName, $family, $lifeCycle);

        if ($this->forages->nameTaken($companyId, $forage->name, $id)) {
            throw ForageException::on('name', "Ya hay un forraje llamado {$forage->name}. Si no aparece al elegir, puede estar desactivado.");
        }

        return $id === null ? $this->forages->create($forage) : $this->forages->save($forage);
    }

    private function existing(int $id, int $companyId): ForageEntity
    {
        return $this->forages->findById($id, $companyId) ?? throw new ModelNotFoundException('El forraje no existe.');
    }
}
