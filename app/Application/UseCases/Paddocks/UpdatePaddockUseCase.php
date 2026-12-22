<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockKind;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Interfaces\IPaddockRepository;

/** Name, code, hectares, kind and notes of a paddock. Its history is kept: stays point to the same row. */
final class UpdatePaddockUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockUniqueness $uniqueness,
    ) {
    }

    /** `$restTargetGiven` false keeps the rest target as it is: the client did not send it. */
    public function __invoke(int $id, int $companyId, string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes, ?int $restTargetDays = null, bool $restTargetGiven = false): PaddockEntity
    {
        $current = $this->paddocks->findById($id, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
        $paddock = $current->edited($name, $code, $areaHa, $kind, $notes, $restTargetGiven ? $restTargetDays : $current->restTargetDays);
        $this->uniqueness->check($companyId, $paddock->name, $paddock->code, $id);

        return $this->paddocks->save($paddock);
    }
}
