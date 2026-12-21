<?php

declare(strict_types=1);

namespace Tests\Unit\Geo;

use App\Core\Exceptions\PaddockException;
use App\Core\ValueObjects\GeoPolygon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every rule of an outline (plan 03 §3) and its normalization. */
final class GeoPolygonTest extends TestCase
{
    /** A 20 ha square near INTA Balcarce, counterclockwise and closed. */
    private const SQUARE = [[-58.3012, -37.7621], [-58.3012, -37.7659], [-58.2958, -37.7659], [-58.2958, -37.7621], [-58.3012, -37.7621]];

    /** @param list<mixed> $ring */
    private static function polygon(array $ring): array
    {
        return ['type' => 'Polygon', 'coordinates' => [$ring]];
    }

    public function test_a_valid_outline_keeps_its_points(): void
    {
        $polygon = GeoPolygon::fromGeoJson(self::polygon(self::SQUARE));

        $this->assertSame(self::SQUARE, $polygon->ring);
        $this->assertSame(['type' => 'Polygon', 'coordinates' => [self::SQUARE]], $polygon->toGeoJson());
    }

    public function test_it_closes_rounds_and_drops_repeated_neighbours(): void
    {
        $polygon = GeoPolygon::fromGeoJson(self::polygon([
            [-58.30120004, -37.76210001],
            [-58.3012, -37.7621],
            [-58.3012, -37.7659, 12.5],
            [-58.2958, -37.7659],
            [-58.2958, -37.7621],
        ]));

        $this->assertSame(self::SQUARE, $polygon->ring);
    }

    public function test_a_clockwise_ring_is_turned_counterclockwise(): void
    {
        $polygon = GeoPolygon::fromGeoJson(self::polygon(array_reverse(self::SQUARE)));

        $this->assertSame(self::SQUARE, $polygon->ring);
    }

    public function test_the_same_outline_is_equal_and_a_moved_point_is_not(): void
    {
        $a = GeoPolygon::fromGeoJson(self::polygon(self::SQUARE));
        $moved = self::SQUARE;
        $moved[2] = [-58.2957, -37.7659];

        $this->assertTrue($a->equals(GeoPolygon::fromGeoJson(self::polygon(self::SQUARE))));
        $this->assertFalse($a->equals(GeoPolygon::fromGeoJson(self::polygon($moved))));
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function invalidOutlines(): array
    {
        $square = self::SQUARE;

        return [
            'not a polygon' => [['type' => 'LineString', 'coordinates' => $square], 'El contorno tiene que ser un polígono.'],
            'with a hole' => [['type' => 'Polygon', 'coordinates' => [$square, $square]], 'El contorno tiene que ser un solo polígono, sin huecos ni partes separadas.'],
            'two points' => [self::polygon([[-58.30, -37.76], [-58.29, -37.76]]), 'Marcá al menos 3 puntos para cerrar el contorno.'],
            'a point without latitude' => [self::polygon([[-58.30], [-58.29, -37.76], [-58.29, -37.77]]), 'Cada punto del contorno tiene que tener longitud y latitud.'],
            'latitude out of range' => [self::polygon([[-58.30, -97.76], [-58.29, -37.76], [-58.29, -37.77]]), 'Hay un punto fuera del mapa: la longitud va de -180 a 180 y la latitud de -90 a 90.'],
            'a bow tie' => [self::polygon([[-58.30, -37.76], [-58.29, -37.77], [-58.29, -37.76], [-58.30, -37.77]]), 'El borde se cruza a sí mismo: revisá el orden de los puntos.'],
            'points on a line' => [self::polygon([[-58.30, -37.76], [-58.29, -37.76], [-58.28, -37.76]]), 'El contorno no encierra superficie.'],
        ];
    }

    #[DataProvider('invalidOutlines')]
    public function test_an_invalid_outline_is_refused_on_geometry(mixed $geometry, string $message): void
    {
        try {
            GeoPolygon::fromGeoJson($geometry);
            $this->fail('The outline should have been refused.');
        } catch (PaddockException $e) {
            $this->assertSame(['geometry' => [$message]], $e->getErrors());
        }
    }

    public function test_more_than_500_points_are_refused(): void
    {
        $ring = [];
        for ($i = 0; $i < 501; $i++) {
            $angle = 2 * M_PI * $i / 501;
            $ring[] = [-58.3 + 0.01 * cos($angle), -37.76 + 0.01 * sin($angle)];
        }

        $this->expectException(PaddockException::class);
        $this->expectExceptionMessage('El contorno tiene más de 500 puntos: simplificalo.');
        GeoPolygon::fromGeoJson(self::polygon($ring));
    }
}
