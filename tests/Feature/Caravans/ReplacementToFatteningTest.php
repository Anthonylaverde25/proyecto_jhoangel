<?php

declare(strict_types=1);

namespace Tests\Feature\Caravans;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanMovement;
use App\Models\TransferOrder;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * A replacement heifer (Vaquillona / Reposición) sent to an Invernada batch stays a heifer and
 * stops being replacement, on every movement path, with the event in her category history. The
 * movement is never refused; the screen previews who changes and the user confirms.
 */
class ReplacementToFatteningTest extends VeterinaryTestCase
{
    private Batch $source;
    private Batch $fattening;
    private Batch $rearing;

    protected function setUp(): void
    {
        parent::setUp();

        $operational = (int) BatchType::withoutGlobalScopes()->where('code', 'OPERATIONAL')->value('id');

        $this->source = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Cría Origen REPO',
            'activity_id' => $this->activityId('CRIA'),
            'is_active' => true,
        ]);
        $this->fattening = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Invernada REPO',
            'activity_id' => $this->activityId('INVERNADA'),
            'batch_type_id' => $operational,
            'is_confined' => false,
            'is_active' => true,
        ]);
        $this->rearing = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Recría REPO',
            'activity_id' => $this->activityId('RECRIA'),
            'batch_type_id' => $operational,
            'is_confined' => false,
            'is_active' => true,
        ]);
    }

    public function test_the_preview_lists_only_the_replacement_heifers_going_to_invernada(): void
    {
        $replacement = $this->animal('REPO-P1', $this->subcategoryId('REPOSICION'));
        $slaughter = $this->animal('REPO-P2', $this->subcategoryId('DESCARTE_FAENA'));
        $toRearing = $this->animal('REPO-P3', $this->subcategoryId('REPOSICION'));

        $rows = $this->apiAs('POST', '/caravans/replacement-release/preview', ['moves' => [
            ['caravan_id' => $replacement->id, 'target_batch_id' => $this->fattening->id],
            ['caravan_id' => $slaughter->id, 'target_batch_id' => $this->fattening->id],
            ['caravan_id' => $toRearing->id, 'target_batch_id' => $this->rearing->id],
        ]])->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($replacement->id, $rows[0]['caravan_id']);
        $this->assertSame('REPO-P1', $rows[0]['identification']);
        $this->assertSame('Vaquillona / Reposición', $rows[0]['from_label']);
        $this->assertSame('Vaquillona', $rows[0]['to_label']);
        $this->assertSame('Invernada REPO', $rows[0]['target_batch_name']);
    }

    public function test_the_preview_reads_a_new_batch_by_its_activity_and_a_declared_pair(): void
    {
        $calf = $this->animal('REPO-P4', null, 'TERNERO');

        $rows = $this->apiAs('POST', '/caravans/replacement-release/preview', ['moves' => [[
            'caravan_id' => $calf->id,
            'target_activity_id' => $this->activityId('INVERNADA'),
            'target_batch_name' => 'Invernada Nueva',
            'target_category_id' => $this->categoryId('VAQUILLONA'),
            'target_subcategory_id' => $this->subcategoryId('REPOSICION'),
        ]]])->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['target_batch_id']);
        $this->assertSame('Invernada Nueva', $rows[0]['target_batch_name']);
    }

    public function test_a_quick_transfer_to_invernada_releases_the_replacement_subcategory(): void
    {
        $heifer = $this->animal('REPO-B1', $this->subcategoryId('REPOSICION'));

        $this->confirmed('POST', '/caravans/bulk-transfer', [
            'caravan_ids' => [$heifer->id],
            'target_batch_id' => $this->fattening->id,
        ])->assertSuccessful();

        $heifer = $heifer->fresh();
        $this->assertSame($this->fattening->id, (int) $heifer->batch_id);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $heifer->category_id);
        $this->assertNull($heifer->subcategory_id);

        $change = CaravanCategoryChange::where('caravan_id', $heifer->id)->firstOrFail();
        $this->assertSame($this->subcategoryId('REPOSICION'), (int) $change->from_subcategory_id);
        $this->assertNull($change->to_subcategory_id);
        $this->assertSame('SENT_TO_FATTENING', $change->cause);
        $this->assertSame('MOVEMENT', $change->source_type);
        $movementId = (int) CaravanMovement::where('caravan_id', $heifer->id)->latest('id')->value('id');
        $this->assertSame($movementId, (int) $change->source_id);
    }

    public function test_a_quick_transfer_to_another_activity_keeps_the_replacement(): void
    {
        $heifer = $this->animal('REPO-B2', $this->subcategoryId('REPOSICION'));

        $this->apiAs('POST', '/caravans/bulk-transfer', [
            'caravan_ids' => [$heifer->id],
            'target_batch_id' => $this->rearing->id,
        ])->assertSuccessful();

        $this->assertSame($this->subcategoryId('REPOSICION'), (int) $heifer->fresh()->subcategory_id);
        $this->assertSame(0, CaravanCategoryChange::where('caravan_id', $heifer->id)->count());
    }

    public function test_a_transfer_order_releases_it_against_the_order(): void
    {
        $heifer = $this->animal('REPO-T1', $this->subcategoryId('REPOSICION'));

        $response = $this->registerTransfer([['caravan_id' => $heifer->id, 'destination_key' => 'dest']], confirmed: true);
        $response->assertStatus(201);
        $order = TransferOrder::findOrFail($response->json('order.id'));

        $this->assertNull($heifer->fresh()->subcategory_id);
        $change = CaravanCategoryChange::where('caravan_id', $heifer->id)->firstOrFail();
        $this->assertSame('SENT_TO_FATTENING', $change->cause);
        $this->assertSame('TRANSFER_ORDER', $change->source_type);
        $this->assertSame($order->id, (int) $change->source_id);
    }

    public function test_a_declared_replacement_pair_lands_in_invernada_as_a_plain_heifer(): void
    {
        $calf = $this->animal('REPO-T2', null, 'TERNERO');

        $this->registerTransfer([[
            'caravan_id' => $calf->id,
            'destination_key' => 'dest',
            'category_id' => $this->categoryId('VAQUILLONA'),
            'subcategory_id' => $this->subcategoryId('REPOSICION'),
        ]], confirmed: true)->assertStatus(201);

        $calf = $calf->fresh();
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $calf->category_id);
        $this->assertNull($calf->subcategory_id);
        $this->assertNull(CaravanCategoryChange::where('caravan_id', $calf->id)->firstOrFail()->to_subcategory_id);
    }

    public function test_an_unconfirmed_movement_answers_409_with_the_animals_and_moves_nothing(): void
    {
        $heifer = $this->animal('REPO-C1', $this->subcategoryId('REPOSICION'));
        $plain = $this->animal('REPO-C2', $this->subcategoryId('DESCARTE_FAENA'));

        $response = $this->apiAs('POST', '/caravans/bulk-transfer', [
            'caravan_ids' => [$heifer->id, $plain->id],
            'target_batch_id' => $this->fattening->id,
        ]);

        $response->assertStatus(409)->assertJsonPath('code', 'REPLACEMENT_RELEASE_CONFIRMATION');
        $this->assertCount(1, $response->json('animals'));
        $this->assertSame('REPO-C1', $response->json('animals.0.identification'));
        $this->assertSame('Vaquillona / Reposición', $response->json('animals.0.from_label'));
        $this->assertSame('Vaquillona', $response->json('animals.0.to_label'));

        foreach ([$heifer, $plain] as $animal) {
            $this->assertSame($this->source->id, (int) $animal->fresh()->batch_id);
            $this->assertSame(0, CaravanMovement::where('caravan_id', $animal->id)->count());
        }
        $this->assertSame($this->subcategoryId('REPOSICION'), (int) $heifer->fresh()->subcategory_id);
        $this->assertSame(0, CaravanCategoryChange::where('caravan_id', $heifer->id)->count());
    }

    public function test_an_unconfirmed_declared_replacement_pair_is_asked_too(): void
    {
        $calf = $this->animal('REPO-C3', null, 'TERNERO');

        $response = $this->registerTransfer([[
            'caravan_id' => $calf->id,
            'destination_key' => 'dest',
            'category_id' => $this->categoryId('VAQUILLONA'),
            'subcategory_id' => $this->subcategoryId('REPOSICION'),
        ]]);

        $response->assertStatus(409);
        $this->assertSame('REPO-C3', $response->json('animals.0.identification'));
        $this->assertSame($this->source->id, (int) $calf->fresh()->batch_id);
        $this->assertSame(0, TransferOrder::count());
    }

    public function test_a_movement_without_replacement_heifers_needs_no_confirmation(): void
    {
        $heifer = $this->animal('REPO-C4', $this->subcategoryId('DESCARTE_FAENA'));

        $this->apiAs('POST', '/caravans/bulk-transfer', [
            'caravan_ids' => [$heifer->id],
            'target_batch_id' => $this->fattening->id,
        ])->assertSuccessful();

        $this->assertSame($this->fattening->id, (int) $heifer->fresh()->batch_id);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, mixed> $payload
     */
    private function confirmed(string $method, string $path, array $payload)
    {
        return $this->withHeader('X-Confirm-Replacement-Release', '1')->apiAs($method, $path, $payload);
    }

    /**
     * @param list<array<string, mixed>> $animals
     */
    private function registerTransfer(array $animals, bool $confirmed = false)
    {
        return ($confirmed ? $this->withHeader('X-Confirm-Replacement-Release', '1') : $this)->apiAs('POST', '/transfer-orders/register', [
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('INVERNADA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'destinations' => [['key' => 'dest', 'label' => '', 'target_batch_id' => $this->fattening->id]],
            'animals' => $animals,
        ]);
    }

    private function animal(string $tag, ?int $subcategoryId, string $categoryCode = 'VAQUILLONA'): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->source->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 0,
            'category_id' => $this->categoryId($categoryCode),
            'subcategory_id' => $subcategoryId,
        ]);
    }

    private function categoryId(string $code): int
    {
        return (int) AnimalCategory::where('code', $code)->value('id');
    }

    private function subcategoryId(string $code): int
    {
        return (int) AnimalSubcategory::where('category_id', $this->categoryId('VAQUILLONA'))->where('code', $code)->value('id');
    }

    private function activityId(string $code): int
    {
        return (int) Activity::withoutGlobalScopes()->where('code', $code)->value('id');
    }
}
