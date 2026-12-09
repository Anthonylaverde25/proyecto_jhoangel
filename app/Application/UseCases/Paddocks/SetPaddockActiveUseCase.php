<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockBatch;

/** Archives or reactivates a paddock. One with batches inside is not archived: move them first. */
final class SetPaddockActiveUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    public function __invoke(int $id, int $companyId, bool $active): PaddockEntity
    {
        $paddock = $this->paddocks->findById($id, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        if (!$active) {
            $inside = $this->paddocks->batchesIn($id, $companyId);
            if ($inside !== []) {
                $names = implode(', ', array_map(fn (PaddockBatch $b) => $b->name, $inside));
                throw PaddockException::on('is_active', "{$paddock->name} tiene lotes adentro ({$names}): movelos antes de archivarlo.");
            }
        }

        return $this->paddocks->save($paddock->withActive($active));
    }
}
