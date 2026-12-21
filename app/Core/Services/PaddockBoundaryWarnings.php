<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\PaddockBoundaryWarning;
use App\Core\ValueObjects\BoundaryWarning;
use App\Core\ValueObjects\GeoMeasures;

/**
 * Warnings about a saved outline that never block it (analysis 04 §1): the producer sees them and
 * decides. The thresholds are the map's as well, so the preview and the answer say the same.
 */
final class PaddockBoundaryWarnings
{
    /** Above the photo's error (~3 % on a 50 ha paddock), MP4. */
    public const AREA_GAP_PCT = 5.0;
    public const FAR_FROM_FIELD_KM = 30.0;
    public const LARGE_AREA_HA = 5000.0;

    /**
     * @param string|null $declaredHa the paddock's declared hectares
     * @param list<array{0: float, 1: float}> $otherCentroids [lng, lat] of the company's other current outlines
     * @return list<BoundaryWarning>
     */
    public function for(GeoMeasures $measures, ?string $declaredHa, array $otherCentroids): array
    {
        $warnings = [];
        $measured = (float) $measures->areaHa;

        $gap = self::gapPct($measures->areaHa, $declaredHa);
        if ($gap !== null && abs($gap) > self::AREA_GAP_PCT) {
            $warnings[] = new BoundaryWarning(PaddockBoundaryWarning::AREA_MISMATCH, sprintf(
                'Medidas en el mapa: %s ha; declaradas: %s ha (%s %%). Elegí cuál vale para el potrero.',
                self::number($measured),
                self::number((float) $declaredHa),
                ($gap > 0 ? '+' : '') . self::number($gap, 1),
            ));
        }

        if ($otherCentroids !== []) {
            $lng = array_sum(array_column($otherCentroids, 0)) / count($otherCentroids);
            $lat = array_sum(array_column($otherCentroids, 1)) / count($otherCentroids);
            $km = GeodesicGeometry::distanceKm($measures->centroidLng, $measures->centroidLat, $lng, $lat);
            if ($km > self::FAR_FROM_FIELD_KM) {
                $warnings[] = new BoundaryWarning(PaddockBoundaryWarning::FAR_FROM_FIELD, sprintf(
                    'El contorno quedó a %s km de los demás potreros: revisá que esté dibujado sobre tu campo.',
                    self::number($km, 0),
                ));
            }
        }

        if ($measured > self::LARGE_AREA_HA) {
            $warnings[] = new BoundaryWarning(PaddockBoundaryWarning::LARGE_AREA, sprintf(
                'El contorno mide %s ha: revisá que no abarque más de un potrero.',
                self::number($measured),
            ));
        }

        return $warnings;
    }

    /** (measured − declared) / declared in %, 2 decimals; null without declared hectares. */
    public static function gapPct(string $measuredHa, ?string $declaredHa): ?float
    {
        if ($declaredHa === null || (float) $declaredHa <= 0) {
            return null;
        }

        return round(((float) $measuredHa - (float) $declaredHa) / (float) $declaredHa * 100, 2);
    }

    private static function number(float $value, int $decimals = 2): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
