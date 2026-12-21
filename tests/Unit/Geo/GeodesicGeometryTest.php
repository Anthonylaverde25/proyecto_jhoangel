<?php

declare(strict_types=1);

namespace Tests\Unit\Geo;

use App\Core\Services\GeodesicGeometry;
use App\Core\ValueObjects\GeoPolygon;
use PHPUnit\Framework\TestCase;

/**
 * The official hectares must match what the map previews while drawing: the expected values come
 * from @turf/area 7.5.1 on the same rings.
 */
final class GeodesicGeometryTest extends TestCase
{
    private static function measure(array $ring): \App\Core\ValueObjects\GeoMeasures
    {
        return GeodesicGeometry::measure(GeoPolygon::fromGeoJson(['type' => 'Polygon', 'coordinates' => [$ring]]));
    }

    public function test_area_matches_turf_on_a_square(): void
    {
        $measures = self::measure([[-58.3012, -37.7621], [-58.2958, -37.7621], [-58.2958, -37.7659], [-58.3012, -37.7659]]);

        $this->assertSame('20.0573', $measures->areaHa); // turf: 20.057293395784313
    }

    public function test_area_matches_turf_on_an_irregular_paddock(): void
    {
        $measures = self::measure([[-58.2985, -37.764], [-58.2931, -37.7652], [-58.2948, -37.7701], [-58.3007, -37.7705], [-58.3021, -37.7668]]);

        $this->assertSame('40.6650', $measures->areaHa); // turf: 40.66496772721898
    }

    public function test_centroid_and_bounding_box_of_a_rectangle(): void
    {
        $measures = self::measure([[-58.3012, -37.7621], [-58.2958, -37.7621], [-58.2958, -37.7659], [-58.3012, -37.7659]]);

        $this->assertEqualsWithDelta(-58.2985, $measures->centroidLng, 0.000001);
        $this->assertEqualsWithDelta(-37.764, $measures->centroidLat, 0.000001);
        $this->assertSame([-58.3012, -37.7659, -58.2958, -37.7621], $measures->bbox());
    }

    public function test_a_small_pen_keeps_its_hectares(): void
    {
        // About 20 m × 20 m.
        $measures = self::measure([[-58.2985, -37.764], [-58.29827, -37.764], [-58.29827, -37.76418], [-58.2985, -37.76418]]);

        $this->assertGreaterThan(0.03, (float) $measures->areaHa);
        $this->assertLessThan(0.05, (float) $measures->areaHa);
    }

    public function test_crossing_sides_are_found_and_a_plain_ring_is_not(): void
    {
        $this->assertTrue(GeodesicGeometry::selfIntersects([[0.0, 0.0], [1.0, 1.0], [1.0, 0.0], [0.0, 1.0]]));
        $this->assertFalse(GeodesicGeometry::selfIntersects([[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 1.0]]));
        // Two sides meeting at a point that is not their shared corner.
        $this->assertTrue(GeodesicGeometry::selfIntersects([[0.0, 0.0], [2.0, 0.0], [1.0, 1.0], [1.0, 0.0], [0.5, -1.0]]));
    }

    public function test_distance_between_two_known_points(): void
    {
        // Balcarce to Mar del Plata, about 70 km in a straight line.
        $km = GeodesicGeometry::distanceKm(-58.2985, -37.764, -57.5575, -38.0055);

        $this->assertEqualsWithDelta(70.0, $km, 10.0);
    }
}
