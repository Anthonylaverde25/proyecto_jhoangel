<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\ServiceOrder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * "Anular orden": a started service order loaded by mistake is undone as if it never happened. Its
 * bulls get their trip back, its days stop holding them, and the order stays cancelled with its
 * reason. What the order produced in the field (a tacto, a later move) is never erased.
 *
 * ANTHONY-TORO-TEST-004..006 are seeded APT.
 */
class VoidServiceOrderTest extends VeterinaryTestCase
{
    private Batch $rodeoA;
    private Batch $rodeoB;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeoA = $this->batch('Rodeo A Anular', $cria->id);
        $this->rodeoB = $this->batch('Rodeo B Anular', $cria->id);
        $this->bullPaddock = $this->batch('Torada Anular', $cria->id);
    }

    public function test_voiding_a_running_order_puts_the_bull_back_and_frees_his_days(): void
    {
        $this->cow('VOID-A-1', $this->rodeoA);
        $this->cow('VOID-B-1', $this->rodeoB);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, '2026-08-01')->assertStatus(201)->json('orders.0.id');
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);

        $this->void($orderId, 'Se cargó en el lote equivocado')
            ->assertOk()
            ->assertJsonPath('status', 'CANCELLED');

        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame(0, CaravanMovement::where('caravan_id', $bull->id)->count());
        $this->assertSame('Se cargó en el lote equivocado', ServiceOrder::find($orderId)->rejection_reason);
        $this->assertTrue(
            DB::table('service_order_histories')
                ->where('service_order_id', $orderId)
                ->where('to_status', 'CANCELLED')
                ->where('action_reason', 'like', 'Orden anulada:%')
                ->exists()
        );

        $this->assertSame(0, DB::table('service_order_batches')->where('service_order_id', $orderId)->count());
        $this->assertSame(0, DB::table('service_order_locations')->where('service_order_id', $orderId)->count());

        // His days are free again: the right batch can have him from the same day, and the
        // wrong one can start another service.
        $this->issue($this->rodeoB, $bull, '2026-08-01')->assertStatus(201);
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->issue($this->rodeoA, $this->bullIn('ANTHONY-TORO-TEST-005', $this->bullPaddock), '2026-08-01')->assertStatus(201);
    }

    public function test_voiding_a_registered_order_erases_both_movements_of_its_bull(): void
    {
        $cow = $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->apiAs('POST', '/service-orders/register', [
            'service_method' => 'NATURAL',
            'start_date' => '2026-08-01',
            'end_date' => '2026-10-01',
            'lots' => [['batch_id' => $this->rodeoA->id, 'female_caravan_ids' => [$cow->id], 'bulls' => [[
                'male_caravan_id' => $bull->id,
                'origin_batch_id' => $this->bullPaddock->id,
                'joined_at' => '2026-08-01',
                'retired_at' => '2026-10-01',
                'destination_batch_id' => $this->bullPaddock->id,
            ]]]],
        ])->assertStatus(201)->json('orders.0.id');
        $this->assertSame(2, CaravanMovement::where('caravan_id', $bull->id)->count());

        $this->void($orderId, 'Servicio registrado dos veces')->assertOk();

        $this->assertSame(0, CaravanMovement::where('caravan_id', $bull->id)->count());
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
    }

    public function test_an_order_with_its_tacto_loaded_is_not_voided(): void
    {
        $cow = $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, '2026-08-01')->assertStatus(201)->json('orders.0.id');
        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_stage' => 'head',
            'diagnosis_date' => now()->toDateString(),
        ])->assertSuccessful();

        $response = $this->void($orderId, 'Me equivoqué de lote');

        $response->assertStatus(422);
        $this->assertStringContainsString('tacto', $response->json('message'));
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
    }

    public function test_a_bull_that_moved_after_the_order_does_not_keep_it_from_being_voided(): void
    {
        $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, '2026-08-01')->assertStatus(201)->json('orders.0.id');
        // The order never took him out of his Torada: a later move of his is his own.
        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", ['withdrawal_date' => '2026-09-10'])->assertOk();
        CaravanMovement::create([
            'company_id' => $this->company->id,
            'caravan_id' => $bull->id,
            'renspa' => 'NO_DEFINIDO',
            'type' => 'TRANSFER',
            'movement_date' => '2026-09-15',
            'from_batch_id' => $this->bullPaddock->id,
            'to_batch_id' => $this->rodeoB->id,
        ]);
        $bull->update(['batch_id' => $this->rodeoB->id]);

        $this->void($orderId, 'Me equivoqué de lote')->assertOk();

        $this->assertSame($this->rodeoB->id, $bull->fresh()->batch_id);
        $this->assertSame(1, CaravanMovement::where('caravan_id', $bull->id)->count());
    }

    public function test_an_order_that_did_not_start_is_cancelled_from_its_row_not_voided(): void
    {
        $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, now()->addDays(7)->toDateString())->assertStatus(201)->json('orders.0.id');

        $this->void($orderId, 'No va más')->assertStatus(422);
        $this->assertSame('PLANNED', ServiceOrder::find($orderId)->status);
    }

    public function test_the_reason_is_required(): void
    {
        $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, '2026-08-01')->assertStatus(201)->json('orders.0.id');

        $this->void($orderId, '')->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_cancelling_a_started_order_by_status_undoes_it_too(): void
    {
        $this->cow('VOID-A-1', $this->rodeoA);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $orderId = $this->issue($this->rodeoA, $bull, '2026-08-01')->assertStatus(201)->json('orders.0.id');

        $this->apiAs('PATCH', "/service-orders/{$orderId}/status", ['status' => 'CANCELLED'])
            ->assertOk()
            ->assertJsonPath('status', 'CANCELLED');

        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame(0, CaravanMovement::where('caravan_id', $bull->id)->count());
    }

    private function issue(Batch $batch, Caravan $bull, string $startDate)
    {
        return $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => $startDate,
            'lots' => [['batch_id' => $batch->id, 'male_caravan_ids' => [$bull->id], 'service_type' => 'single']],
        ]);
    }

    private function void(int $orderId, string $reason)
    {
        return $this->apiAs('POST', "/service-orders/{$orderId}/void", ['reason' => $reason]);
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

    private function cow(string $tag, Batch $batch): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
        ]);
    }

    private function bullIn(string $tag, Batch $batch): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        $bull->update(['batch_id' => $batch->id]);

        return $bull;
    }
}
