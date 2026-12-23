<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\WaterloggingExtent;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Records that a paddock is, or was, under water, or corrects a record: the water spread, went down
 * or is gone. A paddock has one open record at most, and two of them never share a day.
 */
final class SavePaddockWaterloggingUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterloggingRepository $waterloggings,
    ) {
    }

    /** @param int|null $waterloggingId the record to correct; null records a new one */
    public function __invoke(int $paddockId, ?int $waterloggingId, int $companyId, WaterloggingExtent $extent, string $startedOn, ?string $endedOn, ?string $areaHa, ?string $notes, ?int $userId): PaddockWaterloggingEntity
    {
        return DB::transaction(function () use ($paddockId, $waterloggingId, $companyId, $extent, $startedOn, $endedOn, $areaHa, $notes, $userId): PaddockWaterloggingEntity {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $all = $this->waterloggings->ofPaddock($paddockId, $companyId);
            if ($waterloggingId !== null && !in_array($waterloggingId, array_column($all, 'id'), true)) {
                throw new ModelNotFoundException('Ese anegamiento no existe.');
            }
            if ($paddock->kind !== PaddockKind::PASTURE) {
                throw PaddockException::on('extent', "{$paddock->name} es un corral: el anegamiento se carga en los potreros.");
            }
            if (!$paddock->isActive) {
                throw PaddockException::on('extent', "{$paddock->name} está archivado: reactivalo para cargar un anegamiento.");
            }

            $declared = PaddockWaterloggingEntity::declare($waterloggingId, $paddock, $extent, $startedOn, $endedOn, $areaHa, $notes, $userId, now()->toDateString());
            foreach ($all as $other) {
                if ($other->id !== $waterloggingId && $declared->overlaps($other)) {
                    throw $this->overlap($paddock->name, $other);
                }
            }

            return $this->waterloggings->save($declared);
        });
    }

    private function overlap(string $paddock, PaddockWaterloggingEntity $other): PaddockException
    {
        $day = static fn (string $date): string => (new \DateTimeImmutable($date))->format('d/m/Y');

        return PaddockException::on('started_on', $other->endedOn === null
            ? "{$paddock} ya figura anegado desde el {$day($other->startedOn)}: corregí ese registro."
            : "{$paddock} ya tiene un anegamiento del {$day($other->startedOn)} al {$day($other->endedOn)}: las fechas se pisan.");
    }
}
