<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Whether the plant is still alive the following year (INDEC, Censo Nacional Agropecuario 2018,
 * glossary): an annual completes its cycle in less than a year. Biennials are perennial here,
 * because they stay in the paddock the year after sowing.
 */
enum ForageLifeCycle: string
{
    case ANNUAL = 'ANNUAL';
    case PERENNIAL = 'PERENNIAL';

    public function label(): string
    {
        return match ($this) {
            self::ANNUAL => 'Anual',
            self::PERENNIAL => 'Perenne',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ANNUAL => 'Dura una temporada; hay que volver a sembrar.',
            self::PERENNIAL => 'Sigue al año siguiente (incluye las bianuales).',
        };
    }
}
