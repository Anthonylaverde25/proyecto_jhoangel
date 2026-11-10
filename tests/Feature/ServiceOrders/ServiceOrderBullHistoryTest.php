<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Bull history of an order (assistant / MCP): how each bull joined and why he left.
 *
 * ANTHONY-TORO-TEST-004..006 are seeded APT.
 */
class ServiceOrderBullHistoryTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = $this->batch('Rodeo Historial', $cria->id);
        $this->bullPaddock = $this->batch('Torada Historial', $cria->id);
    }

    public function test_it_tells_how_each_bull_joined_and_why_he_left(): void
    {
        $this->cow('HIS-V-01');
        $first = $this->bullIn('ANTHONY-TORO-TEST-004');
        $second = $this->bullIn('ANTHONY-TORO-TEST-005');
        $spare = $this->bullIn('ANTHONY-TORO-TEST-006');
        $orderId = (int) $this->start([$first->id, $second->id])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/service-orders/{$orderId}/replace-bull", [
            'retired_male_caravan_id' => $first->id,
            'replacement_male_caravan_id' => $spare->id,
            'replacement_date' => '2026-11-05',
            'reason' => 'LAMENESS_FOOT',
            'destination_batch_id' => $this->bullPaddock->id,
            'notes' => 'Renguea de la mano derecha',
        ])->assertStatus(201);

        $this->apiAs('POST', "/service-orders/{$orderId}/retire-bull", [
            'male_caravan_id' => $second->id,
            'retirement_date' => '2026-11-07',
            'reason' => 'SANITARY_REJECTION',
            'destination_batch_id' => $this->bullPaddock->id,
            'notes' => 'Positivo a Tricomonas',
        ])->assertStatus(200);

        $this->assertDatabaseHas('service_order_males', [
            'service_order_id' => $orderId, 'male_caravan_id' => $second->id,
            'exit_reason' => 'SANITARY_REJECTION', 'exit_notes' => 'Positivo a Tricomonas',
            'exit_destination_batch_id' => $this->bullPaddock->id,
        ]);

        $bulls = collect($this->apiAs('GET', "/service-orders/{$orderId}/bull-history")
            ->assertStatus(200)
            ->json('bulls'))->keyBy('identification');

        $this->assertSame('INITIAL', $bulls['ANTHONY-TORO-TEST-004']['entry']['kind']);
        $this->assertSame('REPLACED', $bulls['ANTHONY-TORO-TEST-004']['exit']['kind']);
        $this->assertSame('ANTHONY-TORO-TEST-006', $bulls['ANTHONY-TORO-TEST-004']['exit']['replaced_by']);
        $this->assertSame('Renguea de la mano derecha', $bulls['ANTHONY-TORO-TEST-004']['exit']['notes']);
        $this->assertSame('Torada Historial', $bulls['ANTHONY-TORO-TEST-004']['exit']['destination_batch']);

        $this->assertSame('RETIRED', $bulls['ANTHONY-TORO-TEST-005']['exit']['kind']);
        $this->assertSame('SANITARY_REJECTION', $bulls['ANTHONY-TORO-TEST-005']['exit']['reason']);
        $this->assertStringContainsString('Retirado sin reemplazo', $bulls['ANTHONY-TORO-TEST-005']['exit']['description']);

        $this->assertSame('REPLACEMENT', $bulls['ANTHONY-TORO-TEST-006']['entry']['kind']);
        $this->assertSame('2026-11-05', $bulls['ANTHONY-TORO-TEST-006']['entry']['date']);
        $this->assertSame('APT', $bulls['ANTHONY-TORO-TEST-006']['entry']['sanitary_status']);
        $this->assertNull($bulls['ANTHONY-TORO-TEST-006']['exit']);
    }

    public function test_a_bull_is_no_candidate_of_a_gestation_whose_sire_is_known(): void
    {
        $bullA = $this->bullIn('ANTHONY-TORO-TEST-004');
        $bullB = $this->bullIn('ANTHONY-TORO-TEST-005');
        $bullC = $this->bullIn('ANTHONY-TORO-TEST-006');
        $this->cow('HIS-V-00');
        $orderId = (int) $this->start([$bullA->id, $bullB->id, $bullC->id])->assertStatus(201)->json('id');
        $all = [$bullA, $bullB, $bullC];

        // Confirmed in Paternidad: A.
        $this->gestation($this->cow('HIS-V-02'), $orderId, $all, confirmed: $bullA);
        // Sire declared on the calf at birth (no confirmed row): B.
        $declared = $this->gestation($this->cow('HIS-V-03'), $orderId, $all);
        $calf = $this->cow('HIS-C-03');
        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'mother_id' => $declared->caravan_id,
            'father_id' => $bullB->id,
            'gestation_id' => $declared->id,
            'birth_date' => '2027-08-01',
        ]);
        // Still open: every bull a candidate.
        $this->gestation($this->cow('HIS-V-04'), $orderId, $all);

        $bulls = collect($this->apiAs('GET', "/service-orders/{$orderId}/bull-history")->assertOk()->json('bulls'))
            ->keyBy('identification');
        $tags = fn (string $bull, string $list): array => array_column($bulls[$bull][$list], 'identification');

        $this->assertSame(['HIS-V-02'], $tags('ANTHONY-TORO-TEST-004', 'confirmed_sire_of'));
        $this->assertSame(['HIS-V-03'], $tags('ANTHONY-TORO-TEST-005', 'confirmed_sire_of'));
        $this->assertSame([], $tags('ANTHONY-TORO-TEST-006', 'confirmed_sire_of'));
        foreach (['ANTHONY-TORO-TEST-004', 'ANTHONY-TORO-TEST-005', 'ANTHONY-TORO-TEST-006'] as $bull) {
            $this->assertSame(['HIS-V-04'], $tags($bull, 'candidate_sire_of'), "{$bull} is a candidate only where the sire is unknown.");
        }
    }

    public function test_an_order_of_another_company_is_not_found(): void
    {
        $this->apiAs('GET', '/service-orders/999999/bull-history')->assertStatus(404);
    }

    /**
     * @param int[] $bullIds
     * @return \Illuminate\Testing\TestResponse
     */
    private function start(array $bullIds)
    {
        return $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => $bullIds,
            'planned_start_date' => '2026-11-01',
            'service_type' => count($bullIds) > 1 ? 'multi' : 'single',
            'is_controlled_service' => false,
        ]);
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'is_active' => true,
            'activity_id' => $activityId,
        ]);
    }

    /** @param Caravan[] $sires */
    private function gestation(Caravan $cow, int $orderId, array $sires, ?Caravan $confirmed = null): CaravanGestation
    {
        $gestation = CaravanGestation::create([
            'caravan_id' => $cow->id,
            'service_order_id' => $orderId,
            'start_date' => '2026-11-10',
            'estimated_due_date' => '2027-08-20',
            'is_current' => true,
        ]);
        foreach ($sires as $sire) {
            DB::table('gestation_sires')->insert([
                'gestation_id' => $gestation->id,
                'sire_id' => $sire->id,
                'is_confirmed' => $confirmed?->id === $sire->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $gestation;
    }

    private function cow(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'identification' => $tag,
            'sex' => 'H',
        ]);
    }

    private function bullIn(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        $bull->update(['batch_id' => $this->bullPaddock->id]);

        return $bull;
    }
}
