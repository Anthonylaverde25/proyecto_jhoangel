<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\WaterloggingExtent;
use App\Core\Exceptions\PaddockException;

/**
 * One time a paddock was under water, from the first day with water to the first day without it.
 * Without an end it still is. If the water spreads or goes down, the same record is corrected: it
 * keeps how long the paddock was waterlogged, not each change. Dates are Y-m-d.
 */
final readonly class PaddockWaterloggingEntity
{
    public function __construct(
        public ?int $id,
        public int $companyId,
        public int $paddockId,
        public WaterloggingExtent $extent,
        public string $startedOn,
        public ?string $endedOn,
        /** Hectares under water ("30.00") when it is partial and someone knows them. */
        public ?string $areaHa,
        public ?string $notes,
        public ?int $recordedByUserId,
    ) {
    }

    /** As declared for a paddock, checked on its own; the use case checks it against the others. */
    public static function declare(?int $id, PaddockEntity $paddock, WaterloggingExtent $extent, string $startedOn, ?string $endedOn, ?string $areaHa, ?string $notes, ?int $userId, string $today): self
    {
        $errors = [];
        if ($startedOn > $today) {
            $errors['started_on'] = ['La fecha no puede ser futura.'];
        }
        if ($endedOn !== null && $endedOn > $today) {
            $errors['ended_on'] = ['La fecha no puede ser futura.'];
        } elseif ($endedOn !== null && $endedOn <= $startedOn) {
            $errors['ended_on'] = ['El primer día sin agua tiene que ser posterior al primero con agua.'];
        }

        $area = trim(str_replace(',', '.', (string) $areaHa));
        if ($area !== '') {
            $hectares = is_numeric($area) ? round((float) $area, 2) : 0.0;
            if ($extent === WaterloggingExtent::TOTAL) {
                $errors['area_ha'] = ['Si el potrero está totalmente anegado, no van hectáreas.'];
            } elseif ($hectares <= 0 || $hectares >= 100000000) {
                $errors['area_ha'] = ['Las hectáreas tienen que ser un número mayor que cero.'];
            } elseif ($paddock->areaHa !== null && $hectares >= (float) $paddock->areaHa) {
                $errors['area_ha'] = ["{$paddock->name} tiene ".self::hectares($paddock->areaHa).' ha: si el agua lo tomó todo, elegí «Todo el potrero».'];
            }
        }
        if ($errors !== []) {
            throw PaddockException::many($errors);
        }

        $cleanNotes = trim((string) $notes);

        return new self(
            $id,
            $paddock->companyId,
            (int) $paddock->id,
            $extent,
            $startedOn,
            $endedOn,
            $area === '' ? null : number_format((float) $area, 2, '.', ''),
            $cleanNotes === '' ? null : $cleanNotes,
            $userId,
        );
    }

    public function isOpen(): bool
    {
        return $this->endedOn === null;
    }

    /** Whether the paddock was under water on a day; the day it ends it no longer is. */
    public function standsOn(string $date): bool
    {
        return $this->startedOn <= $date && ($this->endedOn === null || $date < $this->endedOn);
    }

    public function overlaps(self $other): bool
    {
        return ($other->endedOn === null || $this->startedOn < $other->endedOn)
            && ($this->endedOn === null || $other->startedOn < $this->endedOn);
    }

    /** Days it lasted; null while there is still water. */
    public function days(): ?int
    {
        return $this->endedOn === null
            ? null
            : (int) (new \DateTimeImmutable($this->startedOn))->diff(new \DateTimeImmutable($this->endedOn))->days;
    }

    /** "30" or "30,5", as the person reads it. */
    public static function hectares(string $areaHa): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format((float) $areaHa, 2, '.', ''), '0'), '.'));
    }
}
