<?php

declare(strict_types=1);

namespace Tests\Unit\Geo;

use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\Enums\PaddockBoundarySource;
use App\Core\Exceptions\DomainException;
use App\Core\ValueObjects\GeoPolygon;
use PHPUnit\Framework\TestCase;

final class PaddockBoundaryEntityTest extends TestCase
{
    private static function drawn(): PaddockBoundaryEntity
    {
        $polygon = GeoPolygon::fromGeoJson(['type' => 'Polygon', 'coordinates' => [[[-58.3012, -37.7621], [-58.2958, -37.7621], [-58.2958, -37.7659], [-58.3012, -37.7659]]]]);

        return PaddockBoundaryEntity::draw(1, 7, $polygon, PaddockBoundarySource::DRAWN, 3);
    }

    public function test_drawing_measures_the_polygon_and_starts_current(): void
    {
        $boundary = self::drawn();

        $this->assertSame('20.0573', $boundary->measures->areaHa);
        $this->assertTrue($boundary->isCurrent());
        $this->assertSame(3, $boundary->createdByUserId);
    }

    public function test_a_version_is_closed_once(): void
    {
        $closed = self::drawn()->superseded(new \DateTimeImmutable('2026-12-19 10:00'));

        $this->assertFalse($closed->isCurrent());
        $this->expectException(DomainException::class);
        $closed->superseded(new \DateTimeImmutable('2026-12-19 11:00'));
    }
}
