<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterTableReadingEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Records how deep the water table of a paddock was, or corrects a reading. One per paddock and day. */
final class SavePaddockWaterTableReadingUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableRepository $readings,
    ) {
    }

    /** @param int|null $readingId the reading to correct; null records a new one */
    public function __invoke(int $paddockId, ?int $readingId, int $companyId, string $measuredOn, string $depthM, ?string $notes, ?int $userId): PaddockWaterTableReadingEntity
    {
        return DB::transaction(function () use ($paddockId, $readingId, $companyId, $measuredOn, $depthM, $notes, $userId): PaddockWaterTableReadingEntity {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $all = $this->readings->ofPaddock($paddockId, $companyId);
            if ($readingId !== null && !in_array($readingId, array_column($all, 'id'), true)) {
                throw new ModelNotFoundException('Esa medición no existe.');
            }
            if ($paddock->kind !== PaddockKind::PASTURE) {
                throw PaddockException::on('depth_m', "{$paddock->name} es un corral: la napa se carga en los potreros.");
            }
            if (!$paddock->isActive) {
                throw PaddockException::on('depth_m', "{$paddock->name} está archivado: reactivalo para cargar la napa.");
            }

            $declared = PaddockWaterTableReadingEntity::declare($readingId, $paddock, $measuredOn, $depthM, $notes, $userId, now()->toDateString());
            foreach ($all as $other) {
                if ($other->id !== $readingId && $other->measuredOn === $declared->measuredOn) {
                    $day = (new \DateTimeImmutable($other->measuredOn))->format('d/m/Y');

                    throw PaddockException::on('measured_on', "{$paddock->name} ya tiene una medición del {$day}: corregí esa.");
                }
            }

            return $this->readings->save($declared);
        });
    }
}
