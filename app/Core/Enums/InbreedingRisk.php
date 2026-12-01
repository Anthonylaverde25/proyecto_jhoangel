<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Zootechnical inbreeding risk classification based on Wright's Fx thresholds.
 * Single source of truth consumed across backend, AI/MCP tools, and SPA.
 */
enum InbreedingRisk: string
{
    case UNKNOWN = 'UNKNOWN';
    case PENDING_PATERNITY = 'PENDING_PATERNITY';
    case NONE = 'NONE';
    case VERY_LOW = 'VERY_LOW';
    case MODERATE = 'MODERATE';
    case HIGH = 'HIGH';
    case CRITICAL = 'CRITICAL';

    public static function fromCoefficient(
        ?float $fPercent,
        bool $hasBothParents,
        bool $hasPendingPaternity = false,
    ): self {
        if ($hasPendingPaternity) {
            return self::PENDING_PATERNITY;
        }

        if (!$hasBothParents || $fPercent === null) {
            return self::UNKNOWN;
        }

        if ($fPercent <= 0.000001) {
            return self::NONE;
        }

        if ($fPercent <= 3.125) {
            return self::VERY_LOW;
        }

        if ($fPercent <= 6.25) {
            return self::MODERATE;
        }

        if ($fPercent <= 12.5) {
            return self::HIGH;
        }

        return self::CRITICAL;
    }

    public function riskLabel(?float $fPercent = null): string
    {
        $formatted = $fPercent !== null ? $this->formatPercent($fPercent) : null;

        return match ($this) {
            self::UNKNOWN => 'Sin datos (pedigrí incompleto)',
            self::PENDING_PATERNITY => 'Paternidad pendiente',
            self::NONE => '0.0% — Exogamia',
            self::VERY_LOW => $formatted !== null ? "{$formatted}% — Muy bajo (seguro)" : 'Muy bajo (seguro)',
            self::MODERATE => $formatted !== null ? "{$formatted}% — Moderado (primos)" : 'Moderado (primos)',
            self::HIGH => $formatted !== null ? "{$formatted}% — Alto (parentesco cercano)" : 'Alto (parentesco cercano)',
            self::CRITICAL => $formatted !== null ? "{$formatted}% — Crítico (endogamia severa)" : 'Crítico (endogamia severa)',
        };
    }

    public function fieldAction(): string
    {
        return match ($this) {
            self::UNKNOWN => 'Falta al menos un progenitor: no asumir exogamia y completar registro genealógico.',
            self::PENDING_PATERNITY => 'Confirmar paternidad de la cría antes de definir destino reproductivo.',
            self::NONE => 'Apto para reproducción, reposición de vientres y retención de reproductores.',
            self::VERY_LOW => 'Apto para reproducción y reposición general.',
            self::MODERATE => 'Aceptable para rodeo general; alternar con toros exogámicos y evitar en cabaña pura.',
            self::HIGH => 'No retener como reposición; separar de toros emparentados.',
            self::CRITICAL => 'No aparear ni retener como reproductor: alto riesgo de depresión endogámica.',
        };
    }

    private function formatPercent(float $value): string
    {
        $rounded = round($value, 3);
        if (abs($rounded - round($rounded, 1)) < 0.0001) {
            return number_format($rounded, 1, '.', '');
        }
        if (abs($rounded - round($rounded, 2)) < 0.0001) {
            return number_format($rounded, 2, '.', '');
        }

        return number_format($rounded, 3, '.', '');
    }
}
