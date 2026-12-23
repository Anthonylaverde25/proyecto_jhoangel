<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Exceptions\PaddockException;

/**
 * How deep the water table (napa) of a paddock was on one day: metres from the ground down to the
 * water. Zero is water at the surface. The date is Y-m-d.
 */
final readonly class PaddockWaterTableReadingEntity
{
    /** From here on it is surely centimetres typed as metres (235 for 2,35). */
    private const TOO_DEEP_M = 100;

    public function __construct(
        public ?int $id,
        public int $companyId,
        public int $paddockId,
        public string $measuredOn,
        /** Metres, "2.35". */
        public string $depthM,
        public ?string $notes,
        public ?int $recordedByUserId,
    ) {
    }

    /** As declared for a paddock, checked on its own; the use case checks it against the others. */
    public static function declare(?int $id, PaddockEntity $paddock, string $measuredOn, string $depthM, ?string $notes, ?int $userId, string $today): self
    {
        $errors = [];
        if ($measuredOn > $today) {
            $errors['measured_on'] = ['La fecha no puede ser futura.'];
        }

        $depth = trim(str_replace(',', '.', $depthM));
        if (!is_numeric($depth) || (float) $depth < 0) {
            $errors['depth_m'] = ['La profundidad tiene que ser un número, en metros: por ejemplo 2,35.'];
        } elseif ((float) $depth >= self::TOO_DEEP_M) {
            $errors['depth_m'] = ['La profundidad va en metros, no en centímetros: por ejemplo 2,35.'];
        }
        if ($errors !== []) {
            throw PaddockException::many($errors);
        }

        $cleanNotes = trim((string) $notes);

        return new self(
            $id,
            $paddock->companyId,
            (int) $paddock->id,
            $measuredOn,
            number_format((float) $depth, 2, '.', ''),
            $cleanNotes === '' ? null : $cleanNotes,
            $userId,
        );
    }

    /** Centimetres the water rose since an earlier reading; negative when it went down. */
    public function riseSinceCm(self $earlier): int
    {
        return (int) round(((float) $earlier->depthM - (float) $this->depthM) * 100);
    }
}
