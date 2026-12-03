<?php

declare(strict_types=1);

namespace Tests\Feature\WeaningOrders;

use App\Models\Batch;
use App\Models\BatchWeight;
use App\Models\Caravan;

/**
 * Where the calves go (one weaning batch for all, or one per calf) and whether their category
 * changes (kept, declared on the order, or decided at the chute).
 */
class WeaningOrderDestinationsAndCategoriesTest extends WeaningOrderTestCase
{
    public function test_per_animal_takes_calves_of_two_breeding_batches_into_an_existing_and_a_new_batch(): void
    {
        $male = $this->nursingCalf('WO-PA1', 'M');
        $female = $this->nursingCalf('WO-PA2', 'H', $this->breedingB);

        $order = $this->apiAs('POST', '/weaning-orders', [
            'issue' => true,
            'destination_mode' => 'per_animal',
            'weaning_date' => now()->toDateString(),
            'destinations' => [
                ['key' => 'machos', 'label' => '', 'target_batch_id' => $this->weaningBatch->id],
                ['key' => 'hembras', 'label' => '', 'new_batch_name' => 'Destete Hembras WO', 'is_confined' => false],
            ],
            'animals' => [
                ['caravan_id' => $male->id, 'destination_key' => 'machos'],
                ['caravan_id' => $female->id, 'destination_key' => 'hembras'],
            ],
        ]);

        $order->assertStatus(201);
        $this->assertSame(['Destete Existente WO', 'Destete Hembras WO'], array_column($order->json('destinations'), 'label'));

        $result = $this->apiAs('POST', '/weaning-orders/' . $order->json('id') . '/execute', [
            'animals' => [['caravan_id' => $male->id, 'weight' => 190], ['caravan_id' => $female->id, 'weight' => 170]],
        ]);

        $result->assertStatus(201);
        $this->assertCount(2, $result->json('data.destinations'));

        $created = Batch::where('name', 'Destete Hembras WO')->firstOrFail();
        $this->assertSame($this->weaningTypeId, (int) $created->batch_type_id);
        $this->assertFalse((bool) $created->is_confined);
        $this->assertSame($this->activityId('CRIA'), (int) $created->activity_id);
        $this->assertSame($this->weaningBatch->id, (int) $male->fresh()->batch_id);
        $this->assertSame($created->id, (int) $female->fresh()->batch_id);

        // The destination remembers the batch it created, for a later round.
        $detail = $this->apiAs('GET', '/weaning-orders/' . $order->json('id'));
        $this->assertSame($created->id, collect($detail->json('destinations'))->firstWhere('label', 'Destete Hembras WO')['resolved_batch_id']);

        // Both breeding batches lose their calf, and it shows on their curve.
        foreach ([$this->breedingA, $this->breedingB] as $batch) {
            $this->assertTrue(
                BatchWeight::where('batch_id', $batch->id)->where('type', 'MOVEMENT_OUT')->exists(),
                "El rodeo {$batch->name} no registró la salida de sus crías."
            );
        }
    }

    public function test_a_calf_left_for_the_chute_cannot_be_executed_from_the_screen(): void
    {
        $decided = $this->nursingCalf('WO-CH1', 'M');
        $atChute = $this->nursingCalf('WO-CH2', 'M');

        $id = $this->apiAs('POST', '/weaning-orders', [
            'issue' => true,
            'destination_mode' => 'per_animal',
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'a', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => [
                ['caravan_id' => $decided->id, 'destination_key' => 'a'],
                ['caravan_id' => $atChute->id, 'destination_key' => null],
            ],
        ])->assertStatus(201)->assertJsonPath('unassigned_head_count', 1)->json('id');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute")->assertStatus(422)->assertJsonPath('code', 'DESTINATION_MISSING');
        $this->assertTrue($this->isNursing($decided));
    }

    public function test_a_new_batch_without_management_system_is_asked_before_executing(): void
    {
        $calf = $this->nursingCalf('WO-MS1', 'M');

        $id = $this->emitSingle([$calf], [
            'destinations' => [['key' => 'd1', 'label' => '', 'new_batch_name' => 'Destete Sin Manejo WO']],
        ])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute")->assertStatus(422)->assertJsonPath('code', 'NEW_BATCH_INCOMPLETE');
        $this->assertFalse(Batch::where('name', 'Destete Sin Manejo WO')->exists());
    }

    public function test_the_category_is_kept_by_default(): void
    {
        $calf = $this->nursingCalf('WO-K1', 'M');
        $id = $this->emitSingle([$calf])->assertJsonPath('category_mode', 'KEEP')->json('id');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute")->assertStatus(201);

        $this->assertSame($this->categoryId('TERNERO'), (int) $calf->fresh()->category_id);
    }

    public function test_a_declared_order_changes_each_calf_to_its_own_category(): void
    {
        $male = $this->nursingCalf('WO-DC1', 'M');
        $female = $this->nursingCalf('WO-DC2', 'H');
        $keeps = $this->nursingCalf('WO-DC3', 'M');
        $this->castrate($male);
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');

        $order = $this->emitSingle([$male, $female, $keeps], [
            'category_mode' => 'DECLARED',
            'animals' => [
                ['caravan_id' => $male->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('NOVILLITO')],
                ['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $reposicion],
                ['caravan_id' => $keeps->id, 'destination_key' => 'd1'],
            ],
        ]);

        $order->assertStatus(201);
        $labels = collect($order->json('animals'))->pluck('target_category_label', 'identification')->all();
        $this->assertSame('Vaquillona / Reposición', $labels['WO-DC2']);
        $this->assertNull($labels['WO-DC3']);

        $this->apiAs('POST', '/weaning-orders/' . $order->json('id') . '/execute')->assertStatus(201);

        $this->assertSame($this->categoryId('NOVILLITO'), (int) $male->fresh()->category_id);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $female->fresh()->category_id);
        $this->assertSame($reposicion, (int) $female->fresh()->subcategory_id);
        $this->assertSame($this->categoryId('TERNERO'), (int) $keeps->fresh()->category_id);
    }

    public function test_a_declared_category_of_the_other_sex_is_refused(): void
    {
        $female = $this->nursingCalf('WO-DS1', 'H');

        $this->emitSingle([$female], [
            'category_mode' => 'DECLARED',
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('NOVILLITO')]],
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_TARGET_INVALID');
    }

    public function test_an_order_decided_at_the_chute_needs_a_decision_for_every_calf_when_executed_from_the_screen(): void
    {
        $male = $this->nursingCalf('WO-AC1', 'M');
        $female = $this->nursingCalf('WO-AC2', 'H');
        $this->castrate($male);
        $id = $this->emitSingle([$male, $female], ['category_mode' => 'AT_CHUTE'])->json('id');

        // Nobody decided: refused, instead of weaning with a category nobody chose.
        $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [['caravan_id' => $male->id, 'category_id' => $this->categoryId('NOVILLITO')]],
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_DECISION_MISSING');

        // "Sin cambio" is a decision: the female is sent without a category.
        $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [
                ['caravan_id' => $male->id, 'category_id' => $this->categoryId('NOVILLITO')],
                ['caravan_id' => $female->id],
            ],
        ])->assertStatus(201);

        $this->assertSame($this->categoryId('NOVILLITO'), (int) $male->fresh()->category_id);
        $this->assertSame($this->categoryId('TERNERO'), (int) $female->fresh()->category_id);
    }

    public function test_a_category_chosen_on_the_screen_that_does_not_fit_the_calf_is_a_row_error(): void
    {
        $female = $this->nursingCalf('WO-SE1', 'H');
        $id = $this->emitSingle([$female], ['category_mode' => 'AT_CHUTE'])->json('id');

        $response = $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [['caravan_id' => $female->id, 'category_id' => $this->categoryId('NOVILLITO')]],
        ]);

        $response->assertStatus(422);
        $this->assertSame('CATEGORY_SEX_MISMATCH', $response->json('row_errors.0.errors.0.code'));
        $this->assertTrue($this->isNursing($female));
    }

    public function test_a_declared_order_never_takes_a_calf_to_an_adult_category(): void
    {
        $female = $this->nursingCalf('WO-AD1', 'H');
        $male = $this->nursingCalf('WO-AD2', 'M');

        // A weaned female stays a vaquillona until she calves; a male never reaches novillo or toro.
        foreach ([[$female, 'VACA'], [$male, 'NOVILLO'], [$male, 'TORO']] as [$calf, $code]) {
            $this->emitSingle([$calf], [
                'category_mode' => 'DECLARED',
                'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId($code)]],
            ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_NOT_ALLOWED_AT_WEANING');
        }

        // The stage right after the calf is allowed: torito for an entire male.
        $this->emitSingle([$male], [
            'category_mode' => 'DECLARED',
            'animals' => [['caravan_id' => $male->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('TORITO')]],
        ])->assertStatus(201);
    }

    public function test_a_male_weans_into_the_stage_its_castration_allows(): void
    {
        $entire = $this->nursingCalf('WO-CS1', 'M');
        $castrated = $this->nursingCalf('WO-CS2', 'M');
        $this->castrate($castrated);

        // Entire: torito, never novillito. Castrated: novillito, never torito.
        foreach ([[$entire, 'NOVILLITO'], [$castrated, 'TORITO']] as [$calf, $code]) {
            $this->emitSingle([$calf], [
                'category_mode' => 'DECLARED',
                'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId($code)]],
            ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_NOT_ALLOWED_AT_WEANING');
        }

        // The same rule when the category is chosen on the screen at execution.
        $id = $this->emitSingle([$entire, $castrated], ['category_mode' => 'AT_CHUTE'])->json('id');
        $refused = $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [
                ['caravan_id' => $entire->id, 'category_id' => $this->categoryId('NOVILLITO')],
                ['caravan_id' => $castrated->id, 'category_id' => $this->categoryId('NOVILLITO')],
            ],
        ]);
        $refused->assertStatus(422);
        $this->assertSame('CATEGORY_NOT_ALLOWED_AT_WEANING', $refused->json('row_errors.0.errors.0.code'));
        $this->assertSame('WO-CS1', $refused->json('row_errors.0.caravana'));

        $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [
                ['caravan_id' => $entire->id, 'category_id' => $this->categoryId('TORITO')],
                ['caravan_id' => $castrated->id, 'category_id' => $this->categoryId('NOVILLITO')],
            ],
        ])->assertStatus(201);

        $this->assertSame($this->categoryId('TORITO'), (int) $entire->fresh()->category_id);
        $this->assertSame($this->categoryId('NOVILLITO'), (int) $castrated->fresh()->category_id);
    }

    public function test_a_category_changed_at_weaning_is_recorded_in_the_calf_history(): void
    {
        $female = $this->nursingCalf('WO-EV1', 'H');
        $keeps = $this->nursingCalf('WO-EV2', 'M');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');

        $order = $this->emitSingle([$female, $keeps], [
            'category_mode' => 'DECLARED',
            'animals' => [
                ['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $reposicion],
                ['caravan_id' => $keeps->id, 'destination_key' => 'd1'],
            ],
        ])->assertStatus(201);

        $today = now()->toDateString();
        $this->apiAs('POST', '/weaning-orders/' . $order->json('id') . '/execute', ['weaning_date' => $today])->assertStatus(201);

        // The change: from ternero, on the weaning day, pointing at the order.
        $change = \App\Models\CaravanCategoryChange::where('caravan_id', $female->id)->firstOrFail();
        $this->assertSame('WEANING', $change->source_type);
        $this->assertSame((int) $order->json('id'), (int) $change->source_id);
        $this->assertSame('MANAGEMENT_DECISION', $change->cause);
        $this->assertSame($this->categoryId('TERNERO'), (int) $change->from_category_id);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $change->to_category_id);
        $this->assertSame($reposicion, (int) $change->to_subcategory_id);
        $this->assertSame($today, substr((string) $change->occurred_on, 0, 10));
        $this->assertStringContainsString((string) $order->json('code'), (string) $change->notes);

        // The calf that kept its category has nothing to record.
        $this->assertFalse(\App\Models\CaravanCategoryChange::where('caravan_id', $keeps->id)->exists());

        $this->apiAs('GET', "/caravans/{$female->id}/category-changes")
            ->assertOk()
            ->assertJsonPath('data.0.source_label', 'Destete');
    }

    public function test_an_order_sends_each_calf_only_to_a_batch_that_takes_its_category(): void
    {
        $steers = $this->recriaBatch('Novillitos WO', 'GROWING_STEERS');
        $commercial = $this->recriaBatch('Recría Vaquillonas WO', 'GROWING_HEIFERS');
        $replacement = $this->recriaBatch('Vientres Reposición WO', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-BF1', 'H');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');

        $declare = fn (Batch $batch, int $categoryId, ?int $subcategoryId = null) => $this->emitSingle([$female], [
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $batch->id]],
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $categoryId, 'target_subcategory_id' => $subcategoryId]],
        ]);

        // A female never goes to a batch of novillitos; a replacement heifer never to a commercial one.
        $declare($steers, $this->categoryId('VAQUILLONA'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Novillitos WO'));
        $declare($commercial, $this->categoryId('VAQUILLONA'), $reposicion)->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        // Kept a ternero, it does not fit a batch of vaquillonas either.
        $this->emitSingle([$female], [
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $commercial->id]],
        ])->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        // Its own type takes it.
        $declare($replacement, $this->categoryId('VAQUILLONA'), $reposicion)->assertStatus(201);
    }

    public function test_a_registration_refused_by_batch_and_category_names_each_calf_on_its_own_row(): void
    {
        $heifers = $this->recriaBatch('Recría Vaquillonas W1', 'GROWING_HEIFERS');
        $first = $this->nursingCalf('WO-W1A', 'H');
        $second = $this->nursingCalf('WO-W1B', 'H');
        $before = \App\Models\WeaningOrder::count();

        // Both keep TERNERO, which a batch of vaquillonas does not take.
        $response = $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'single',
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $heifers->id]],
            'animals' => [
                ['caravan_id' => $first->id, 'destination_key' => 'd1'],
                ['caravan_id' => $second->id, 'destination_key' => 'd1'],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'WO-W1A') && str_contains($message, 'WO-W1B'));

        $rows = $response->json('row_errors');
        $this->assertSame([$first->identification, $second->identification], array_column($rows, 'caravana'));
        $this->assertSame('BATCH_DOES_NOT_TAKE_CATEGORY', $rows[0]['errors'][0]['code']);
        // Each row tells its own reason, without repeating the tag the grid already shows.
        $this->assertStringStartsWith("El lote 'Recría Vaquillonas W1'", $rows[0]['errors'][0]['message']);
        $this->assertStringNotContainsString('WO-W1B', $rows[0]['errors'][0]['message']);
        $this->assertSame($before, \App\Models\WeaningOrder::count());
    }

    public function test_a_registration_with_a_destination_no_calf_went_to_is_refused(): void
    {
        $calf = $this->nursingCalf('WO-W4A', 'M');
        $batchesBefore = Batch::count();
        $ordersBefore = \App\Models\WeaningOrder::count();

        // Declared two batches, one existing and one to create; every calf went to the first.
        $response = $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'per_animal',
            'weaning_date' => now()->toDateString(),
            'destinations' => [
                ['key' => 'used', 'label' => '', 'target_batch_id' => $this->weaningBatch->id],
                ['key' => 'empty', 'label' => 'Destete Vacío W4', 'new_batch_name' => 'Destete Vacío W4', 'is_confined' => false],
            ],
            'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'used']],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'UNUSED_DESTINATION')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, "'Destete Vacío W4'") && !str_contains($message, 'Destete Existente WO'));

        // Nothing happened: no order, and the batch nobody went to was not created.
        $this->assertSame($ordersBefore, \App\Models\WeaningOrder::count());
        $this->assertSame($batchesBefore, Batch::count());
        $this->assertSame((int) $calf->batch_id, (int) $calf->fresh()->batch_id);
    }

    public function test_an_existing_batch_no_calf_went_to_is_named_when_refused(): void
    {
        $calf = $this->nursingCalf('WO-W4B', 'H');
        $other = $this->recriaBatch('Recría Novillitos W4', 'GROWING_STEERS');

        $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'per_animal',
            'weaning_date' => now()->toDateString(),
            'destinations' => [
                ['key' => 'used', 'label' => '', 'target_batch_id' => $this->weaningBatch->id],
                ['key' => 'empty', 'label' => '', 'target_batch_id' => $other->id],
            ],
            'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'used']],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'UNUSED_DESTINATION')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, "'Recría Novillitos W4'"));
    }

    public function test_a_batch_that_does_not_take_the_category_chosen_at_execution_is_a_row_error(): void
    {
        $steers = $this->recriaBatch('Novillitos WO2', 'GROWING_STEERS');
        $female = $this->nursingCalf('WO-BF2', 'H');
        $male = $this->nursingCalf('WO-BF3', 'M');
        $this->castrate($male);

        $id = $this->emitSingle([$female, $male], [
            'category_mode' => 'AT_CHUTE',
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $steers->id]],
        ])->assertStatus(201)->json('id');

        $response = $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [
                ['caravan_id' => $female->id, 'category_id' => $this->categoryId('VAQUILLONA')],
                ['caravan_id' => $male->id, 'category_id' => $this->categoryId('NOVILLITO')],
            ],
        ]);

        $response->assertStatus(422);
        $this->assertSame([['WO-BF2', 'BATCH_DOES_NOT_TAKE_CATEGORY']], array_map(
            fn (array $row) => [$row['caravana'], $row['errors'][0]['code']],
            $response->json('row_errors')
        ));
        $this->assertTrue($this->isNursing($female));
        $this->assertTrue($this->isNursing($male));

        // Without the female, the castrated male goes to the novillitos.
        $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [['caravan_id' => $male->id, 'category_id' => $this->categoryId('NOVILLITO')]],
            'caravan_ids' => [$male->id],
        ])->assertStatus(201);

        $this->assertSame($steers->id, (int) $male->fresh()->batch_id);
        $this->assertSame($this->categoryId('NOVILLITO'), (int) $male->fresh()->category_id);
    }

    private function recriaBatch(string $name, string $typeCode): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'activity_id' => $this->activityId('RECRIA'),
            'batch_type_id' => (int) \App\Models\BatchType::withoutGlobalScopes()->where('code', $typeCode)->value('id'),
            'is_confined' => false,
            'is_active' => true,
        ]);
    }

    public function test_the_order_declares_the_activity_its_batches_live_in(): void
    {
        $replacement = $this->recriaBatch('Vientres G1 WO', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-G1A', 'H');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');

        // To a recría batch: the order goes to Recría, not to the weaning batches' Cría.
        $this->emitSingle([$female], [
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $replacement->id]],
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $reposicion]],
        ])->assertStatus(201)->assertJsonPath('destination_activity.id', $this->activityId('RECRIA'));

        // To a weaning batch it still goes to Cría.
        $male = $this->nursingCalf('WO-G1B', 'M');
        $this->emitSingle([$male])->assertStatus(201)->assertJsonPath('destination_activity.id', $this->activityId('CRIA'));
    }

    public function test_calves_sent_to_two_activities_are_one_order_per_activity(): void
    {
        $replacement = $this->recriaBatch('Vientres G1 WO2', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-G1C', 'H');
        $male = $this->nursingCalf('WO-G1D', 'M');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');
        $roster = fn (array $maleDestination) => [
            'destination_mode' => 'per_animal',
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'r', 'label' => '', 'target_batch_id' => $replacement->id], $maleDestination],
            'animals' => [
                ['caravan_id' => $female->id, 'destination_key' => 'r', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $reposicion],
                ['caravan_id' => $male->id, 'destination_key' => $maleDestination['key'] ?? null],
            ],
        ];

        // A calf left for the chute cannot be split: nobody knows yet which order it belongs to.
        $undecided = $roster(['key' => 'w', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]);
        $undecided['animals'][1]['destination_key'] = null;
        $this->emitSingle([$female, $male], $undecided)->assertStatus(422)->assertJsonPath('code', 'MIXED_DESTINATION_ACTIVITIES');

        // A recría batch and a weaning batch (Cría): two orders, born together.
        $response = $this->emitSingle([$female, $male], $roster(['key' => 'w', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]));
        $response->assertStatus(201)
            ->assertJsonPath('destination_activity.id', $this->activityId('RECRIA'))
            ->assertJsonPath('related_orders.0.destination_activity.id', $this->activityId('CRIA'));

        $orders = \App\Models\WeaningOrder::whereIn('id', [$response->json('id'), $response->json('related_orders.0.id')])->with('animals')->get()->keyBy('destination_activity_id');
        $this->assertSame([$female->id], $orders[$this->activityId('RECRIA')]->animals->pluck('caravan_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([$male->id], $orders[$this->activityId('CRIA')]->animals->pluck('caravan_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_orders_of_several_activities_are_born_all_or_none(): void
    {
        $replacement = $this->recriaBatch('Vientres G1 WO4', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-G1F', 'H');
        $male = $this->nursingCalf('WO-G1G', 'M');
        $before = \App\Models\WeaningOrder::count();

        // The female keeps TERNERO, which a replacement batch does not take: the Cría order of the
        // male is not left behind.
        $this->emitSingle([$female, $male], [
            'destination_mode' => 'per_animal',
            // The Cría order comes first, so it is the one that would be left behind.
            'destinations' => [
                ['key' => 'n', 'label' => '', 'new_batch_name' => 'Destete Nuevo G1 WO', 'is_confined' => false],
                ['key' => 'r', 'label' => '', 'target_batch_id' => $replacement->id],
            ],
            'animals' => [
                ['caravan_id' => $male->id, 'destination_key' => 'n'],
                ['caravan_id' => $female->id, 'destination_key' => 'r'],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        $this->assertSame($before, \App\Models\WeaningOrder::count());
    }

    public function test_a_registered_weaning_to_two_activities_is_registered_as_two_orders(): void
    {
        $replacement = $this->recriaBatch('Vientres G1 WO5', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-G1H', 'H');
        $male = $this->nursingCalf('WO-G1I', 'M');

        $response = $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'per_animal',
            'category_mode' => 'DECLARED',
            'weaning_date' => now()->toDateString(),
            'destinations' => [
                ['key' => 'r', 'label' => '', 'target_batch_id' => $replacement->id],
                ['key' => 'w', 'label' => '', 'target_batch_id' => $this->weaningBatch->id],
            ],
            'animals' => [
                ['caravan_id' => $female->id, 'destination_key' => 'r', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $this->subcategoryId('VAQUILLONA', 'REPOSICION')],
                ['caravan_id' => $male->id, 'destination_key' => 'w', 'weight' => 180],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('order.destination_activity.id', $this->activityId('RECRIA'))
            ->assertJsonPath('related_orders.0.destination_activity.id', $this->activityId('CRIA'));
        $this->assertFalse($this->isNursing($female));
        $this->assertFalse($this->isNursing($male));
        $this->assertSame($replacement->id, (int) $female->fresh()->batch_id);
        $this->assertSame($this->weaningBatch->id, (int) $male->fresh()->batch_id);
    }

    public function test_a_calf_sent_elsewhere_at_execution_stays_in_the_order_activity(): void
    {
        $replacement = $this->recriaBatch('Vientres G1 WO3', 'GROWING_REPLACEMENT_FEMALES');
        $female = $this->nursingCalf('WO-G1E', 'H');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');

        $id = $this->emitSingle([$female], [
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $replacement->id]],
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'd1', 'target_category_id' => $this->categoryId('VAQUILLONA'), 'target_subcategory_id' => $reposicion]],
        ])->json('id');

        // The order goes to Recría: at the chute the calf cannot end in a Cría batch.
        $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'destinations' => [['key' => 'w', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'w']],
        ])->assertStatus(422)->assertJsonPath('code', 'DESTINATION_ACTIVITY_MISMATCH');

        $this->assertTrue($this->isNursing($female));
    }

    public function test_an_adult_category_chosen_on_the_screen_at_execution_is_a_row_error(): void
    {
        $female = $this->nursingCalf('WO-AD3', 'H');
        $id = $this->emitSingle([$female], ['category_mode' => 'AT_CHUTE'])->json('id');

        $response = $this->apiAs('POST', "/weaning-orders/{$id}/execute", [
            'animals' => [['caravan_id' => $female->id, 'category_id' => $this->categoryId('VACA')]],
        ]);

        $response->assertStatus(422);
        $this->assertSame('CATEGORY_NOT_ALLOWED_AT_WEANING', $response->json('row_errors.0.errors.0.code'));
        $this->assertTrue($this->isNursing($female));
        $this->assertSame($this->categoryId('TERNERO'), (int) $female->fresh()->category_id);
    }

    public function test_calves_in_no_batch_can_be_weaned_too(): void
    {
        $calf = $this->nursingCalf('WO-NB1', 'M');
        Caravan::whereKey($calf->id)->update(['batch_id' => null]);

        $order = $this->emitSingle([$calf]);
        $order->assertStatus(201);
        $this->assertSame([], $order->json('source_batches'));

        $this->apiAs('POST', '/weaning-orders/' . $order->json('id') . '/execute')->assertStatus(201);
        $this->assertSame($this->weaningBatch->id, (int) $calf->fresh()->batch_id);
    }
}
