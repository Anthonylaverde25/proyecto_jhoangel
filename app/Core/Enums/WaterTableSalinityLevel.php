<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The range the salinity of a water table falls in, by its electrical conductivity in dS/m. It is read
 * from the measured value and never stored, so correcting a limit here corrects every sample.
 *
 * It describes the water, not the paddock: what a pasture stands is measured in the soil, and depends
 * on more than this. Limits from SOURCE.
 */
enum WaterTableSalinityLevel: string
{
    public const SOURCE = 'Universidad Nacional de Río Cuarto, 2020';

    /** From this value the water can salt the soil. */
    private const MEDIUM_FROM = 2;

    /** Up to this value, included, it is still medium. */
    private const MEDIUM_UP_TO = 12;

    case LOW = 'LOW';
    case MEDIUM = 'MEDIUM';
    case HIGH = 'HIGH';

    public static function fromValue(float $dsPerMetre): self
    {
        return match (true) {
            $dsPerMetre < self::MEDIUM_FROM => self::LOW,
            $dsPerMetre <= self::MEDIUM_UP_TO => self::MEDIUM,
            default => self::HIGH,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::LOW => 'Poca sal',
            self::MEDIUM => 'Puede salar el suelo',
            self::HIGH => 'Muy salada',
        };
    }

    /** The values it covers, as told to the user. */
    public function range(): string
    {
        return match ($this) {
            self::LOW => 'Menos de ' . self::MEDIUM_FROM . ' dS/m',
            self::MEDIUM => 'De ' . self::MEDIUM_FROM . ' a ' . self::MEDIUM_UP_TO . ' dS/m',
            self::HIGH => 'Más de ' . self::MEDIUM_UP_TO . ' dS/m',
        };
    }
}
