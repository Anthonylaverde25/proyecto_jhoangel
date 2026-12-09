<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderFemale;

/**
 * A cow that lost her calf is not a cow that failed her service. After a calf born dead, a calf
 * that died at foot or a late abortion she has milk and no calf for 20 days (a possible nurse cow);
 * then she is "cría perdida" until a service speaks for her again.
 */
class CalfLossStateTest extends BirthOrderTestCase
{
    public function test_a_calf_born_dead_leaves_her_with_milk_for_twenty_days(): void
    {
        $cow = $this->pregnantFemale('CL-NM');
        $born = now()->subDays(2)->toDateString();

        $response = $this->scan(null, [['caravana_madre' => 'CL-NM', 'resultado' => 'NM', 'fecha_nacimiento' => $born]])->assertStatus(201);

        $this->assertStringContainsString('posible nodriza', $response->json('message'));
        $state = $this->state($cow);
        $this->assertSame('calf_lost_lactating', $state['code']);
        $this->assertSame('Recién parida sin cría', $state['label']);
        $this->assertSame(now()->subDays(2)->addDays(20)->toDateString(), $state['milk_until']);
    }

    public function test_a_calf_that_died_at_foot_leaves_her_with_milk(): void
    {
        $cow = $this->pregnantFemale('CL-M');

        $this->scan(null, [['caravana_madre' => 'CL-M', 'resultado' => 'M', 'fecha_nacimiento' => now()->subDay()->toDateString()]])->assertStatus(201);

        $this->assertSame('calf_lost_lactating', $this->state($cow)['code']);
        $gestation = CaravanGestation::where('caravan_id', $cow->id)->latest('id')->firstOrFail();
        $this->assertTrue($gestation->success);
        $this->assertTrue($gestation->calf_died_at_foot);
    }

    public function test_a_late_abortion_leaves_her_with_milk_and_an_early_one_does_not(): void
    {
        // Due in 40 days: about 8 months pregnant.
        $late = $this->pregnantFemale('CL-AT', dueInDays: 40, category: 'VACA');
        // Due in 200 days: under 3 months.
        $early = $this->pregnantFemale('CL-AE', dueInDays: 200, category: 'VACA');

        $this->abort($late)->assertOk()->assertJsonPath('physiological_state.code', 'calf_lost_lactating');
        $this->abort($early)->assertOk()->assertJsonPath('physiological_state.code', 'calf_lost');

        $this->assertEqualsWithDelta(7.9, (float) CaravanGestation::where('caravan_id', $late->id)->value('loss_gestation_months'), 0.2);
        $this->assertNull($this->state($early)['milk_until']);
    }

    public function test_the_declared_months_count_when_her_due_date_says_nothing(): void
    {
        $declared = $this->pregnantFemale('CL-D1', category: 'VACA');
        $unknown = $this->pregnantFemale('CL-D2', category: 'VACA');
        CaravanGestation::whereIn('caravan_id', [$declared->id, $unknown->id])->update([
            'estimated_due_date' => null,
            'gestation_months' => null,
            'gestation_stage' => null,
        ]);

        $this->abort($declared, ['gestation_months' => 8])->assertOk()->assertJsonPath('physiological_state.code', 'calf_lost_lactating');
        // Not known: recorded anyway, and not taken as late.
        $this->abort($unknown)->assertOk()->assertJsonPath('physiological_state.code', 'calf_lost');
    }

    public function test_after_twenty_days_she_is_left_with_the_calf_lost(): void
    {
        $cow = $this->pregnantFemale('CL-OLD', dueInDays: 30, category: 'VACA');

        $this->abort($cow, ['aborted_on' => now()->subDays(25)->toDateString()])->assertOk();

        $this->assertSame('calf_lost', $this->state($cow)['code']);
        $this->assertSame('Vacía · cría perdida', $this->state($cow)['label']);
    }

    public function test_a_service_after_the_loss_speaks_for_her(): void
    {
        $cow = $this->pregnantFemale('CL-SRV', dueInDays: 30, category: 'VACA');
        $this->abort($cow, ['aborted_on' => now()->subDays(60)->toDateString()])->assertOk();

        // Served after the loss, the bulls withdrawn, and found empty: she failed that service.
        $service = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'code' => 'SO-CL-1',
            'status' => 'SUCCESS',
            'service_type' => 'single',
            'planned_start_date' => now()->subDays(50)->toDateString(),
        ]);
        \App\Models\ServiceOrderBatch::forOrder($service, (int) $service->batch_id);
        ServiceOrderFemale::create([
            'company_id' => $this->company->id,
            'service_order_id' => $service->id,
            'female_caravan_id' => $cow->id,
            'reproductive_status' => 'EMPTY',
            'exposed_from' => now()->subDays(50)->toDateString(),
            'exposed_until' => now()->subDays(5)->toDateString(),
            'diagnosed_at' => now()->subDays(2)->toDateString(),
        ]);

        $this->assertSame('empty_dry', $this->state($cow)['code']);
    }

    public function test_a_calf_of_her_own_at_foot_comes_first(): void
    {
        $cow = $this->pregnantFemale('CL-FOOT', dueInDays: 40, category: 'VACA');
        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'identification' => 'CL-FOOT-C',
            'sex' => 'M',
            'category_id' => $this->categoryId('TERNERO'),
        ]);
        CaravanLineage::create(['caravan_id' => $calf->id, 'mother_id' => $cow->id, 'birth_date' => now()->subMonths(5)->toDateString(), 'is_nursing' => true]);

        $this->abort($cow)->assertOk();

        $this->assertSame('empty_lactating', $this->state($cow)['code']);
    }

    public function test_a_tacto_that_finds_her_empty_is_not_a_loss(): void
    {
        $cow = $this->pregnantFemale('CL-TACTO', category: 'VACA');
        // What a re-check that finds her empty leaves: the gestation closed without a reason.
        CaravanGestation::where('caravan_id', $cow->id)->update([
            'is_current' => false,
            'success' => false,
            'end_date' => now()->subDays(3)->toDateString(),
        ]);

        $this->assertSame('empty_dry', $this->state($cow)['code']);
    }

    public function test_the_reproductive_history_tells_the_loss_and_the_service_after_it(): void
    {
        $cow = $this->pregnantFemale('CL-HIST', category: 'VACA');
        CaravanGestation::where('caravan_id', $cow->id)->update([
            'is_current' => false,
            'success' => false,
            'end_date' => now()->subDays(180)->toDateString(),
            'loss_reason_id' => \App\Models\GestationLossReason::where('code', 'STILLBORN')->value('id'),
        ]);
        $service = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'code' => 'SO-CL-H',
            'status' => 'SUCCESS',
            'service_type' => 'single',
            'planned_start_date' => now()->subDays(150)->toDateString(),
        ]);
        \App\Models\ServiceOrderBatch::forOrder($service, (int) $service->batch_id);
        ServiceOrderFemale::create([
            'company_id' => $this->company->id,
            'service_order_id' => $service->id,
            'female_caravan_id' => $cow->id,
            'reproductive_status' => 'EMPTY',
            'exposed_from' => now()->subDays(150)->toDateString(),
            'exposed_until' => now()->subDays(60)->toDateString(),
            'diagnosed_at' => now()->subDays(10)->toDateString(),
        ]);

        $response = $this->apiAs('GET', "/caravans/{$cow->id}/reproductive-history")->assertOk();

        $response->assertJsonPath('data.state.code', 'empty_dry');
        $response->assertJsonPath('data.events.0.kind', 'SERVICE');
        $response->assertJsonPath('data.events.0.title', 'Servicio SO-CL-H');
        $this->assertStringContainsString('Tacto: vacía', $response->json('data.events.0.detail'));
        $response->assertJsonPath('data.events.1.kind', 'STILLBORN');
        $response->assertJsonPath('data.events.1.title', 'Parió · nació muerto');
        $response->assertJsonCount(2, 'data.events');

        // The same history goes in the datasheet, for the export.
        $this->apiAs('GET', "/caravans/{$cow->id}/datasheet")->assertOk()
            ->assertJsonPath('data.reproduction.reproductive_history.1.kind', 'STILLBORN');
    }

    public function test_the_herd_list_tells_the_cow_that_lost_her_calf_from_the_empty_one(): void
    {
        $lost = $this->pregnantFemale('CL-LIST1', dueInDays: 30, category: 'VACA');
        $empty = $this->pregnantFemale('CL-LIST2', category: 'VACA');
        $this->abort($lost)->assertOk();
        CaravanGestation::where('caravan_id', $empty->id)->update(['is_current' => false, 'success' => false, 'end_date' => now()->subDay()->toDateString()]);

        $rows = collect($this->apiAs('GET', '/caravans/summary?search=CL-LIST&per_page=50')->assertOk()->json('data'))->keyBy('identification');

        $this->assertSame('NONE', $rows['CL-LIST1']['gestation_status']);
        $this->assertSame('calf_lost_lactating', $rows['CL-LIST1']['calf_loss']['code']);
        $this->assertSame('Recién parida sin cría', $rows['CL-LIST1']['calf_loss']['label']);
        $this->assertNull($rows['CL-LIST2']['calf_loss']);
    }

    /** @param array<string, mixed> $payload */
    private function abort(Caravan $cow, array $payload = [])
    {
        return $this->apiAs('POST', "/caravans/{$cow->id}/abortion", [
            'aborted_on' => now()->subDay()->toDateString(),
            ...$payload,
        ]);
    }

    /** @return array<string, mixed> */
    private function state(Caravan $cow): array
    {
        $response = $this->apiAs('GET', "/caravans/{$cow->id}")->assertOk();

        return $response->json('data.physiological_state') ?? $response->json('physiological_state');
    }
}
