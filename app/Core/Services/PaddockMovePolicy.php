<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockCoverEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\PaddockLandUse;
use App\Core\Enums\WaterloggingExtent;
use App\Core\Exceptions\PaddockException;
use App\Core\ValueObjects\CoverForage;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * The rules of moving a batch between paddocks (Fase 1). A move records a fact, so co-occupation
 * never stops it: it is shown, and the cases worth a second look become warnings. What does stop it
 * is data that cannot be true: a batch that occupies no place, a date in the future or before the
 * batch entered where it is.
 */
final class PaddockMovePolicy
{
    /**
     * @param list<PaddockBatch> $occupants batches in the target paddock today (the moving one excluded)
     * @param PaddockCoverEntity|null $cover what the target paddock was used for on the day of the move
     * @param PaddockWaterloggingEntity|null $waterlogging the water it had that day
     */
    public function preview(
        PaddockBatch $batch,
        ?BatchPaddockStayEntity $current,
        ?BatchPaddockStayEntity $last,
        ?PaddockEntity $target,
        array $occupants,
        string $date,
        string $today,
        ?PaddockCoverEntity $cover = null,
        ?PaddockWaterloggingEntity $waterlogging = null,
    ): PaddockMovePreview {
        $this->assertBatchCanMove($batch);
        $this->assertDate($date, $today, $current, $last);

        if ($target === null) {
            if ($current === null) {
                throw PaddockException::on('paddock_id', "{$batch->name} no está en ningún potrero.");
            }

            return new PaddockMovePreview($batch, $current, null, $date, [], []);
        }

        if (!$target->isActive) {
            throw PaddockException::on('paddock_id', "{$target->name} está archivado: activalo para usarlo.");
        }
        if ($current !== null && $current->paddockId === $target->id) {
            throw PaddockException::on('paddock_id', "{$batch->name} ya está en {$target->name}.");
        }

        return new PaddockMovePreview($batch, $current, $target, $date, $occupants, $this->warnings($batch, $target, $occupants, $cover, $waterlogging));
    }

    private function assertBatchCanMove(PaddockBatch $batch): void
    {
        if ($batch->isExternal) {
            throw PaddockException::on('batch_id', "{$batch->name} es un lote externo: recibe potrero cuando sus animales entran a un lote propio.");
        }
        if (!$batch->canOccupyAPaddock()) {
            throw PaddockException::on('batch_id', "{$batch->name} es un lote del sistema y no ocupa un lugar físico.");
        }
        if (!$batch->isActive) {
            throw PaddockException::on('batch_id', "{$batch->name} está inactivo.");
        }
    }

    private function assertDate(string $date, string $today, ?BatchPaddockStayEntity $current, ?BatchPaddockStayEntity $last): void
    {
        if ($date > $today) {
            throw PaddockException::on('date', 'La fecha no puede ser futura: registrá el movimiento cuando ocurra.');
        }
        if ($current !== null) {
            $current->assertCanCloseOn($date);

            return;
        }
        if ($last !== null && $last->leftOn !== null && $date < $last->leftOn) {
            $left = \DateTimeImmutable::createFromFormat('Y-m-d', $last->leftOn)?->format('d/m/Y') ?? $last->leftOn;
            $paddock = $last->paddockName ?? 'su último potrero';
            throw PaddockException::on('date', "La fecha no puede ser anterior al {$left}, cuando el lote salió de {$paddock}.");
        }
    }

    /**
     * @param list<PaddockBatch> $occupants
     * @return list<string>
     */
    private function warnings(PaddockBatch $batch, PaddockEntity $target, array $occupants, ?PaddockCoverEntity $cover, ?PaddockWaterloggingEntity $waterlogging): array
    {
        $warnings = [];

        // First: with water on the ground, whether the batch goes in at all is the question. A pen has none recorded.
        if ($waterlogging !== null && $target->kind === PaddockKind::PASTURE) {
            $warnings[] = $this->waterloggingWarning($target, $waterlogging);
        }

        if ($cover?->landUse === PaddockLandUse::CROP) {
            $plants = implode(', ', array_map(static fn (CoverForage $f): string => $f->name, $cover->forages));
            $warnings[] = "{$target->name} tiene un cultivo para cosecha" . ($plants !== '' ? " ({$plants})" : '') . ': los animales se lo van a comer.';
        }

        $quarantined = array_values(array_filter($occupants, fn (PaddockBatch $b) => $b->isQuarantine()));
        if ($quarantined !== []) {
            $names = implode(', ', array_map(fn (PaddockBatch $b) => $b->name, $quarantined));
            $warnings[] = "{$target->name} tiene un lote en cuarentena ({$names}): {$batch->name} rompería su aislamiento.";
        } elseif ($batch->isQuarantine() && $occupants !== []) {
            $warnings[] = "{$batch->name} está en cuarentena y {$target->name} ya tiene otros lotes: no quedaría aislado.";
        }

        if ($target->kind === PaddockKind::PEN && $batch->isConfined === false) {
            $warnings[] = "{$target->name} es un corral y {$batch->name} es un lote a pasto: sigue a pasto, el encierre no cambia su sistema de manejo.";
        }

        return $warnings;
    }

    private function waterloggingWarning(PaddockEntity $target, PaddockWaterloggingEntity $waterlogging): string
    {
        $since = (new \DateTimeImmutable($waterlogging->startedOn))->format('d/m/Y');
        $verb = $waterlogging->isOpen() ? 'está' : 'estaba ese día';
        if ($waterlogging->extent === WaterloggingExtent::TOTAL) {
            return "{$target->name} {$verb} totalmente anegado, desde el {$since}.";
        }
        $area = match (true) {
            $waterlogging->areaHa === null => '',
            $target->areaHa === null => ': '.PaddockWaterloggingEntity::hectares($waterlogging->areaHa).' ha con agua',
            default => ': '.PaddockWaterloggingEntity::hectares($waterlogging->areaHa).' de '.PaddockWaterloggingEntity::hectares($target->areaHa).' ha con agua',
        };

        return "{$target->name} {$verb} anegado en parte, desde el {$since}{$area}.";
    }
}
