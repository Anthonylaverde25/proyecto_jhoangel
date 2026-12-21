<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Models\Company;
use App\Models\Paddock;
use Illuminate\Support\Facades\DB;

/** Drawn outlines of paddocks on the satellite map (analysis mapa de potreros, MP1–MP9). */
class PaddockBoundaryTest extends PaddockTestCase
{
    /** About 20 ha near INTA Balcarce. */
    private const NORTE = [[-58.3012, -37.7621], [-58.2958, -37.7621], [-58.2958, -37.7659], [-58.3012, -37.7659]];

    private static function geometry(array $ring = self::NORTE): array
    {
        return ['geometry' => ['type' => 'Polygon', 'coordinates' => [$ring]]];
    }

    private function versions(Paddock $paddock): \Illuminate\Support\Collection
    {
        return DB::table('paddock_boundaries')->where('paddock_id', $paddock->id)->orderBy('id')->get();
    }

    public function test_drawing_an_outline_stores_a_current_version_and_measures_it(): void
    {
        $norte = $this->paddock('Norte', area: '20');

        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())
            ->assertOk()
            ->assertJsonPath('feature.type', 'Feature')
            ->assertJsonPath('feature.properties.paddock_id', $norte->id)
            ->assertJsonPath('feature.properties.measured_area_ha', '20.0573')
            ->assertJsonPath('feature.properties.declared_area_ha', '20.00')
            ->assertJsonPath('feature.properties.area_gap_pct', 0.29)
            ->assertJsonPath('feature.properties.drawn_by', 'Dueño de prueba')
            ->assertJsonPath('warnings', []);

        $this->assertCount(1, $this->versions($norte));
        $this->api('GET', '/paddocks')
            ->assertOk()
            ->assertJsonPath('0.measured_area_ha', '20.0573')
            ->assertJsonPath('0.area_ha', '20.00')
            ->assertJsonPath('0.area_gap_pct', 0.29)
            ->assertJsonMissingPath('0.geometry');
    }

    public function test_redrawing_closes_the_previous_version_and_keeps_a_single_current_one(): void
    {
        $norte = $this->paddock('Norte', area: '20');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertOk();
        $moved = self::NORTE;
        $moved[1] = [-58.2950, -37.7621];

        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry($moved))->assertOk();

        $versions = $this->versions($norte);
        $this->assertCount(2, $versions);
        $this->assertNull($versions[0]->current_paddock_id);
        $this->assertNotNull($versions[0]->superseded_at);
        $this->assertSame($norte->id, (int) $versions[1]->current_paddock_id);
        $this->assertNull($versions[1]->superseded_at);
    }

    public function test_saving_the_same_outline_again_adds_no_version(): void
    {
        $norte = $this->paddock('Norte', area: '20');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertOk();

        // Same shape, clockwise and closed: normalized, it is the same outline.
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry(array_reverse([...self::NORTE, self::NORTE[0]])))->assertOk();

        $this->assertCount(1, $this->versions($norte));
    }

    public function test_removing_closes_the_outline_keeps_the_history_and_is_idempotent(): void
    {
        $norte = $this->paddock('Norte', area: '20');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertOk();

        $this->api('DELETE', "/paddocks/{$norte->id}/boundary")->assertNoContent();
        $this->api('DELETE', "/paddocks/{$norte->id}/boundary")->assertNoContent();

        $this->assertCount(1, $this->versions($norte));
        $this->assertNull($this->versions($norte)[0]->current_paddock_id);
        $this->api('GET', '/paddocks/boundaries')->assertOk()->assertJsonPath('features', [])->assertJsonPath('bbox', null);
        $this->api('GET', '/paddocks')->assertJsonPath('0.measured_area_ha', null);
    }

    public function test_an_archived_paddock_keeps_its_outline_on_the_map_but_it_cannot_be_changed(): void
    {
        $norte = $this->paddock('Norte', area: '20');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertOk();
        $this->api('PATCH', "/paddocks/{$norte->id}/active", ['is_active' => false])->assertOk();

        $this->api('GET', '/paddocks/boundaries')
            ->assertOk()
            ->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.is_active', false)
            ->assertJsonPath('bbox', [-58.3012, -37.7659, -58.2958, -37.7621]);

        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())
            ->assertStatus(422)
            ->assertJsonPath('errors.geometry.0', 'El potrero está archivado: reactivalo para cambiar su contorno.');
        $this->api('DELETE', "/paddocks/{$norte->id}/boundary")->assertStatus(422);
    }

    public function test_a_paddock_of_another_company_is_not_found(): void
    {
        $other = Company::create(['name' => 'Otra empresa', 'cuit' => '30-71999999-1']);
        $foreign = Paddock::create(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true]);

        $this->api('PUT', "/paddocks/{$foreign->id}/boundary", self::geometry())->assertNotFound();
        $this->assertSame(0, DB::table('paddock_boundaries')->count());
    }

    public function test_an_invalid_outline_is_answered_on_geometry(): void
    {
        $norte = $this->paddock('Norte');

        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry([[-58.30, -37.76], [-58.29, -37.77], [-58.29, -37.76], [-58.30, -37.77]]))
            ->assertStatus(422)
            ->assertJsonPath('errors.geometry.0', 'El borde se cruza a sí mismo: revisá el orden de los puntos.');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", ['geometry' => ['type' => 'MultiPolygon', 'coordinates' => []]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['geometry.type']);
        $this->assertSame(0, DB::table('paddock_boundaries')->count());
    }

    public function test_warnings_come_with_the_saved_outline_and_do_not_block_it(): void
    {
        $sur = $this->paddock('Sur', area: '10');

        $this->api('PUT', "/paddocks/{$sur->id}/boundary", self::geometry())
            ->assertOk()
            ->assertJsonPath('warnings.0.code', 'AREA_MISMATCH')
            ->assertJsonPath('feature.properties.area_gap_pct', 100.57);

        // A second outline 70 km away from the first.
        $lejos = $this->paddock('Lejos', area: null);
        $this->api('PUT', "/paddocks/{$lejos->id}/boundary", self::geometry([[-57.56, -38.00], [-57.55, -38.00], [-57.55, -38.01], [-57.56, -38.01]]))
            ->assertOk()
            ->assertJsonPath('warnings.0.code', 'FAR_FROM_FIELD');
    }

    public function test_pens_are_drawn_too_and_occupancy_carries_the_measured_hectares(): void
    {
        $corral = $this->paddock('Corral 1', 'PEN', null);
        $pen = [[-58.2985, -37.764], [-58.29827, -37.764], [-58.29827, -37.76418], [-58.2985, -37.76418]];

        $this->api('PUT', "/paddocks/{$corral->id}/boundary", self::geometry($pen))
            ->assertOk()
            ->assertJsonPath('feature.properties.kind', 'PEN')
            ->assertJsonPath('feature.properties.area_gap_pct', null);

        $occupancy = $this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks.0');
        $this->assertNotNull($occupancy['measured_area_ha']);
        $this->assertNull($occupancy['area_gap_pct'], 'A pen without declared hectares has no gap.');
        $this->assertArrayNotHasKey('geometry', $occupancy);
    }

    public function test_the_foreman_sees_the_outlines_but_does_not_draw_them(): void
    {
        $norte = $this->paddock('Norte');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertOk();
        $this->actAs(SystemRole::FOREMAN);

        $this->api('GET', '/paddocks/boundaries')->assertOk()->assertJsonCount(1, 'features');
        $this->api('PUT', "/paddocks/{$norte->id}/boundary", self::geometry())->assertForbidden();
        $this->api('DELETE', "/paddocks/{$norte->id}/boundary")->assertForbidden();
    }

    public function test_a_member_without_the_herd_does_not_see_the_outlines(): void
    {
        $this->actAs(SystemRole::VETERINARIAN);

        $this->api('GET', '/paddocks/boundaries')->assertForbidden();
    }
}
