<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\GeoMeasures;
use App\Core\ValueObjects\GeoPolygon;

/**
 * Plane and spherical math over [lng, lat] rings (WGS84 degrees). Pure functions, no state.
 *
 * The area is the geodesic one on a sphere of the mean Earth radius (Chamberlain & Duquette, 2007),
 * the same formula and radius as @turf/area 7.x, so the preview the map shows while drawing and the
 * official figure stored here agree to the last decimal.
 */
final class GeodesicGeometry
{
    /** Mean Earth radius in meters, as @turf/helpers `earthRadius`. */
    public const EARTH_RADIUS_M = 6371008.8;

    private const SQUARE_METERS_PER_HECTARE = 10000.0;
    private const EPSILON = 1e-12;

    private function __construct()
    {
    }

    public static function measure(GeoPolygon $polygon): GeoMeasures
    {
        $ring = $polygon->ring;
        [$centroidLng, $centroidLat] = self::centroid($ring);
        $lngs = array_column($ring, 0);
        $lats = array_column($ring, 1);

        return new GeoMeasures(
            areaHa: number_format(self::ringAreaM2($ring) / self::SQUARE_METERS_PER_HECTARE, 4, '.', ''),
            centroidLng: round($centroidLng, 6),
            centroidLat: round($centroidLat, 6),
            minLng: min($lngs),
            minLat: min($lats),
            maxLng: max($lngs),
            maxLat: max($lats),
        );
    }

    /**
     * Geodesic area of a closed ring in square meters, always positive.
     *
     * @param list<array{0: float, 1: float}> $ring first point repeated at the end
     */
    public static function ringAreaM2(array $ring): float
    {
        $length = count($ring) - 1;
        if ($length <= 2) {
            return 0.0;
        }

        $total = 0.0;
        for ($i = 0; $i < $length; $i++) {
            $lower = $ring[$i];
            $middle = $ring[$i + 1 === $length ? 0 : $i + 1];
            $upper = $ring[$i + 2 >= $length ? ($i + 2) % $length : $i + 2];
            $total += (deg2rad($upper[0]) - deg2rad($lower[0])) * sin(deg2rad($middle[1]));
        }

        return abs($total * self::EARTH_RADIUS_M * self::EARTH_RADIUS_M / 2);
    }

    /**
     * Shoelace area over raw degrees: positive when the ring runs counterclockwise. Only its sign is
     * meaningful (orientation); hectares come from ringAreaM2.
     *
     * @param list<array{0: float, 1: float}> $ring closed
     */
    public static function signedPlanarArea(array $ring): float
    {
        $sum = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $sum += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
        }

        return $sum / 2;
    }

    /**
     * Area-weighted centroid over lng/lat. Paddocks span a few kilometers at most, where treating the
     * degrees as a plane moves the point by centimeters.
     *
     * @param list<array{0: float, 1: float}> $ring closed
     * @return array{0: float, 1: float}
     */
    public static function centroid(array $ring): array
    {
        // Shifted to the first point so large coordinates do not eat the precision of small paddocks.
        [$originLng, $originLat] = $ring[0];
        $area = 0.0;
        $lng = 0.0;
        $lat = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $x0 = $ring[$i][0] - $originLng;
            $y0 = $ring[$i][1] - $originLat;
            $x1 = $ring[$i + 1][0] - $originLng;
            $y1 = $ring[$i + 1][1] - $originLat;
            $cross = $x0 * $y1 - $x1 * $y0;
            $area += $cross;
            $lng += ($x0 + $x1) * $cross;
            $lat += ($y0 + $y1) * $cross;
        }

        if (abs($area) < self::EPSILON) {
            $points = array_slice($ring, 0, -1);

            return [array_sum(array_column($points, 0)) / count($points), array_sum(array_column($points, 1)) / count($points)];
        }

        return [$originLng + $lng / (3 * $area), $originLat + $lat / (3 * $area)];
    }

    /**
     * Whether two sides of the outline cross or touch, other than neighbours at their shared point.
     *
     * @param list<array{0: float, 1: float}> $points open ring (first point not repeated)
     */
    public static function selfIntersects(array $points): bool
    {
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            $a = $points[$i];
            $b = $points[($i + 1) % $n];
            for ($j = $i + 1; $j < $n; $j++) {
                // Neighbouring sides share a point by definition.
                if ($j === $i + 1 || ($i === 0 && $j === $n - 1)) {
                    continue;
                }
                if (self::segmentsIntersect($a, $b, $points[$j], $points[($j + 1) % $n])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Great-circle distance in kilometers (haversine). */
    public static function distanceKm(float $lng1, float $lat1, float $lng2, float $lat2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h))) / 1000;
    }

    /**
     * @param array{0: float, 1: float} $p1
     * @param array{0: float, 1: float} $p2
     * @param array{0: float, 1: float} $q1
     * @param array{0: float, 1: float} $q2
     */
    private static function segmentsIntersect(array $p1, array $p2, array $q1, array $q2): bool
    {
        $d1 = self::orientation($q1, $q2, $p1);
        $d2 = self::orientation($q1, $q2, $p2);
        $d3 = self::orientation($p1, $p2, $q1);
        $d4 = self::orientation($p1, $p2, $q2);

        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            return true;
        }

        return ($d1 === 0 && self::onSegment($q1, $q2, $p1))
            || ($d2 === 0 && self::onSegment($q1, $q2, $p2))
            || ($d3 === 0 && self::onSegment($p1, $p2, $q1))
            || ($d4 === 0 && self::onSegment($p1, $p2, $q2));
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     * @param array{0: float, 1: float} $c
     */
    private static function orientation(array $a, array $b, array $c): int
    {
        $cross = ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);

        return abs($cross) < self::EPSILON ? 0 : ($cross > 0 ? 1 : -1);
    }

    /**
     * Whether c, already collinear with a and b, lies between them.
     *
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     * @param array{0: float, 1: float} $c
     */
    private static function onSegment(array $a, array $b, array $c): bool
    {
        return $c[0] <= max($a[0], $b[0]) + self::EPSILON && $c[0] >= min($a[0], $b[0]) - self::EPSILON
            && $c[1] <= max($a[1], $b[1]) + self::EPSILON && $c[1] >= min($a[1], $b[1]) - self::EPSILON;
    }
}
