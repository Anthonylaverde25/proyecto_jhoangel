<?php

declare(strict_types=1);

namespace Tests\Feature\Batches;

use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\BatchType;
use App\Models\BreedingStep;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanMovement;
use App\Models\Paddock;
use App\Models\TransferOrder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ServiceOrders\ServiceFieldTestCase;

/** «Deshacer paso a Cría». */
class VoidBreedingStepTest extends ServiceFieldTestCase
{
    private Batch $heifers;
    private Paddock $east;
    private int $heifer;
    private int $replacement;
    /** @var list<int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->heifer = (int) AnimalCategory::updateOrCreate(['code' => 'VAQUILLONA'], ['name' => 'Vaquillona', 'sex' => 'H', 'is_active' => true, 'is_reproductive' => true])->id;
        $this->replacement = (int) AnimalSubcategory::updateOrCreate(['category_id' => $this->heifer, 'code' => 'REPOSICION'], ['name' => 'Reposición', 'is_active' => true])->id;
        $this->east = $this->paddock('Este');
        $this->heifers = $this->batch('Vaquillonas 6', $this->recria, $this->east, 3);
        $this->ids = $this->femaleIds($this->heifers);
        Caravan::whereIn('id', $this->ids)->update(['category_id' => $this->heifer, 'batch_assigned_at' => $this->day(-60)]);
        foreach ($this->ids as $id) {
            CaravanGestation::create(['caravan_id' => $id, 'is_current' => true, 'start_date' => $this->day(-120)]);
        }
    }

    public function test_they_go_back_as_if_they_had_not_passed(): void
    {
        $step = $this->pass(['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición', 'to_replacement' => true]);
        $this->assertNull(BatchPaddockStay::where('batch_id', $this->heifers->id)->whereNull('left_on')->first());
        $this->assertCount(3, $this->report());
        // Weighed and moved to another paddock since then: it does not matter.
        $target = Batch::findOrFail($step['target_batch_id']);
        $this->move($target, $this->paddock('Sur'), day: -1)->assertOk();

        $preview = $this->preview($step['step_id']);
        $this->assertTrue($preview['can_void']);
        $this->assertSame([
            '3 animales vuelven a Vaquillonas 6.',
            'Vaquillonas 6 vuelve a Este.',
            'Primera parición queda vacío y se cierra.',
            '3 dejan de ser de Reposición y vuelven a su categoría anterior.',
            'Vuelve el aviso de preñadas en Recría, para decidir de nuevo.',
        ], $preview['effects']);

        $this->apiAs('POST', "/breeding-steps/{$step['step_id']}/void", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->undo($step['step_id'])->assertOk()->assertJsonPath('data.message', 'Se deshizo el paso a Cría: volvieron a Vaquillonas 6.');

        $this->assertSame($this->ids, $this->femaleIds($this->heifers));
        $this->assertSame([[$this->heifer, null]], Caravan::whereIn('id', $this->ids)->get()->map(static fn (Caravan $c): array => [$c->category_id, $c->subcategory_id])->unique()->values()->all());
        $this->assertSame($this->east->id, (int) BatchPaddockStay::where('batch_id', $this->heifers->id)->whereNull('left_on')->value('paddock_id'));
        $this->assertFalse((bool) $target->fresh()->is_active);
        $this->assertFalse(BatchPaddockStay::where('batch_id', $target->id)->whereNull('left_on')->exists());
        $order = TransferOrder::where('code', $step['order_code'])->sole();
        $this->assertSame(['CANCELLED', 'Me equivoqué de lote'], [$order->status, $order->closing_reason]);
        $this->assertSame(3, CaravanMovement::where('type', 'TRANSFER_VOID')->whereDate('movement_date', $this->day(-5))->count());
        $this->assertSame([], $this->report());
        $this->assertNotNull(BreedingStep::findOrFail($step['step_id'])->voided_at);

        // Decided again.
        $this->assertSame(3, $this->apiAs('GET', '/batches/breeding-pending')->json('data.0.pregnant'));
        $this->undo($step['step_id'])->assertStatus(422);
        $this->pass(['answer' => 'WHOLE_BATCH', 'to_replacement' => true]);
    }

    public function test_one_that_calved_or_left_blocks_it(): void
    {
        $target = $this->batch('Vientres', $this->cria);
        $step = $this->pass(['answer' => 'EXISTING_BATCH', 'target_batch_id' => $target->id, 'to_replacement' => false]);
        $other = $this->batch('Otro', $this->cria);
        $this->apiAs('POST', '/caravans/bulk-transfer', ['caravan_ids' => [$this->ids[0]], 'batch_id' => $other->id, 'target_batch_id' => $other->id, 'movement_date' => $this->day(-1)])->assertSuccessful();
        CaravanGestation::where('caravan_id', $this->ids[1])->update(['is_current' => false, 'success' => true, 'end_date' => $this->day(-1)]);

        $preview = $this->preview($step['step_id']);
        $this->assertFalse($preview['can_void']);
        $this->assertStringContainsString('ya salió de Vientres', $preview['blockers'][0]);
        $this->assertStringContainsString('ya parió', $preview['blockers'][1]);
        $this->undo($step['step_id'])->assertStatus(422);
        $this->assertCount(2, $this->femaleIds($target));
    }

    public function test_a_calving_of_the_same_day_blocks_only_who_passed_pregnant(): void
    {
        // Calved in Recría in the morning and passed with the others that day: undoing is fine.
        CaravanGestation::where('caravan_id', $this->ids[0])->update(['is_current' => false, 'success' => true, 'end_date' => $this->day(-5)]);
        $calf = $this->female($this->heifers, 'CRIA-1');
        DB::table('caravan_lineage')->insert(['caravan_id' => $calf->id, 'mother_id' => $this->ids[0], 'birth_date' => $this->day(-5), 'is_nursing' => true, 'created_at' => now(), 'updated_at' => now()]);
        $step = $this->pass(['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición', 'to_replacement' => false]);
        $this->assertTrue($this->preview($step['step_id'])['can_void']);

        // This one passed pregnant and calved in Cría later that day.
        CaravanGestation::where('caravan_id', $this->ids[1])->update(['is_current' => false, 'success' => true, 'end_date' => $this->day(-5)]);
        $tag = Caravan::find($this->ids[1])->identification;
        $this->assertSame(["{$tag} ya parió en Cría."], $this->preview($step['step_id'])['blockers']);
    }

    public function test_the_whole_batch_goes_back_to_recria_and_to_its_type(): void
    {
        $type = (int) BatchType::withoutGlobalScopes()->where('code', 'GROWING_REPLACEMENT_FEMALES')->value('id');
        $this->heifers->update(['batch_type_id' => $type]);
        $step = $this->pass(['answer' => 'WHOLE_BATCH', 'to_replacement' => true]);

        // A cow came in since then: that type does not take her.
        $cow = $this->female($this->heifers, 'VACA-9', ['category_id' => AnimalCategory::where('code', 'VACA')->value('id')]);
        $this->assertStringContainsString('VACA-9 entró después', $this->preview($step['step_id'])['blockers'][0]);
        $cow->update(['batch_id' => $this->torada->id]);
        // One was changed by hand later: she keeps it.
        Caravan::whereKey($this->ids[2])->update(['category_id' => AnimalCategory::where('code', 'VACA')->value('id'), 'subcategory_id' => null]);

        $this->assertSame([['id' => $step['step_id'], 'kind' => 'WHOLE_BATCH', 'stepped_on' => $this->day(-5), 'animals' => 3, 'source_batch_name' => 'Vaquillonas 6', 'target_batch_name' => 'Vaquillonas 6']], $this->apiAs('GET', "/breeding-steps?batch_id={$this->heifers->id}")->assertOk()->json('data'));
        $this->undo($step['step_id'])->assertOk()->assertJsonPath('data.message', 'Se deshizo el paso a Cría: Vaquillonas 6 volvió a Recría.');

        $this->heifers->refresh();
        $this->assertSame([$this->recria, $type], [(int) $this->heifers->activity_id, (int) $this->heifers->batch_type_id]);
        $this->assertNull(Caravan::find($this->ids[0])->subcategory_id);
        $this->assertNotSame($this->heifer, (int) Caravan::find($this->ids[2])->category_id);
        $this->assertSame([], $this->report());
        $this->assertSame([], $this->apiAs('GET', "/breeding-steps?batch_id={$this->heifers->id}")->json('data'));
    }

    /** @param array<string, mixed> $answer @return array<string, mixed> */
    private function pass(array $answer): array
    {
        return $this->apiAs('POST', "/batches/{$this->heifers->id}/breeding-step", ['date' => $this->day(-5)] + $answer)->assertStatus(201)->json('data');
    }

    /** @return array<string, mixed> */
    private function preview(int $stepId): array
    {
        return $this->apiAs('GET', "/breeding-steps/{$stepId}/void-preview")->assertOk()->json('data');
    }

    private function undo(int $stepId): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', "/breeding-steps/{$stepId}/void", ['reason' => 'Me equivoqué de lote']);
    }

    /** @return list<array<string, mixed>> what the report between activities tells of Recría to Cría */
    private function report(): array
    {
        return $this->apiAs('GET', "/activities/movements?from_activity_id={$this->recria}&to_activity_id={$this->cria}")->assertOk()->json();
    }
}
