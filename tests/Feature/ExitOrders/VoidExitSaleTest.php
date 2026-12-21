<?php

declare(strict_types=1);

namespace Tests\Feature\ExitOrders;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\ServiceOrderStatus;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\CaravanWeight;
use App\Models\ExitOrderAnimal;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use Illuminate\Support\Facades\DB;

/**
 * «Anular venta»: a sale already executed is voided and every animal goes back as if it had never
 * left (its batch, paddock, service, pregnancy and calf), while the order stays cancelled.
 */
class VoidExitSaleTest extends ExitOrderTestCase
{
    public function test_the_animals_go_back_to_their_batch_and_paddock_and_the_weighing_is_removed(): void
    {
        $batch = $this->batchInPaddock('Novillos', 'Norte');
        $steer = $this->steer('VO-01', $batch);
        $date = now()->subDay()->toDateString();

        $orderId = $this->registerExit([$this->line($steer, ['weight_kg' => 420])], ['exit_date' => $date])->assertSuccessful()->json('id');
        $this->assertSame(1, CaravanWeight::where('caravan_id', $steer->id)->count());

        $this->apiAs('GET', "/exit-orders/{$orderId}/void-preview")
            ->assertOk()
            ->assertJsonPath('can_void', true)
            ->assertJsonPath('head_count', 1)
            ->assertJsonPath('effects.0', 'VO-01 vuelve a Novillos.')
            ->assertJsonPath('effects.1', 'Novillos vuelve a Norte.')
            ->assertJsonPath('effects.2', 'Se anula la pesada de la carga.');

        $this->void($orderId)
            ->assertOk()
            ->assertJsonPath('status', 'CANCELLED')
            ->assertJsonPath('voided_count', 1)
            ->assertJsonPath('exited_count', 0)
            ->assertJsonPath('animals.0.status', 'VOIDED');

        $steer->refresh();
        $this->assertSame($batch->id, (int) $steer->batch_id);
        $this->assertNull($steer->exit_weight);
        $this->assertSame(0, CaravanWeight::where('caravan_id', $steer->id)->count());
        $movement = DB::table('caravan_movements')->where('caravan_id', $steer->id)->orderByDesc('id')->first();
        $this->assertSame('SALE_VOID', $movement->type);
        $this->assertSame($date, substr((string) $movement->movement_date, 0, 10));

        $stay = BatchPaddockStay::where('batch_id', $batch->id)->firstOrFail();
        $this->assertNull($stay->left_on);
        $this->assertNull($stay->exit_source);
    }

    public function test_a_pregnant_female_is_pregnant_again(): void
    {
        $female = $this->pregnantFemale('VO-02');
        $orderId = $this->registerExit([$this->line($female)])->assertSuccessful()->json('id');

        $this->void($orderId)->assertOk();

        $gestation = $this->currentGestation($female);
        $this->assertNotNull($gestation);
        $this->assertNull($gestation->end_date);
        $this->assertSame(1, CaravanGestation::where('caravan_id', $female->id)->count());
    }

    public function test_a_calf_that_left_with_its_mother_comes_back_at_her_foot(): void
    {
        [$cow, $calf] = $this->cowWithCalf('VO-03');
        $orderId = $this->registerExit([$this->line($cow, ['calf_decision' => 'WITH_MOTHER'])])->assertSuccessful()->json('id');

        $this->void($orderId)->assertOk();

        $this->assertSame((int) $cow->batch_id, (int) $calf->fresh()->batch_id);
        $this->assertTrue((bool) CaravanLineage::where('caravan_id', $calf->id)->value('is_nursing'));
    }

    public function test_a_calf_weaned_by_the_sale_is_back_at_foot(): void
    {
        [$cow, $calf] = $this->cowWithCalf('VO-04');
        $orderId = $this->registerExit([$this->line($cow, ['calf_decision' => 'STAYS'])])->assertSuccessful()->json('id');
        $this->assertFalse((bool) CaravanLineage::where('caravan_id', $calf->id)->value('is_nursing'));

        $this->void($orderId)->assertOk();

        $lineage = CaravanLineage::where('caravan_id', $calf->id)->firstOrFail();
        $this->assertTrue((bool) $lineage->is_nursing);
        $this->assertNull($lineage->nursing_end_reason);
    }

    public function test_a_female_sold_during_a_service_goes_back_to_the_bulls_waiting_for_her_tacto(): void
    {
        $female = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'identification' => 'VO-05',
            'sex' => AnimalSex::FEMALE->value,
            'category_id' => $this->categoryId('VAQUILLONA'),
        ]);
        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'code' => 'SO-VOID-1',
            'status' => ServiceOrderStatus::APPROVED->value,
            'planned_start_date' => now()->subDays(40)->toDateString(),
            'planned_end_date' => now()->addDays(40)->toDateString(),
            'actual_start_date' => now()->subDays(40)->toDateString(),
            'requested_by_user_id' => $this->user->id,
        ]);
        ServiceOrderBatch::forOrder($order, (int) $this->breedingA->id);
        $exposure = ServiceOrderFemale::create([
            'company_id' => $this->company->id,
            'service_order_id' => $order->id,
            'female_caravan_id' => $female->id,
            'reproductive_status' => 'UNCHECKED',
            'exposed_from' => now()->subDays(40)->toDateString(),
            'exposed_batch_id' => $this->breedingA->id,
        ]);

        $orderId = $this->registerExit([$this->line($female)])->assertSuccessful()->json('id');
        $this->assertSame('SALE', $exposure->fresh()->exit_reason);

        $this->apiAs('GET', "/exit-orders/{$orderId}/void-preview")
            ->assertJsonFragment(['VO-05 vuelve a SO-VOID-1, con los toros.']);
        $this->void($orderId)->assertOk();

        $exposure->refresh();
        $this->assertNull($exposure->exposed_until);
        $this->assertNull($exposure->exit_reason);
        $this->assertSame('UNCHECKED', $exposure->reproductive_status);
        $this->assertSame(1, ServiceOrderFemale::where('female_caravan_id', $female->id)->count());
    }

    public function test_an_animal_that_moved_after_the_sale_blocks_the_void(): void
    {
        $steer = $this->steer('VO-06');
        $orderId = $this->registerExit([$this->line($steer)])->assertSuccessful()->json('id');
        DB::table('caravan_movements')->insert([
            'caravan_id' => $steer->id,
            'company_id' => $this->company->id,
            'renspa' => '',
            'type' => 'TRANSFER',
            'movement_date' => now()->toDateString(),
            'from_batch_id' => $steer->fresh()->batch_id,
            'to_batch_id' => $this->breedingA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->apiAs('GET', "/exit-orders/{$orderId}/void-preview")->assertOk()->assertJsonPath('can_void', false);
        $this->void($orderId)->assertStatus(422)->assertJsonValidationErrors('lines.0.caravan_id');
        $this->assertSame('EXECUTED', DB::table('exit_orders')->where('id', $orderId)->value('status'));
    }

    public function test_a_loaded_dte_is_acknowledged_and_never_blocks(): void
    {
        $steer = $this->steer('VO-07');
        $orderId = $this->registerExit([$this->line($steer)])->assertSuccessful()->json('id');
        $this->apiAs('POST', "/exit-orders/{$orderId}/dtes", ['dte_number' => '123456789', 'dte_date' => now()->toDateString(), 'head_count' => 1])
            ->assertStatus(201);

        $this->apiAs('GET', "/exit-orders/{$orderId}/void-preview")->assertJsonPath('dte_numbers', ['123456789']);
        $this->void($orderId)->assertStatus(422)->assertJsonValidationErrors('dte_acknowledged');
        $this->void($orderId, ['dte_acknowledged' => true])->assertOk()->assertJsonPath('status', 'CANCELLED');
    }

    public function test_the_reason_is_required_and_a_voided_animal_can_be_sold_again(): void
    {
        $steer = $this->steer('VO-08');
        $orderId = $this->registerExit([$this->line($steer)])->assertSuccessful()->json('id');

        $this->void($orderId, ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->void($orderId)->assertOk();
        $this->void($orderId)->assertStatus(422)->assertJsonValidationErrors('status');

        $this->registerExit([$this->line($steer)])->assertSuccessful();
        $this->assertSame(2, ExitOrderAnimal::where('caravan_id', $steer->id)->count());
    }

    /** @param array<string, mixed> $overrides */
    private function void(int $orderId, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', "/exit-orders/{$orderId}/void", $overrides + ['reason' => 'Error de carga']);
    }

    private function batchInPaddock(string $batchName, string $paddockName): Batch
    {
        $batch = Batch::create([
            'company_id' => $this->company->id,
            'name' => $batchName,
            'activity_id' => $this->breedingA->activity_id,
            'batch_type_id' => $this->breedingA->batch_type_id,
            'is_active' => true,
        ]);
        $paddock = Paddock::create(['company_id' => $this->company->id, 'name' => $paddockName, 'kind' => 'PASTURE', 'is_active' => true]);
        BatchPaddockStay::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'paddock_id' => $paddock->id,
            'entered_on' => now()->subDays(30)->toDateString(),
            'source' => 'MANUAL',
        ]);

        return $batch;
    }
}
