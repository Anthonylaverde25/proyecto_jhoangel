<?php

declare(strict_types=1);

namespace Tests\Feature\WorkTemplates;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanMovement;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\WorkTemplate;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * LSER-01 (Potreros 2.8): the sheet is printed from a planned natural service and scanning it
 * starts that order. Rows carry the batch next to each female; the bulls are the ones written in
 * the sheet's bull box. All or nothing: every blocking problem comes back at once.
 *
 * ANTHONY-TORO-TEST-004..006 are seeded APT; ANTHONY-TORO-TEST-001 has no evaluation.
 */
class Lser01TemplateProcessingTest extends VeterinaryTestCase
{
    private Batch $cows;
    private Batch $heifers;
    private Batch $outsider;
    private AnimalCategory $vaquillona;
    private AnimalCategory $ternero;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->cows = $this->batch('Vientres 1', $cria->id);
        $this->heifers = $this->batch('Vientres 2', $cria->id);
        $this->outsider = $this->batch('Otro Rodeo', $cria->id);

        $south = Paddock::create(['company_id' => $this->company->id, 'name' => 'Potrero Sur', 'kind' => 'PASTURE', 'area_ha' => 120, 'is_active' => true]);
        foreach ([$this->cows, $this->heifers] as $batch) {
            BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'paddock_id' => $south->id, 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);
        }

        $this->vaquillona = AnimalCategory::updateOrCreate(['code' => 'VAQUILLONA'], ['name' => 'Vaquillona', 'sex' => 'H', 'is_reproductive' => true]);
        $this->ternero = AnimalCategory::updateOrCreate(['code' => 'TERNERO'], ['name' => 'Ternero', 'sex' => 'BOTH', 'is_reproductive' => false]);
    }

    public function test_a_clean_sheet_starts_the_planned_order_over_both_batches(): void
    {
        $cows = [$this->cow('LSER-V-01', $this->cows), $this->cow('LSER-V-02', $this->cows), $this->cow('LSER-Q-01', $this->heifers)];
        $orderId = $this->plan(['ANTHONY-TORO-TEST-004']);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-004'], [
            ['LSER-V-01', $this->cows->id],
            ['LSER-V-02', $this->cows->id],
            ['LSER-Q-01', $this->heifers->id],
        ]);

        $response->assertStatus(201);
        $this->assertSame($orderId, $response->json('data.service_order_id'));
        $this->assertSame(['Vientres 1', 'Vientres 2'], $response->json('data.batch_names'));
        $this->assertSame([], $response->json('data.warnings'));
        $this->assertSame(3, $response->json('data.females_count'));

        $order = ServiceOrder::withoutGlobalScopes()->findOrFail($orderId);
        $this->assertSame('APPROVED', $order->status);
        $this->assertSame(now()->toDateString(), $order->actual_start_date->format('Y-m-d'));
        $this->assertEqualsCanonicalizing(
            [$this->cows->id, $this->heifers->id],
            ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->pluck('batch_id')->all()
        );
        // The females stay where they are: no movement is written for them.
        foreach ($cows as $cow) {
            $this->assertSame(0, CaravanMovement::where('caravan_id', $cow->id)->count());
        }
    }

    public function test_the_bulls_written_on_the_sheet_replace_the_planned_ones(): void
    {
        $this->cow('LSER-V-03', $this->cows);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-004']);

        // TORO-004 crossed out, TORO-005 written by hand.
        $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-03', $this->cows->id]])->assertStatus(201);

        $males = ServiceOrder::withoutGlobalScopes()->findOrFail($orderId)->males->pluck('identification')->all();
        $this->assertSame(['ANTHONY-TORO-TEST-005'], $males);
    }

    public function test_a_female_of_a_served_batch_missing_from_the_sheet_is_a_warning(): void
    {
        $this->cow('LSER-V-05', $this->cows);
        $this->cow('LSER-Q-05', $this->heifers);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005']);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-05', $this->cows->id]]);

        $response->assertStatus(201);
        $this->assertSame(['IN_BATCH_NOT_LISTED'], array_column($response->json('data.warnings'), 'code'));
        $this->assertSame(['LSER-Q-05'], array_column($response->json('data.warnings'), 'caravana'));
        $this->assertSame(2, $response->json('data.females_count'));
    }

    public function test_a_female_written_under_the_other_batch_of_the_order_is_a_warning(): void
    {
        $this->cow('LSER-V-06', $this->cows);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-004']);

        // Written under Vientres 2, but she is in Vientres 1: the record wins and the sheet starts.
        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-004'], [['LSER-V-06', $this->heifers->id]]);

        $response->assertStatus(201);
        $this->assertContains('BATCH_MISMATCH', array_column($response->json('data.warnings'), 'code'));
    }

    public function test_an_excluded_female_still_in_a_served_batch_is_a_warning_and_is_exposed(): void
    {
        $this->cow('LSER-V-12', $this->cows);
        $this->cow('LSER-V-13', $this->cows)->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'CUT_DENTITION']);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005'], withHeifers: false);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-12', $this->cows->id], ['LSER-V-13', $this->cows->id]]);

        $response->assertStatus(201);
        $this->assertSame(['BREEDING_EXCLUDED_EXPOSED'], array_column($response->json('data.warnings'), 'code'));
        $this->assertSame(['LSER-V-13'], array_column($response->json('data.warnings'), 'caravana'));
    }

    public function test_a_bull_the_owner_excluded_blocks_the_whole_sheet(): void
    {
        $this->cow('LSER-V-11', $this->cows);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005'], withHeifers: false);
        $this->caravan('ANTHONY-TORO-TEST-004')->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'RESTING']);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-004', 'NO-EXISTE-TORO'], [['LSER-V-11', $this->cows->id]]);

        $response->assertStatus(422);
        $this->assertSame(['BULL_NOT_FIT', 'BULL_NOT_FOUND'], array_column($response->json('header_errors'), 'code'));
        $this->assertStillPlanned($orderId);
    }

    public function test_every_row_problem_is_reported_in_a_single_response(): void
    {
        $this->cow('LSER-V-20', $this->cows);
        $pregnant = $this->cow('LSER-V-21', $this->cows);
        CaravanGestation::create(['caravan_id' => $pregnant->id, 'start_date' => now()->subMonths(2)->toDateString(), 'is_current' => true]);
        $this->cow('LSER-V-22', $this->outsider);
        $this->cow('LSER-V-23', $this->cows);
        $calf = $this->cow('LSER-T-24', $this->cows);
        $calf->update(['category_id' => $this->ternero->id, 'teeth' => 0]);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005']);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [
            ['LSER-V-20', $this->cows->id],
            ['NO-EXISTE-999', null],
            ['LSER-V-21', $this->cows->id],
            ['LSER-V-20', $this->cows->id],
            ['', null],
            ['ANTHONY-TORO-TEST-006', null],
            ['LSER-V-22', null],
            ['LSER-V-23', $this->outsider->id],
            ['LSER-T-24', $this->cows->id],
        ]);

        $response->assertStatus(422);
        $this->assertSame([], $response->json('header_errors'));
        $codesByRow = collect($response->json('row_errors'))
            ->mapWithKeys(fn ($row) => [$row['row_index'] => array_column($row['errors'], 'code')])
            ->all();
        $this->assertSame([
            1 => ['NOT_FOUND'],
            2 => ['PREGNANT'],
            3 => ['DUPLICATED_IN_SHEET'],
            5 => ['NOT_FEMALE'],
            6 => ['NOT_IN_ORDER_BATCH'],
            7 => ['BATCH_NOT_IN_ORDER'],
            8 => ['NOT_BREEDING_CATEGORY'],
        ], $codesByRow);
        $this->assertStillPlanned($orderId);
    }

    public function test_an_order_already_started_cannot_be_started_by_the_sheet(): void
    {
        $this->cow('LSER-V-40', $this->cows);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005'], withHeifers: false);
        $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-40', $this->cows->id]])->assertStatus(201);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-40', $this->cows->id]]);

        $response->assertStatus(422);
        $this->assertSame(['ORDER_NOT_PLANNED'], array_column($response->json('header_errors'), 'code'));
    }

    public function test_a_place_that_needs_a_decision_sends_the_user_to_the_order_screen(): void
    {
        $this->cow('LSER-V-50', $this->cows);
        $this->cow('LSER-O-50', $this->outsider);
        $orderId = $this->plan(['ANTHONY-TORO-TEST-005'], withHeifers: false);
        // Another batch started its service elsewhere and then came into Potrero Sur.
        $this->apiAs('POST', "/batches/{$this->outsider->id}/start-service", [
            'male_caravan_ids' => [$this->caravan('ANTHONY-TORO-TEST-006')->id],
            'planned_start_date' => now()->toDateString(),
            'service_type' => 'single',
        ])->assertStatus(201);
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $this->outsider->id, 'paddock_id' => Paddock::where('name', 'Potrero Sur')->value('id'), 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);

        $response = $this->submit($orderId, ['ANTHONY-TORO-TEST-005'], [['LSER-V-50', $this->cows->id]]);

        $response->assertStatus(422);
        $this->assertContains('PLACE_NEEDS_DECISION', array_column($response->json('header_errors'), 'code'));
        $this->assertStillPlanned($orderId);
    }

    public function test_the_tenant_seed_registers_lser01(): void
    {
        $template = WorkTemplate::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'LSER-01')
            ->firstOrFail();

        $this->assertSame('REPRODUCTIVE', $template->category);
        $this->assertSame(
            ['service_order_id', 'orden', 'start_date', 'potrero_id', 'potrero', 'toros', 'responsable', 'observaciones'],
            array_column($template->schema_definition['header_fields'], 'name')
        );
        $this->assertSame(['caravana', 'lote_id', 'observations'], array_column($template->schema_definition['table_columns'], 'name'));
    }

    /** @param list<string> $bullTags */
    private function plan(array $bullTags, bool $withHeifers = true): int
    {
        $response = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->addDays(10)->toDateString(),
            'lots' => [[
                'batch_id' => $this->cows->id,
                'served_batch_ids' => $withHeifers ? [$this->heifers->id] : [],
                'male_caravan_ids' => array_map(fn (string $tag): int => $this->caravan($tag)->id, $bullTags),
                'service_type' => count($bullTags) > 1 ? 'multi' : 'single',
            ]],
        ])->assertStatus(201);
        $response->assertJsonPath('orders.0.status', 'PLANNED');

        return (int) $response->json('orders.0.id');
    }

    /**
     * @param list<string> $bullTags
     * @param list<array{0: string, 1: ?int}> $rows caravana and the batch written next to it
     */
    private function submit(int $orderId, array $bullTags, array $rows)
    {
        return $this->apiAs('POST', '/work-templates/lser-01/process', [
            'service_order_id' => $orderId,
            'start_date' => now()->toDateString(),
            'toros' => $bullTags,
            'responsable' => 'Operador de manga',
            'rows' => array_map(fn (array $row) => ['caravana' => $row[0], 'lote_id' => $row[1], 'observations' => null], $rows),
        ]);
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $activityId]);
    }

    private function cow(string $tag, Batch $batch): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
            'category_id' => $this->vaquillona->id,
        ]);
    }

    private function caravan(string $tag): Caravan
    {
        return Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
    }

    private function assertStillPlanned(int $orderId): void
    {
        $this->assertSame('PLANNED', ServiceOrder::withoutGlobalScopes()->findOrFail($orderId)->status);
    }
}
