<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Exceptions\PaddockException;
use App\Core\Services\GeodesicGeometry;

/**
 * The outline of a paddock: a GeoJSON Polygon (RFC 7946) with a single exterior ring (MP3), in
 * WGS84 [lng, lat] degrees. Built only through fromGeoJson, so every instance is valid and
 * normalized: 6 decimals, no repeated neighbours, closed and counterclockwise.
 */
final readonly class GeoPolygon
{
    public const MIN_POINTS = 3;
    public const MAX_POINTS = 500;
    private const DECIMALS = 6;
    private const FIELD = 'geometry';

    /** @param list<array{0: float, 1: float}> $ring closed: the first point is repeated at the end */
    private function __construct(public array $ring)
    {
    }

    /** Validates and normalizes a decoded GeoJSON geometry; a broken rule is a 422 on `geometry`. */
    public static function fromGeoJson(mixed $geometry): self
    {
        if (!is_array($geometry) || ($geometry['type'] ?? null) !== 'Polygon' || !is_array($geometry['coordinates'] ?? null)) {
            throw self::invalid('El contorno tiene que ser un polígono.');
        }
        $rings = $geometry['coordinates'];
        if (count($rings) !== 1 || !array_is_list($rings) || !is_array($rings[0])) {
            throw self::invalid('El contorno tiene que ser un solo polígono, sin huecos ni partes separadas.');
        }

        $points = self::withoutRepeatedNeighbours(array_map(self::point(...), array_values($rings[0])));
        if (count($points) > 1 && $points[0] === $points[count($points) - 1]) {
            array_pop($points);
        }
        if (count($points) < self::MIN_POINTS) {
            throw self::invalid('Marcá al menos 3 puntos para cerrar el contorno.');
        }
        if (count($points) > self::MAX_POINTS) {
            throw self::invalid('El contorno tiene más de 500 puntos: simplificalo.');
        }
        if (GeodesicGeometry::selfIntersects($points)) {
            throw self::invalid('El borde se cruza a sí mismo: revisá el orden de los puntos.');
        }

        $ring = [...$points, $points[0]];
        if (GeodesicGeometry::ringAreaM2($ring) <= 0.0) {
            throw self::invalid('El contorno no encierra superficie.');
        }
        // RFC 7946: exterior rings run counterclockwise. Reversing keeps the shape.
        if (GeodesicGeometry::signedPlanarArea($ring) < 0) {
            $ring = array_reverse($ring);
        }

        return new self($ring);
    }

    /** @return array{type: string, coordinates: list<list<array{0: float, 1: float}>>} */
    public function toGeoJson(): array
    {
        return ['type' => 'Polygon', 'coordinates' => [$this->ring]];
    }

    /** Same normalized outline: saving it again is not a new version (DI6). */
    public function equals(self $other): bool
    {
        return $this->ring === $other->ring;
    }

    /** @return array{0: float, 1: float} */
    private static function point(mixed $point): array
    {
        // A third value (altitude) is allowed by GeoJSON and dropped: the outline is flat.
        if (!is_array($point) || !array_is_list($point) || count($point) < 2 || !is_numeric($point[0]) || !is_numeric($point[1])) {
            throw self::invalid('Cada punto del contorno tiene que tener longitud y latitud.');
        }
        $lng = round((float) $point[0], self::DECIMALS);
        $lat = round((float) $point[1], self::DECIMALS);
        if (!is_finite($lng) || !is_finite($lat) || $lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
            throw self::invalid('Hay un punto fuera del mapa: la longitud va de -180 a 180 y la latitud de -90 a 90.');
        }

        // +0.0 instead of -0.0, so equal points compare equal.
        return [$lng + 0.0, $lat + 0.0];
    }

    /**
     * @param list<array{0: float, 1: float}> $points
     * @return list<array{0: float, 1: float}>
     */
    private static function withoutRepeatedNeighbours(array $points): array
    {
        $kept = [];
        foreach ($points as $point) {
            if ($kept === [] || $kept[count($kept) - 1] !== $point) {
                $kept[] = $point;
            }
        }

        return $kept;
    }

    private static function invalid(string $message): PaddockException
    {
        return PaddockException::on(self::FIELD, $message);
    }
}
