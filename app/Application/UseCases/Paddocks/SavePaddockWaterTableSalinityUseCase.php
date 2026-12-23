<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterTableSalinityEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableSalinityRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Records how salty the water table of a paddock was, or corrects a sample. One per paddock and day. */
final class SavePaddockWaterTableSalinityUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableSalinityRepository $samples,
    ) {
    }

    /** @param int|null $sampleId the sample to correct; null records a new one */
    public function __invoke(int $paddockId, ?int $sampleId, int $companyId, string $sampledOn, string $salinityDsM, ?string $notes, ?int $userId): PaddockWaterTableSalinityEntity
    {
        return DB::transaction(function () use ($paddockId, $sampleId, $companyId, $sampledOn, $salinityDsM, $notes, $userId): PaddockWaterTableSalinityEntity {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $all = $this->samples->ofPaddock($paddockId, $companyId);
            if ($sampleId !== null && !in_array($sampleId, array_column($all, 'id'), true)) {
                throw new ModelNotFoundException('Esa medición no existe.');
            }
            if ($paddock->kind !== PaddockKind::PASTURE) {
                throw PaddockException::on('salinity_ds_m', "{$paddock->name} es un corral: la napa se carga en los potreros.");
            }
            if (!$paddock->isActive) {
                throw PaddockException::on('salinity_ds_m', "{$paddock->name} está archivado: reactivalo para cargar la napa.");
            }

            $declared = PaddockWaterTableSalinityEntity::declare($sampleId, $paddock, $sampledOn, $salinityDsM, $notes, $userId, now()->toDateString());
            foreach ($all as $other) {
                if ($other->id !== $sampleId && $other->sampledOn === $declared->sampledOn) {
                    $day = (new \DateTimeImmutable($other->sampledOn))->format('d/m/Y');

                    throw PaddockException::on('sampled_on', "{$paddock->name} ya tiene una salinidad del {$day}: corregí esa.");
                }
            }

            return $this->samples->save($declared);
        });
    }
}
