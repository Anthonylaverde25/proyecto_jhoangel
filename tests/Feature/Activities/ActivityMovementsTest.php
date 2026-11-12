<?php

declare(strict_types=1);

namespace Tests\Feature\Activities;

use App\Core\Enums\WeighingTypeCode;
use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanMovement;
use App\Models\CaravanWeight;
use App\Models\Company;
use App\Models\WeighingType;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * GET /activities/movements: one flat row per animal moved between two batches, with both
 * activities, the order behind it, the category before and after (and on what basis it is known)
 * and the weight of the day or the last one before it.
 */
class ActivityMovementsTest extends VeterinaryTestCase
{
    private Batch $cria;
    private Batch $criaOther;
    private Batch $invernada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cria = $this->batch('Cría Origen MOV', 'CRIA');
        $this->criaOther = $this->batch('Cría Otro MOV', 'CRIA');
        $this->invernada = $this->batch('Invernada Destino MOV', 'INVERNADA', 'OPERATIONAL');
        // The base seed moves its bulls; each test starts from its own movements only.
        CaravanMovement::query()->delete();
    }

    public function test_a_registered_transfer_with_a_category_change_is_a_recorded_row(): void
    {
        $calf = $this->animal('MOV-1', 'H', $this->categoryId('TERNERO'));
        $this->weigh($calf, 180.5, now()->subDays(10)->toDateString());
        $this->weigh($calf, 999, now()->addDay()->toDateString());

        $code = $this->registerTransfer([
            ['caravan_id' => $calf->id, 'destination_key' => 'dest', 'category_id' => $this->categoryId('VAQUILLONA')],
        ])->assertStatus(201)->json('order.code');

        $row = $this->movements()->assertOk()->assertJsonCount(1)->json('0');

        $this->assertSame('TRANSFER', $row['kind']);
        $this->assertSame(now()->toDateString(), $row['movement_date']);
        $this->assertSame(['type' => 'TRANSFER', 'id' => $row['order']['id'], 'code' => $code], $row['order']);
        $this->assertSame($calf->id, $row['caravan_id']);
        $this->assertSame('MOV-1', $row['label']);
        $this->assertSame($this->cria->id, $row['from_batch']['id']);
        $this->assertSame('Cría', $row['from_activity']['name']);
        $this->assertSame($this->invernada->id, $row['to_batch']['id']);
        $this->assertSame($this->activityId('INVERNADA'), $row['to_activity']['id']);
        $this->assertTrue($row['changes_activity']);
        $this->assertSame('RECORDED', $row['category_basis']);
        $this->assertSame($this->categoryId('TERNERO'), $row['category_before']['id']);
        $this->assertSame($this->categoryId('VAQUILLONA'), $row['category_after']['id']);
        $this->assertTrue($row['category_changed']);
        // The weight of the day or before it, never a later one.
        $this->assertEqualsWithDelta(180.5, $row['weight_kg'], 0.001);
        $this->assertSame(now()->subDays(10)->toDateString(), $row['weight_date']);
        $this->assertFalse($row['weight_is_batch_average']);
    }

    public function test_a_transfer_that_keeps_the_category_is_unchanged_with_its_subcategory(): void
    {
        $heifer = $this->animal('MOV-2', 'H', $this->categoryId('VAQUILLONA'), $this->subcategoryId('VAQUILLONA', 'REPOSICION'));

        $this->registerTransfer([['caravan_id' => $heifer->id, 'destination_key' => 'dest']])->assertStatus(201);

        $row = $this->movements()->assertOk()->json('0');

        $this->assertSame('UNCHANGED', $row['category_basis']);
        $this->assertFalse($row['category_changed']);
        $this->assertSame($row['category_before'], $row['category_after']);
        $this->assertSame('Vaquillona / Reposición', $row['category_after']['label']);
        $this->assertNull($row['weight_kg']);
    }

    public function test_a_registered_change_without_history_is_not_recorded(): void
    {
        $calf = $this->animal('MOV-3', 'H', $this->categoryId('TERNERO'));
        $this->registerTransfer([
            ['caravan_id' => $calf->id, 'destination_key' => 'dest', 'category_id' => $this->categoryId('VAQUILLONA')],
        ])->assertStatus(201);
        // A transfer recorded before C3 left the change only in the note of its movement.
        CaravanCategoryChange::where('caravan_id', $calf->id)->delete();

        $row = $this->movements()->assertOk()->json('0');

        $this->assertSame('NOT_RECORDED', $row['category_basis']);
        $this->assertNull($row['category_before']);
        $this->assertSame($this->categoryId('VAQUILLONA'), $row['category_after']['id']);
        $this->assertNull($row['category_changed']);
    }

    public function test_a_category_declared_by_the_order_without_history_is_declared(): void
    {
        $calf = $this->animal('MOV-3B', 'M', $this->categoryId('TERNERO'));
        $this->registerCastration($calf);
        $orderId = $this->apiAs('POST', '/transfer-orders', [
            'issue' => true,
            'source_batch_id' => $this->cria->id,
            'destination_activity_id' => $this->activityId('INVERNADA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'dest', 'label' => '', 'target_batch_id' => $this->invernada->id]],
            'animals' => [[
                'caravan_id' => $calf->id,
                'destination_key' => 'dest',
                'target_category_id' => $this->categoryId('NOVILLITO'),
                'target_subcategory_id' => null,
            ]],
        ])->assertStatus(201)->json('id');
        $this->apiAs('POST', "/transfer-orders/{$orderId}/execute", ['movement_date' => now()->toDateString()])->assertSuccessful();
        CaravanCategoryChange::where('caravan_id', $calf->id)->where('source_type', 'TRANSFER_ORDER')->delete();

        $row = $this->movements(['caravan_id' => $calf->id])->assertOk()->assertJsonCount(1)->json('0');

        $this->assertSame('DECLARED', $row['category_basis']);
        $this->assertNull($row['category_before']);
        $this->assertSame($this->categoryId('NOVILLITO'), $row['category_after']['id']);
        $this->assertSame((int) $orderId, $row['order']['id']);
    }

    public function test_a_weaning_without_order_is_not_recorded_and_the_category_is_the_one_it_had_after(): void
    {
        $calf = $this->animal('MOV-4', 'M', $this->categoryId('TORITO'));
        $this->movement($calf, 'WEANING', $this->cria, $this->criaOther, now()->subDays(20)->toDateString());
        // Later changes say what it was after the weaning: the "from" of the first one.
        CaravanCategoryChange::create([
            'company_id' => $this->company->id,
            'caravan_id' => $calf->id,
            'from_category_id' => $this->categoryId('TERNERO'),
            'to_category_id' => $this->categoryId('TORITO'),
            'cause' => 'MANAGEMENT_DECISION',
            'occurred_on' => now()->subDays(5)->toDateString(),
        ]);

        $row = $this->movements()->assertOk()->json('0');

        $this->assertSame('WEANING', $row['kind']);
        $this->assertNull($row['order']);
        $this->assertFalse($row['changes_activity']);
        $this->assertSame('NOT_RECORDED', $row['category_basis']);
        $this->assertNull($row['category_before']);
        $this->assertSame($this->categoryId('TERNERO'), $row['category_after']['id']);
    }

    public function test_a_weaning_that_left_its_change_in_the_history_is_recorded(): void
    {
        $calf = $this->animal('MOV-4B', 'H', $this->categoryId('VAQUILLONA'));
        $day = now()->subDays(3)->toDateString();
        $this->movement($calf, 'WEANING', $this->cria, $this->criaOther, $day);
        CaravanCategoryChange::create([
            'company_id' => $this->company->id,
            'caravan_id' => $calf->id,
            'from_category_id' => $this->categoryId('TERNERO'),
            'to_category_id' => $this->categoryId('VAQUILLONA'),
            'cause' => 'MANAGEMENT_DECISION',
            'occurred_on' => $day,
            'source_type' => 'WEANING',
        ]);

        $row = $this->movements()->assertOk()->json('0');

        $this->assertSame('RECORDED', $row['category_basis']);
        $this->assertSame($this->categoryId('TERNERO'), $row['category_before']['id']);
        $this->assertSame($this->categoryId('VAQUILLONA'), $row['category_after']['id']);
        $this->assertTrue($row['category_changed']);
    }

    public function test_a_weighing_of_the_batch_average_is_flagged(): void
    {
        $steer = $this->animal('MOV-5', 'M', $this->categoryId('NOVILLO'));
        $this->weigh($steer, 410, now()->toDateString(), WeighingTypeCode::BATCH_AVERAGE);
        $this->movement($steer, 'TRANSFER', $this->cria, $this->invernada, now()->toDateString());

        $row = $this->movements()->assertOk()->json('0');

        $this->assertSame('UNCHANGED', $row['category_basis']);
        $this->assertTrue($row['weight_is_batch_average']);
    }

    public function test_same_batch_movements_and_other_types_are_not_rows(): void
    {
        $cow = $this->animal('MOV-6', 'H', $this->categoryId('VACA'));
        $this->movement($cow, 'WEANING', $this->cria, $this->cria, now()->toDateString());
        $this->movement($cow, 'ENTRY', $this->criaOther, $this->cria, now()->toDateString());

        $this->movements()->assertOk()->assertJsonCount(0);
    }

    public function test_filters_by_activity_batch_kind_order_category_sex_date_and_activity_change(): void
    {
        $heifer = $this->animal('MOV-7', 'H', $this->categoryId('VAQUILLONA'));
        $bull = $this->animal('MOV-8', 'M', $this->categoryId('TORO'));
        $code = $this->registerTransfer([['caravan_id' => $heifer->id, 'destination_key' => 'dest']])->assertStatus(201)->json('order.code');
        $this->movement($bull, 'TRANSFER', $this->cria, $this->criaOther, now()->subMonth()->toDateString());

        $this->movements(['to_activity_id' => $this->activityId('INVERNADA')])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $heifer->id);
        $this->movements(['from_activity_id' => $this->activityId('CRIA')])->assertJsonCount(2);
        $this->movements(['changes_activity' => 'true'])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $heifer->id);
        $this->movements(['changes_activity' => 'false'])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $bull->id);
        $this->movements(['batch_id' => $this->criaOther->id])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $bull->id);
        $this->movements(['order_code' => strtolower($code)])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $heifer->id);
        $this->movements(['category_id' => $this->categoryId('TORO')])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $bull->id);
        $this->movements(['sex' => 'h'])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $heifer->id);
        $this->movements(['kind' => 'weaning'])->assertJsonCount(0);
        $this->movements(['from' => now()->subDays(7)->toDateString()])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $heifer->id);
        $this->movements(['to' => now()->subDays(7)->toDateString()])->assertJsonCount(1)->assertJsonPath('0.caravan_id', $bull->id);
    }

    public function test_another_company_does_not_see_the_movements(): void
    {
        $this->registerTransfer([
            ['caravan_id' => $this->animal('MOV-9', 'H', $this->categoryId('VAQUILLONA'))->id, 'destination_key' => 'dest'],
        ])->assertStatus(201);

        $other = Company::create(['name' => 'Otra Empresa MOV', 'cuit' => '30-71888887-1']);
        $this->linkUserToCompany($this->user, $other->id);

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $other->id)
            ->getJson($this->url('/activities/movements'))
            ->assertOk()
            ->assertJsonCount(0);
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, string|int> $query */
    private function movements(array $query = []): TestResponse
    {
        return $this->apiAs('GET', '/activities/movements' . ($query !== [] ? '?' . http_build_query($query) : ''));
    }

    /** @param list<array<string, mixed>> $animals */
    private function registerTransfer(array $animals): TestResponse
    {
        return $this->apiAs('POST', '/transfer-orders/register', [
            'source_batch_id' => $this->cria->id,
            'destination_activity_id' => $this->activityId('INVERNADA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'destinations' => [['key' => 'dest', 'label' => '', 'target_batch_id' => $this->invernada->id]],
            'animals' => $animals,
        ]);
    }

    private function movement(Caravan $caravan, string $type, Batch $from, Batch $to, string $date): void
    {
        CaravanMovement::create([
            'company_id' => $this->company->id,
            'caravan_id' => $caravan->id,
            'renspa' => 'NO_DEFINIDO',
            'type' => $type,
            'movement_date' => $date,
            'from_batch_id' => $from->id,
            'to_batch_id' => $to->id,
        ]);
    }

    private function weigh(Caravan $caravan, float $kg, string $date, WeighingTypeCode $type = WeighingTypeCode::CONTROL): void
    {
        CaravanWeight::create([
            'weighing_type_id' => WeighingType::idOf($type),
            'caravan_id' => $caravan->id,
            'weight' => $kg,
            'current' => false,
            'weighing_date' => $date,
        ]);
    }

    private function batch(string $name, string $activity, ?string $type = null): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'activity_id' => $this->activityId($activity),
            'batch_type_id' => $type !== null ? (int) BatchType::withoutGlobalScopes()->where('code', $type)->value('id') : null,
            'is_confined' => $type !== null ? false : null,
            'is_active' => true,
        ]);
    }

    private function animal(string $tag, string $sex, int $categoryId, ?int $subcategoryId = null): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->cria->id,
            'identification' => $tag,
            'sex' => $sex,
            'teeth' => 0,
            'category_id' => $categoryId,
            'subcategory_id' => $subcategoryId,
        ]);
    }

    private function categoryId(string $code): int
    {
        return (int) AnimalCategory::where('code', $code)->value('id');
    }

    private function subcategoryId(string $categoryCode, string $code): int
    {
        return (int) AnimalSubcategory::where('category_id', $this->categoryId($categoryCode))->where('code', $code)->value('id');
    }

    private function activityId(string $code): int
    {
        return (int) Activity::withoutGlobalScopes()->where('code', $code)->value('id');
    }
}
