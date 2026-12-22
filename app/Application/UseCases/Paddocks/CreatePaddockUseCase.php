<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Interfaces\IPaddockRepository;

/** A new, active paddock or pen of the company (P10). */
final class CreatePaddockUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockUniqueness $uniqueness,
    ) {
    }

    public function __invoke(int $companyId, string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes, ?int $restTargetDays = null): PaddockEntity
    {
        $paddock = PaddockEntity::draft($companyId, $name, $code, $areaHa, $kind, $notes, $restTargetDays);
        $this->uniqueness->check($companyId, $paddock->name, $paddock->code);

        return $this->paddocks->create($paddock);
    }
}
