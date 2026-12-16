<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Why a female of a service has no diagnosis of her own in it. The producer declares the first
 * three; the last two are facts recorded in another order, written by the system.
 */
enum NotDiagnosedReason: string
{
    case NOT_GATHERED = 'NOT_GATHERED';
    case NOT_FOUND = 'NOT_FOUND';
    case OTHER = 'OTHER';
    case CHECKED_IN_OTHER_ORDER = 'CHECKED_IN_OTHER_ORDER';
    case PREGNANT_BEFORE_SERVICE = 'PREGNANT_BEFORE_SERVICE';

    /** @return list<self> the ones a person can declare */
    public static function declarable(): array
    {
        return [self::NOT_GATHERED, self::NOT_FOUND, self::OTHER];
    }

    /** Her verdict was recorded in another order, and counts there. */
    public function countsInOtherOrder(): bool
    {
        return $this === self::CHECKED_IN_OTHER_ORDER || $this === self::PREGNANT_BEFORE_SERVICE;
    }

    public function label(): string
    {
        return match ($this) {
            self::NOT_GATHERED => 'No bajó a manga',
            self::NOT_FOUND => 'No se encontró',
            self::OTHER => 'Otro motivo',
            self::CHECKED_IN_OTHER_ORDER => 'Se tactó en otra orden',
            self::PREGNANT_BEFORE_SERVICE => 'Ya estaba preñada al empezar',
        };
    }
}
