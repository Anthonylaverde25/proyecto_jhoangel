<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;

/** The paddock catalog (Configuración → Hacienda) and who may change it (P28). */
class PaddockCatalogTest extends PaddockTestCase
{
    public function test_the_owner_creates_edits_and_lists_paddocks(): void
    {
        $id = $this->api('POST', '/paddocks', ['name' => ' Sur ', 'code' => 'p-1', 'area_ha' => '120,5', 'kind' => 'PASTURE'])
            ->assertCreated()
            ->assertJsonPath('name', 'Sur')
            ->assertJsonPath('code', 'P-1')
            ->assertJsonPath('area_ha', '120.50')
            ->assertJsonPath('kind_label', 'Potrero')
            ->json('id');

        $this->api('PATCH', "/paddocks/{$id}", ['name' => 'Sur grande', 'kind' => 'PASTURE', 'area_ha' => null])
            ->assertOk()
            ->assertJsonPath('name', 'Sur grande')
            ->assertJsonPath('area_ha', null);

        $this->api('POST', '/paddocks', ['name' => 'Corral 1', 'kind' => 'PEN'])->assertCreated();
        $this->api('GET', '/paddocks')->assertOk()->assertJsonCount(2);
    }

    public function test_the_rest_target_is_declared_per_paddock_and_defaults_when_missing(): void
    {
        $id = $this->api('POST', '/paddocks', ['name' => 'Alfalfa', 'kind' => 'PASTURE'])
            ->assertCreated()
            ->assertJsonPath('rest_target_days', null)
            ->assertJsonPath('effective_rest_target_days', 60)
            ->json('id');

        $this->api('PATCH', "/paddocks/{$id}", ['name' => 'Alfalfa', 'kind' => 'PASTURE', 'rest_target_days' => 30])
            ->assertOk()
            ->assertJsonPath('rest_target_days', 30)
            ->assertJsonPath('effective_rest_target_days', 30);

        // A client that does not know the field leaves it as it is; an explicit null clears it.
        $this->api('PATCH', "/paddocks/{$id}", ['name' => 'Alfalfa 2', 'kind' => 'PASTURE'])->assertOk()->assertJsonPath('rest_target_days', 30);
        $this->api('PATCH', "/paddocks/{$id}/active", ['is_active' => false])->assertOk()->assertJsonPath('rest_target_days', 30);
        $this->api('PATCH', "/paddocks/{$id}/active", ['is_active' => true])->assertOk();
        $this->api('GET', '/paddocks/occupancy')->assertOk()->assertJsonPath('paddocks.0.effective_rest_target_days', 30);
        $this->api('PATCH', "/paddocks/{$id}", ['name' => 'Alfalfa 2', 'kind' => 'PASTURE', 'rest_target_days' => null])->assertOk()->assertJsonPath('rest_target_days', null);
    }

    public function test_the_rest_target_has_limits_and_a_pen_has_none(): void
    {
        foreach ([0, 366, 'mucho'] as $days) {
            $this->api('POST', '/paddocks', ['name' => 'Sur', 'kind' => 'PASTURE', 'rest_target_days' => $days])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['rest_target_days']);
        }

        $this->api('POST', '/paddocks', ['name' => 'Corral 1', 'kind' => 'PEN', 'rest_target_days' => 30])
            ->assertCreated()
            ->assertJsonPath('rest_target_days', null)
            ->assertJsonPath('effective_rest_target_days', null);
    }

    public function test_name_and_code_are_unique_per_company(): void
    {
        $this->paddock('Sur')->update(['code' => 'P1']);

        $this->api('POST', '/paddocks', ['name' => 'sur', 'code' => 'p1', 'kind' => 'PASTURE'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'code']);
    }

    public function test_a_paddock_with_batches_inside_is_not_archived(): void
    {
        $sur = $this->paddock('Sur');
        $batch = $this->batch('Vientres 1');
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])->assertOk();

        $this->api('PATCH', "/paddocks/{$sur->id}/active", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => null, 'date' => now()->toDateString()])->assertOk();
        $this->api('PATCH', "/paddocks/{$sur->id}/active", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
    }

    public function test_the_foreman_moves_and_rotates_but_does_not_create_paddocks(): void
    {
        $sur = $this->paddock('Sur');
        $norte = $this->paddock('Norte');
        $batch = $this->batch('Vientres 1');
        $this->actAs(SystemRole::FOREMAN);

        $this->api('POST', '/paddocks', ['name' => 'Este', 'kind' => 'PASTURE'])->assertForbidden();
        $this->api('PATCH', "/paddocks/{$sur->id}/active", ['is_active' => false])->assertForbidden();
        $this->api('GET', '/paddocks')->assertOk();

        $today = now()->toDateString();
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => $today])->assertOk();
        $this->api('POST', "/paddocks/{$sur->id}/rotate", ['to_paddock_id' => $norte->id, 'date' => $today])->assertOk();
        $this->api('GET', '/paddocks/occupancy')->assertOk();
    }

    public function test_the_veterinarian_does_not_move_batches(): void
    {
        $sur = $this->paddock('Sur');
        $batch = $this->batch('Vientres 1');
        $this->actAs(SystemRole::VETERINARIAN);

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])->assertForbidden();
    }
}
