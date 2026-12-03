<?php

declare(strict_types=1);

namespace Tests\Feature\WeaningOrders;

use App\Models\Batch;
use App\Models\BatchType;
use App\Models\CaravanLineage;
use App\Models\CaravanWeight;
use App\Models\WeaningOrder;
use Illuminate\Support\Facades\DB;

/**
 * Weanings dictated to an AI client: checked first (nothing written, no trace), then recorded
 * through the same use cases as the screen, with each doubt about the calf the user named.
 */
class AiWeaningTest extends WeaningOrderTestCase
{
    public function test_a_dictated_weaning_is_checked_then_registered_with_its_weights(): void
    {
        $male = $this->nursingCalf('AIW-T-10', 'M');
        $female = $this->nursingCalf('AIW-T-11', 'H');
        $payload = [
            'weaning_date' => now()->subDay()->toDateString(),
            'weaning_type' => 'TRADITIONAL',
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'AIW-T-10', 'weight' => 185], ['caravan' => 'aiw t 11', 'weight' => 170, 'notes' => 'flaca']],
        ];

        $check = $this->apiAs('POST', '/weaning-orders/ai-register', [...$payload, 'dry_run' => true]);

        $check->assertOk()
            ->assertJsonPath('data.recorded', false)
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.orders.0.activity', 'Cría')
            ->assertJsonPath('data.orders.0.code', null)
            ->assertJsonPath('data.orders.0.destinations.0.batch', 'Destete Existente WO')
            ->assertJsonPath('data.orders.0.destinations.0.head_count', 2);
        $this->assertSame(0, WeaningOrder::count());
        $this->assertSame(0, DB::table('ai_client_writes')->count());
        $this->assertTrue((bool) CaravanLineage::where('caravan_id', $male->id)->value('is_nursing'));

        $done = $this->apiAs('POST', '/weaning-orders/ai-register', $payload);

        $done->assertCreated()->assertJsonPath('data.recorded', true);
        $this->assertNotNull($done->json('data.orders.0.code'));
        $this->assertSame(1, WeaningOrder::count());
        $this->assertFalse((bool) CaravanLineage::where('caravan_id', $female->id)->value('is_nursing'));
        $this->assertSame($this->weaningBatch->id, (int) $male->fresh()->batch_id);
        $this->assertEquals(185.0, (float) CaravanWeight::where('caravan_id', $male->id)->where('current', true)->value('weight'));

        $trace = DB::table('ai_client_writes')->where('action', 'weaning.register')->first();
        $this->assertNotNull($trace);
    }

    public function test_doubts_come_back_with_the_tag_the_user_said(): void
    {
        $this->nursingCalf('AIW-T-20', 'M');
        $this->nursingCalf('AIW-T-21', 'M');
        $heifers = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Recría Vaquillonas AIW',
            'activity_id' => $this->activityId('RECRIA'),
            'batch_type_id' => (int) BatchType::withoutGlobalScopes()->where('code', 'GROWING_HEIFERS')->value('id'),
            'is_confined' => false,
            'is_active' => true,
        ]);
        $this->nursingCalf('AIW-T-22', 'H');

        $check = $this->apiAs('POST', '/weaning-orders/ai-register', [
            'dry_run' => true,
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'v', 'target_batch_id' => $heifers->id]],
            'calves' => [
                ['caravan' => '999'],                                  // no calf
                ['caravan' => 'AIW-T-20', 'category' => 'novillito'],  // entire: torito, not novillito
                ['caravan' => 'AIW-T-22'],                             // keeps Ternero: a heifer batch refuses it
            ],
        ]);

        $check->assertOk();
        $problems = collect($check->json('data.problems'));
        $this->assertSame('NOT_FOUND', $problems->firstWhere('said', '999')['kind']);
        $this->assertSame('CATEGORY_UNKNOWN', $problems->firstWhere('said', 'AIW-T-20')['kind']);
        $this->assertStringContainsString('Torito', $problems->firstWhere('said', 'AIW-T-20')['message']);
        $this->assertSame('BATCH_DOES_NOT_TAKE_CATEGORY', $problems->firstWhere('said', 'AIW-T-22')['kind']);

        // Recording with doubts writes nothing.
        $this->apiAs('POST', '/weaning-orders/ai-register', [
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'v', 'target_batch_id' => $heifers->id]],
            'calves' => [['caravan' => 'AIW-T-22']],
        ])->assertStatus(422);
        $this->assertSame(0, WeaningOrder::count());

        // Said as Vaquillona, she fits.
        $this->apiAs('POST', '/weaning-orders/ai-register', [
            'dry_run' => true,
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'v', 'target_batch_id' => $heifers->id]],
            'calves' => [['caravan' => 'AIW-T-22', 'category' => 'Vaquillona']],
        ])->assertOk()
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.results.0.new_category_name', 'Vaquillona')
            ->assertJsonPath('data.orders.0.activity', 'Recría');
    }

    public function test_a_calf_of_an_open_order_is_weaned_with_that_order(): void
    {
        $calves = [$this->nursingCalf('AIW-T-30', 'M'), $this->nursingCalf('AIW-T-31', 'H'), $this->nursingCalf('AIW-T-32', 'M')];
        $code = $this->emitSingle($calves)->assertCreated()->json('code');

        $this->apiAs('POST', '/weaning-orders/ai-register', [
            'dry_run' => true,
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'AIW-T-30']],
        ])->assertOk()->assertJsonPath('data.problems.0.kind', 'IN_OPEN_ORDER');

        // "De la orden, todas menos la 32": the number of the order alone names it.
        $number = substr((string) $code, -4);
        $payload = [
            'order' => $number,
            'weaning_date' => now()->toDateString(),
            'all' => true,
            'except' => ['AIW-T-32'],
            'calves' => [['caravan' => 'AIW-T-30', 'weight' => 190]],
        ];

        $this->apiAs('POST', '/weaning-orders/ai-execute', [...$payload, 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.order.code', $code)
            ->assertJsonPath('data.outcome.head_count', 2)
            ->assertJsonPath('data.outcome.pending_after', 1)
            ->assertJsonPath('data.left_out.0.identification', 'AIW-T-32');
        $this->assertTrue((bool) CaravanLineage::where('caravan_id', $calves[0]->id)->value('is_nursing'));

        $this->apiAs('POST', '/weaning-orders/ai-execute', $payload)->assertCreated()->assertJsonPath('data.recorded', true);

        $this->assertFalse((bool) CaravanLineage::where('caravan_id', $calves[0]->id)->value('is_nursing'));
        $this->assertTrue((bool) CaravanLineage::where('caravan_id', $calves[2]->id)->value('is_nursing'));
        $this->assertEquals(190.0, (float) CaravanWeight::where('caravan_id', $calves[0]->id)->where('current', true)->value('weight'));
        $this->assertNotNull(DB::table('ai_client_writes')->where('action', 'weaning.execute')->first());
    }

    public function test_an_order_that_decides_the_category_at_the_chute_asks_it_for_each_calf(): void
    {
        $male = $this->nursingCalf('AIW-T-40', 'M');
        $female = $this->nursingCalf('AIW-T-41', 'H');
        $code = $this->emitSingle([$male, $female], ['category_mode' => 'AT_CHUTE'])->assertCreated()->json('code');

        $check = $this->apiAs('POST', '/weaning-orders/ai-execute', [
            'dry_run' => true,
            'order' => $code,
            'weaning_date' => now()->toDateString(),
            'all' => true,
            'calves' => [['caravan' => 'AIW-T-40', 'category' => 'torito']],
        ]);

        $check->assertOk()->assertJsonPath('data.problems.0.kind', 'CATEGORY_MISSING')
            ->assertJsonPath('data.problems.0.said', 'AIW-T-41');

        $this->apiAs('POST', '/weaning-orders/ai-execute', [
            'order' => $code,
            'weaning_date' => now()->toDateString(),
            'all' => true,
            'calves' => [['caravan' => 'AIW-T-40', 'category' => 'torito']],
            'keep_rest' => true,
        ])->assertCreated();

        $this->assertSame($this->categoryId('TORITO'), (int) $male->fresh()->category_id);
        $this->assertSame($this->categoryId('TERNERO'), (int) $female->fresh()->category_id);
    }

    public function test_a_calf_already_weaned_says_when_and_with_which_order(): void
    {
        $this->nursingCalf('AIW-T-60', 'M');
        $this->nursingCalf('AIW-T-61', 'M');
        $day = now()->subDays(2)->toDateString();
        $code = $this->apiAs('POST', '/weaning-orders/ai-register', [
            'weaning_date' => $day,
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'AIW-T-60']],
        ])->assertCreated()->json('data.orders.0.code');

        // Dictated again for a new weaning: not "unknown", but weaned, when and with which order.
        $again = $this->apiAs('POST', '/weaning-orders/ai-register', [
            'dry_run' => true,
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'AIW-T-60'], ['caravan' => 'AIW-T-61']],
        ])->assertOk();

        $again->assertJsonPath('data.problems.0.kind', 'ALREADY_WEANED')
            ->assertJsonPath('data.problems.0.said', 'AIW-T-60')
            ->assertJsonPath('data.results.0.identification', 'AIW-T-61');
        $message = $again->json('data.problems.0.message');
        $this->assertStringContainsString((string) $code, $message);
        $this->assertStringContainsString(date('d/m/Y', strtotime($day)), $message);
        $this->assertStringContainsString('Destete Existente WO', $message);

        // A tag that names nobody stays unknown.
        $this->apiAs('POST', '/weaning-orders/ai-register', [
            'dry_run' => true,
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'NADIE-99']],
        ])->assertJsonPath('data.problems.0.kind', 'NOT_FOUND');
    }

    public function test_a_calf_already_weaned_with_the_order_says_so_when_named_again(): void
    {
        $calves = [$this->nursingCalf('AIW-T-70', 'M'), $this->nursingCalf('AIW-T-71', 'M')];
        $code = $this->emitSingle($calves)->assertCreated()->json('code');
        $this->apiAs('POST', '/weaning-orders/ai-execute', [
            'order' => $code, 'weaning_date' => now()->toDateString(), 'calves' => [['caravan' => 'AIW-T-70']],
        ])->assertCreated();

        $this->apiAs('POST', '/weaning-orders/ai-execute', [
            'dry_run' => true, 'order' => $code, 'weaning_date' => now()->toDateString(), 'calves' => [['caravan' => 'AIW-T-70']],
        ])->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'ALREADY_WEANED')
            ->assertJsonPath('data.problems.0.message', fn (string $m) => str_contains($m, "con la orden {$code}"));
    }

    public function test_an_unknown_order_lists_the_open_ones(): void
    {
        $code = $this->emitSingle([$this->nursingCalf('AIW-T-50', 'M')])->json('code');

        $this->apiAs('POST', '/weaning-orders/ai-execute', [
            'dry_run' => true,
            'order' => 'DS-19990101-0099',
            'weaning_date' => now()->toDateString(),
            'all' => true,
        ])->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'ORDER_NOT_FOUND')
            ->assertJsonPath('data.problems.0.message', fn (string $m) => str_contains($m, (string) $code));
    }
}
