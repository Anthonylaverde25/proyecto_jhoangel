<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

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
use Illuminate\Testing\TestResponse;

/** «¿Cómo pasan a Cría?», answered when the tacto of a Recría batch closes. */
class CloseWithBreedingStepTest extends ServiceFieldTestCase
{
    private int $heifer;
    private int $replacement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->heifer = (int) AnimalCategory::updateOrCreate(['code' => 'VAQUILLONA'], ['name' => 'Vaquillona', 'sex' => 'H', 'is_active' => true])->id;
        $this->replacement = (int) AnimalSubcategory::updateOrCreate(['category_id' => $this->heifer, 'code' => 'REPOSICION'], ['name' => 'Reposición', 'target_weight_min' => 270, 'is_active' => true])->id;
    }

    public function test_the_order_does_not_close_until_it_is_answered(): void
    {
        [$orderId, $batch, $ids] = $this->served(3);

        $this->close($orderId, $ids, 2, null)
            ->assertStatus(422)
            ->assertJsonValidationErrors("breeding_steps.{$batch->id}.answer");

        $this->assertSame('APPROVED', $this->statusOf($orderId));
        $this->assertSame(0, CaravanGestation::whereIn('caravan_id', $ids)->count());
    }

    public function test_the_preview_asks_with_the_tactos_about_to_be_loaded(): void
    {
        $west = $this->paddock('Oeste');
        [$orderId, $batch, $ids] = $this->served(3, $west);
        $near = $this->batch('Vientres del Oeste', $this->cria, $west);
        $far = $this->batch('Vientres lejanos', $this->cria, $this->paddock('Sur'));
        $this->batch('Otra recría', $this->recria);
        $only = $this->batch('Sólo novillos', $this->cria);
        $only->update(['batch_type_id' => $this->type('GROWING_ADULT_STEERS')]);

        $this->assertSame([], $this->preview($orderId, []));

        [$question] = $this->preview($orderId, [$ids[0] => true, $ids[1] => true, $ids[2] => false]);
        $this->assertSame($batch->id, $question['batch_id']);
        $this->assertSame([$ids[0], $ids[1]], array_column($question['females'], 'caravan_id'));
        $this->assertSame([false, false], array_column($question['females'], 'asks_replacement'));
        $this->assertNull($question['suggested']);
        $this->assertNull($question['whole_batch_problem']);
        $this->assertSame(1, $question['not_pregnant']);

        $targets = array_column($question['targets'], null, 'id');
        $this->assertSame($near->id, $question['targets'][0]['id']);
        $this->assertTrue($targets[$near->id]['same_paddock']);
        $this->assertSame('Sur', $targets[$far->id]['paddock_name']);
        $this->assertArrayNotHasKey($batch->id, $targets);
        $this->assertArrayNotHasKey($only->id, $targets);
        $this->assertNotContains('Otra recría', array_column($question['targets'], 'name'));
        $this->assertNotContains('Torada', array_column($question['targets'], 'name'));

        $all = $this->preview($orderId, array_fill_keys($ids, true));
        $this->assertSame('WHOLE_BATCH', $all[0]['suggested']);
    }

    public function test_they_go_to_a_new_batch_in_the_same_paddock_and_the_empty_one_stays(): void
    {
        $west = $this->paddock('Oeste');
        [$orderId, $batch, $ids] = $this->served(3, $west);

        $step = $this->close($orderId, $ids, 2, ['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición'])->assertSuccessful()->json('breeding_steps.0');

        $target = Batch::findOrFail($step['target_batch_id']);
        $this->assertSame([$this->cria, $this->type('OPERATIONAL')], [(int) $target->activity_id, (int) $target->batch_type_id]);
        $this->assertSame([$ids[0], $ids[1]], $this->femaleIds($target));
        $this->assertSame([$ids[2]], $this->femaleIds($batch));
        $this->assertSame($west->id, $this->paddockOf($target));

        $transfer = TransferOrder::where('code', $step['order_code'])->firstOrFail();
        $this->assertSame(['EXECUTED', $this->cria], [$transfer->status, (int) $transfer->destination_activity_id]);
        $row = BreedingStep::with('animals')->findOrFail($step['step_id']);
        $this->assertSame(['NEW_BATCH', $orderId, $transfer->id, $this->recria], [$row->kind, $row->service_order_id, $row->transfer_order_id, $row->from_activity_id]);
        $this->assertNotNull($row->animals[0]->caravan_movement_id);
        $this->assertSame('SUCCESS', $this->statusOf($orderId));
        $this->assertSame('2 pasaron de Vaquillonas 3 a Primera parición, en Cría.', $step['message']);
    }

    public function test_the_new_batch_is_placed_even_when_the_bulls_stay_there(): void
    {
        $west = $this->paddock('Oeste');
        [$orderId, , $ids] = $this->served(2, $west);

        $step = $this->close($orderId, $ids, 2, ['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición'], ['bull_action' => 'STAY'])->assertSuccessful()->json('breeding_steps.0');

        $this->assertSame($west->id, $this->paddockOf(Batch::findOrFail($step['target_batch_id'])));
    }

    public function test_only_some_go_to_an_existing_batch_and_the_others_are_for_sale(): void
    {
        [$orderId, $batch, $ids] = $this->served(4, replacement: false);
        $target = $this->batch('Vientres del Sur', $this->cria, $this->paddock('Sur'));
        $answer = ['answer' => 'EXISTING_BATCH', 'target_batch_id' => $target->id, 'caravan_ids' => [$ids[0], $ids[1]]];

        $this->close($orderId, $ids, 3, $answer)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$batch->id}.rest");
        $answer['rest'] = 'FOR_SALE';
        $this->close($orderId, $ids, 3, $answer)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$batch->id}.to_replacement");
        // The empty one is not one of the pregnant ones.
        $this->close($orderId, $ids, 3, ['caravan_ids' => [$ids[3]], 'to_replacement' => true] + $answer)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$batch->id}.caravan_ids");
        $this->close($orderId, $ids, 3, ['target_batch_id' => $batch->id, 'to_replacement' => true] + $answer)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$batch->id}.target_batch_id");
        $this->assertSame('APPROVED', $this->statusOf($orderId));

        $this->close($orderId, $ids, 3, $answer + ['to_replacement' => true])->assertSuccessful();

        $this->assertSame([$ids[0], $ids[1]], $this->femaleIds($target));
        $this->assertSame($this->replacement, (int) Caravan::find($ids[0])->subcategory_id);
        $this->assertNull(Caravan::find($ids[2])->subcategory_id);
        $this->assertNotNull(CaravanGestation::where('caravan_id', $ids[2])->value('kept_for_sale_at'));
        $this->assertNull(CaravanGestation::where('caravan_id', $ids[0])->value('kept_for_sale_at'));
    }

    public function test_the_whole_batch_becomes_cria_without_moving_anybody(): void
    {
        $west = $this->paddock('Oeste');
        [$orderId, $batch, $ids] = $this->served(3, $west);
        $batch->update(['batch_type_id' => $this->type('GROWING_REPLACEMENT_FEMALES')]);
        $movements = CaravanMovement::whereIn('caravan_id', $ids)->count();

        $step = $this->close($orderId, $ids, 2, ['answer' => 'WHOLE_BATCH'])->assertSuccessful()->json('breeding_steps.0');

        $batch->refresh();
        $this->assertSame([$this->cria, $this->type('OPERATIONAL')], [(int) $batch->activity_id, (int) $batch->batch_type_id]);
        $this->assertSame($ids, $this->femaleIds($batch));
        $this->assertSame($west->id, $this->paddockOf($batch));
        $this->assertSame($movements, CaravanMovement::whereIn('caravan_id', $ids)->count());
        $this->assertNull($step['order_code']);

        $row = BreedingStep::with('animals')->findOrFail($step['step_id']);
        $this->assertSame($this->type('GROWING_REPLACEMENT_FEMALES'), $row->from_batch_type_id);
        $this->assertSame([true, true, false], $row->animals->pluck('was_pregnant')->all());
    }

    public function test_the_whole_batch_is_refused_when_there_are_males(): void
    {
        [$orderId, $batch, $ids] = $this->served(2);
        Caravan::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => 'NOV-1', 'sex' => 'M']);

        $this->assertSame('Hay un macho en el lote.', $this->preview($orderId, array_fill_keys($ids, true))[0]['whole_batch_problem']);
        $this->close($orderId, $ids, 2, ['answer' => 'WHOLE_BATCH'])->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$batch->id}.answer");
        $this->assertSame($this->recria, (int) $batch->fresh()->activity_id);
    }

    public function test_one_pregnant_since_before_this_service_is_asked_and_can_pass(): void
    {
        $north = $this->paddock('Norte');
        $cows = $this->batch('Vientres', $this->cria, $north, 1);
        $heifers = $this->batch('Vaquillonas 1', $this->recria, $this->paddock('Este'), 1);
        [$id] = $this->femaleIds($heifers);
        Caravan::whereKey($id)->update(['category_id' => $this->heifer, 'subcategory_id' => $this->replacement]);
        $this->start($cows, [self::BULL_1], day: -160)->assertStatus(201);
        $this->move($heifers, $north, day: -150, decisions: $this->answer("batch:{$heifers->id}", 'ACCEPT'))->assertOk();
        $this->move($heifers, $this->paddock('Sur'), day: -147)->assertOk();
        $orderId = (int) $this->start($heifers, [self::BULL_2], day: -120)->assertStatus(201)->json('id');
        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", ['withdrawal_date' => $this->day(-30)])->assertSuccessful();

        // Her pregnancy goes to the order of the cows, still open: she is asked about here all the same.
        $close = [
            'closing_date' => $this->day(0),
            'diagnoses' => [['caravan_id' => $id, 'is_pregnant' => true, 'gestation_months' => 5]],
            'conception_origins' => [['female_caravan_id' => $id, 'origin' => 'BEFORE']],
        ];
        $this->assertSame([$id], array_column($this->preview($orderId, [$id => true])[0]['females'], 'caravan_id'));
        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", $close)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$heifers->id}.answer");
        $step = ['batch_id' => $heifers->id, 'answer' => 'EXISTING_BATCH', 'target_batch_id' => $cows->id];
        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", $close + ['breeding_steps' => [$step]])->assertSuccessful();
        $this->assertContains($id, $this->femaleIds($cows));
    }

    public function test_deciding_later_closes_and_changes_nothing(): void
    {
        [$orderId, $batch, $ids] = $this->served(2);

        $this->close($orderId, $ids, 2, ['answer' => 'LATER'])->assertSuccessful()
            ->assertJsonPath('breeding_steps.0.message', '2 preñadas quedan en Vaquillonas 3, a decidir.');

        $this->assertSame('SUCCESS', $this->statusOf($orderId));
        $this->assertSame($ids, $this->femaleIds($batch));
        $this->assertSame(0, BreedingStep::count());
    }

    public function test_by_ai_it_asks_one_thing_at_a_time_and_records_nothing_until_it_is_answered(): void
    {
        [$orderId, $batch, $ids] = $this->served(4, replacement: false);
        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", ['withdrawal_date' => $this->day(-10)])->assertSuccessful();
        $tags = Caravan::whereIn('id', $ids)->orderBy('id')->pluck('identification')->all();
        $said = ['closing_date' => $this->day(0), 'pregnant' => array_slice($tags, 0, 3), 'empties' => [$tags[3]]];
        $ask = fn (array $step, bool $dryRun = true): TestResponse => $this->apiAs('POST', "/service-orders/{$orderId}/ai-close", $said + ['dry_run' => $dryRun, 'breeding_steps' => $step === [] ? [] : [['batch_id' => $batch->id] + $step]]);
        $missing = static fn (TestResponse $r): array => array_keys($r->assertOk()->assertJsonPath('data.missing', ['BREEDING_STEP'])->json('data.breeding_questions.0.missing'));

        $this->assertSame(['answer'], $missing($ask([])));
        $step = ['answer' => 'NEW_BATCH', 'except' => [$tags[2]]];
        $this->assertSame(['rest'], $missing($ask($step)));
        $this->assertSame(['to_replacement'], $missing($ask($step += ['rest' => 'LATER'])));
        $this->assertSame(['new_batch_name'], $missing($ask($step += ['to_replacement' => false])));
        $this->assertStringContainsString('no es una de las preñadas', $ask(['answer' => 'NEW_BATCH', 'caravans' => [$tags[3]]])->json('data.problems.0.message'));
        $this->assertStringContainsString('Poné el nombre del lote nuevo', $ask($step, false)->assertStatus(422)->json('message'));

        $step += ['new_batch_name' => 'Primera parición'];
        $ask($step)->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.breeding_steps.0.passed', 2);
        $this->assertFalse(Batch::where('name', 'Primera parición')->exists());

        $ask($step, false)->assertStatus(201)->assertJsonPath('data.closed', true);
        $this->assertSame([$ids[0], $ids[1]], $this->femaleIds(Batch::where('name', 'Primera parición')->sole()));
    }

    public function test_a_cria_batch_is_not_asked(): void
    {
        [$orderId, , $ids] = $this->served(2, activity: $this->cria);

        $this->assertSame([], $this->preview($orderId, array_fill_keys($ids, true)));
        $this->close($orderId, $ids, 2, null)->assertSuccessful()->assertJsonPath('breeding_steps', []);
    }

    /** @return array{0: int, 1: Batch, 2: list<int>} */
    private function served(int $heifers, ?Paddock $paddock = null, bool $replacement = true, ?int $activity = null): array
    {
        $batch = $this->batch('Vaquillonas 3', $activity ?? $this->recria, $paddock, $heifers);
        Caravan::where('batch_id', $batch->id)->update(['category_id' => $this->heifer, 'subcategory_id' => $replacement ? $this->replacement : null]);
        $decisions = $replacement ? [] : $this->answer("heifers:{$batch->id}", 'DECIDE_LATER');
        $orderId = (int) $this->start($batch, day: -90, decisions: $decisions)->assertSuccessful()->json('id');

        return [$orderId, $batch, $this->femaleIds($batch)];
    }

    /**
     * Closes today with the first ones pregnant and the others empty.
     *
     * @param list<int> $ids
     * @param array<string, mixed>|null $answer
     * @param array<string, mixed> $extra
     */
    private function close(int $orderId, array $ids, int $pregnant, ?array $answer, array $extra = []): TestResponse
    {
        $diagnoses = [];
        foreach ($ids as $i => $id) {
            $diagnoses[] = ['caravan_id' => $id, 'is_pregnant' => $i < $pregnant, 'gestation_months' => $i < $pregnant ? 2 : null];
        }
        $batchId = (int) Caravan::find($ids[0])->batch_id;

        return $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", $extra + [
            'closing_date' => $this->day(0),
            'diagnoses' => $diagnoses,
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->torada->id,
            'breeding_steps' => $answer !== null ? [['batch_id' => $batchId] + $answer] : [],
        ]);
    }

    /**
     * @param array<int, bool> $loading
     * @return list<array<string, mixed>>
     */
    private function preview(int $orderId, array $loading): array
    {
        return $this->apiAs('POST', "/service-orders/{$orderId}/closing-preview", [
            'closing_date' => $this->day(0),
            'diagnoses' => array_map(static fn (int $id): array => ['caravan_id' => $id, 'is_pregnant' => $loading[$id]], array_keys($loading)),
        ])->assertSuccessful()->json('data.breeding_questions');
    }

    private function type(string $code): int
    {
        return (int) BatchType::withoutGlobalScopes()->where('code', $code)->value('id');
    }

    private function paddockOf(Batch $batch): ?int
    {
        $id = BatchPaddockStay::where('batch_id', $batch->id)->whereNull('left_on')->value('paddock_id');

        return $id !== null ? (int) $id : null;
    }
}
