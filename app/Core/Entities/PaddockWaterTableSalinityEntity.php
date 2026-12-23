<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\WaterTableSalinityLevel;
use App\Core\Exceptions\PaddockException;

/**
 * How salty the water table (napa) of a paddock was on one day: the electrical conductivity of a sample
 * of its water, in dS/m. The date is the day the water was drawn, Y-m-d.
 */
final readonly class PaddockWaterTableSalinityEntity
{
    /** From here on it is surely µS/cm typed as dS/m (1800 for 1,8): sea water is about 50. */
    private const TOO_SALTY_DS_M = 100;

    public function __construct(
        public ?int $id,
        public int $companyId,
        public int $paddockId,
        public string $sampledOn,
        /** dS/m, "1.80". */
        public string $salinityDsM,
        public ?string $notes,
        public ?int $recordedByUserId,
    ) {
    }

    /** As declared for a paddock, checked on its own; the use case checks it against the others. */
    public static function declare(?int $id, PaddockEntity $paddock, string $sampledOn, string $salinityDsM, ?string $notes, ?int $userId, string $today): self
    {
        $errors = [];
        if ($sampledOn > $today) {
            $errors['sampled_on'] = ['La fecha no puede ser futura.'];
        }

        $salinity = trim(str_replace(',', '.', $salinityDsM));
        if (!is_numeric($salinity) || (float) $salinity < 0) {
            $errors['salinity_ds_m'] = ['La salinidad tiene que ser un número, en dS/m: por ejemplo 1,8.'];
        } elseif ((float) $salinity >= self::TOO_SALTY_DS_M) {
            $errors['salinity_ds_m'] = ['La salinidad va en dS/m. Si el análisis viene en µS/cm, dividilo por 1000: 1800 µS/cm son 1,8 dS/m.'];
        }
        if ($errors !== []) {
            throw PaddockException::many($errors);
        }

        $cleanNotes = trim((string) $notes);

        return new self(
            $id,
            $paddock->companyId,
            (int) $paddock->id,
            $sampledOn,
            number_format((float) $salinity, 2, '.', ''),
            $cleanNotes === '' ? null : $cleanNotes,
            $userId,
        );
    }

    public function level(): WaterTableSalinityLevel
    {
        return WaterTableSalinityLevel::fromValue((float) $this->salinityDsM);
    }
}
