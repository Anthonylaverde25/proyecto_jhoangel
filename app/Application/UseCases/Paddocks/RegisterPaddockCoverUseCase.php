<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\PaddockLandUse;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IForageRepository;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Services\PaddockCoverTimeline;
use App\Core\ValueObjects\CoverForage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Records what a paddock is used for since a day, with its forages. The current use, if any, ends
 * that same day. With an end date it is a past one, added to the history. A switched-off forage is
 * accepted: the paddock may have had it before.
 */
final class RegisterPaddockCoverUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockCoverRepository $covers,
        private readonly IForageRepository $forages,
        private readonly PaddockCoverTimeline $timeline,
    ) {
    }

    /** @param list<CoverForage> $forages */
    public function __invoke(int $paddockId, int $companyId, PaddockLandUse $landUse, ?string $startedOn, ?string $endedOn, ?string $notes, array $forages, ?int $userId): PaddockCoverEntity
    {
        $cover = PaddockCoverEntity::declare($companyId, $paddockId, $landUse, $startedOn, $endedOn, $notes, $userId, $forages, now()->toDateString());

        return DB::transaction(function () use ($cover): PaddockCoverEntity {
            $paddock = $this->paddocks->findForUpdate($cover->paddockId, $cover->companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if ($paddock->kind !== PaddockKind::PASTURE) {
                throw PaddockException::on('land_use', "{$paddock->name} es un corral: el uso se carga en los potreros.");
            }
            if (!$paddock->isActive) {
                throw PaddockException::on('land_use', "{$paddock->name} está archivado: reactivalo para cargar su uso.");
            }
            $this->checkForages($cover);

            $closes = $this->timeline->place($cover, $this->covers->ofPaddock($cover->paddockId, $cover->companyId));
            if ($closes !== null) {
                $this->covers->close((int) $closes->id, $cover->companyId, (string) $cover->startedOn);
            }

            return $this->covers->create($cover);
        });
    }

    private function checkForages(PaddockCoverEntity $cover): void
    {
        $ids = array_map(static fn (CoverForage $f): int => $f->forageId, $cover->forages);
        if ($ids !== [] && array_diff($ids, $this->forages->existingIds($ids, $cover->companyId)) !== []) {
            throw PaddockException::on('forages', 'Uno de los forrajes no está en la lista de la empresa.');
        }
    }
}
