<?php

declare(strict_types=1);

namespace Tests\Unit\Geo;

use App\Core\Enums\PaddockBoundaryWarning;
use App\Core\Services\PaddockBoundaryWarnings;
use App\Core\ValueObjects\BoundaryWarning;
use App\Core\ValueObjects\GeoMeasures;
use PHPUnit\Framework\TestCase;

/** Each warning just below and just above its threshold. */
final class PaddockBoundaryWarningsTest extends TestCase
{
    private static function measures(string $areaHa, float $lng = -58.2985, float $lat = -37.764): GeoMeasures
    {
        return new GeoMeasures($areaHa, $lng, $lat, $lng - 0.01, $lat - 0.01, $lng + 0.01, $lat + 0.01);
    }

    /** @return list<string> */
    private static function codes(array $warnings): array
    {
        return array_map(static fn (BoundaryWarning $w) => $w->code->value, $warnings);
    }

    public function test_area_gap_up_to_five_percent_is_quiet_and_above_it_warns(): void
    {
        $policy = new PaddockBoundaryWarnings();

        $this->assertSame([], $policy->for(self::measures('105.0000'), '100.00', []));
        $warnings = $policy->for(self::measures('105.1000'), '100.00', []);
        $this->assertSame([PaddockBoundaryWarning::AREA_MISMATCH->value], self::codes($warnings));
        $this->assertSame('Medidas en el mapa: 105,10 ha; declaradas: 100,00 ha (+5,1 %). Elegí cuál vale para el potrero.', $warnings[0]->message);
        $this->assertSame([PaddockBoundaryWarning::AREA_MISMATCH->value], self::codes($policy->for(self::measures('94.9000'), '100.00', [])));
    }

    public function test_without_declared_hectares_there_is_no_mismatch(): void
    {
        $this->assertSame([], (new PaddockBoundaryWarnings())->for(self::measures('3.2000'), null, []));
        $this->assertNull(PaddockBoundaryWarnings::gapPct('3.2000', null));
        $this->assertSame(4.31, PaddockBoundaryWarnings::gapPct('104.3120', '100.00'));
    }

    public function test_far_from_the_other_outlines_warns_only_when_there_are_others(): void
    {
        $policy = new PaddockBoundaryWarnings();
        $mardelplata = self::measures('50.0000', -57.5575, -38.0055);

        $this->assertSame([], $policy->for($mardelplata, null, []));
        $this->assertSame([], $policy->for(self::measures('50.0000', -58.30, -37.80), null, [[-58.2985, -37.764]]));
        $this->assertSame([PaddockBoundaryWarning::FAR_FROM_FIELD->value], self::codes($policy->for($mardelplata, null, [[-58.2985, -37.764], [-58.31, -37.77]])));
    }

    public function test_a_very_large_outline_warns(): void
    {
        $policy = new PaddockBoundaryWarnings();

        $this->assertSame([], $policy->for(self::measures('5000.0000'), null, []));
        $this->assertSame([PaddockBoundaryWarning::LARGE_AREA->value], self::codes($policy->for(self::measures('5000.5000'), null, [])));
    }
}
