<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

/** The company's forage list (Configuración → Hacienda → Forrajes) and who may change it. */
class ForageApiTest extends PaddockTestCase
{
    public function test_the_list_shows_the_active_ones_first_and_selectors_get_only_those(): void
    {
        $all = $this->api('GET', '/forages')->assertOk()->assertJsonCount(59)->json();

        $this->assertTrue($all[0]['is_active']);
        $this->assertFalse($all[58]['is_active']);
        $this->api('GET', '/forages?active=1')->assertOk()->assertJsonCount(45);
    }

    public function test_the_owner_adds_corrects_and_switches_off_a_forage(): void
    {
        $id = $this->api('POST', '/forages', ['name' => '  Pasto   llorón azul ', 'family' => 'GRASS', 'life_cycle' => 'PERENNIAL'])
            ->assertCreated()
            ->assertJsonPath('name', 'Pasto llorón azul')
            ->assertJsonPath('code', null)
            ->assertJsonPath('life_cycle_label', 'Perenne')
            ->json('id');

        $this->api('PATCH', "/forages/{$id}", ['name' => 'Llorón azul', 'scientific_name' => 'Eragrostis sp.', 'family' => 'GRASS', 'life_cycle' => 'ANNUAL'])
            ->assertOk()
            ->assertJsonPath('name', 'Llorón azul')
            ->assertJsonPath('life_cycle', 'ANNUAL');

        $this->api('PATCH', "/forages/{$id}/active", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->api('GET', '/forages?active=1')->assertOk()->assertJsonCount(45);
    }

    public function test_the_name_is_unique_per_company_and_the_choices_are_required(): void
    {
        $this->api('POST', '/forages', ['name' => 'alfalfa', 'family' => 'LEGUME', 'life_cycle' => 'PERENNIAL'])
            ->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->api('POST', '/forages', ['name' => ' '])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'family', 'life_cycle']);
    }

    public function test_correcting_a_base_forage_keeps_its_code(): void
    {
        $alfalfa = DB::table('forages')->where('company_id', $this->company->id)->where('code', 'ALFALFA')->value('id');

        $this->api('PATCH', "/forages/{$alfalfa}", ['name' => 'Alfalfa', 'family' => 'LEGUME', 'life_cycle' => 'PERENNIAL'])
            ->assertOk()->assertJsonPath('code', 'ALFALFA');
    }

    public function test_a_forage_of_another_company_is_not_found(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $foreign = DB::table('forages')->where('company_id', $other->id)->value('id');

        $this->api('PATCH', "/forages/{$foreign}/active", ['is_active' => false])->assertNotFound();
    }

    public function test_the_foreman_reads_the_list_but_does_not_change_it(): void
    {
        $this->actAs(SystemRole::FOREMAN);

        $this->api('GET', '/forages')->assertOk();
        $this->api('POST', '/forages', ['name' => 'Otro', 'family' => 'GRASS', 'life_cycle' => 'ANNUAL'])->assertForbidden();
    }
}
