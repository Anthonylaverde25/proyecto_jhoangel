<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\Batch;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A new tenant starts with a clean rodeo: the figures on its screens come from its animals, and the
 * test scenarios stay out of it until someone asks for them.
 */
class TenantSeedTest extends TestCase
{
    private Tenant $tenant;
    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        tenancy()->initialize($this->tenant);

        $this->companyId = (int) Company::query()->orderBy('id')->value('id');
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->tenant->delete();
        Artisan::call('migrate:rollback');

        parent::tearDown();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function ownBatches()
    {
        return DB::table('batches')
            ->where('company_id', $this->companyId)
            ->whereNull('farm_id')
            ->where('is_system', false)
            // The destination batches of the sample ING-03 order: empty until its sheet is scanned.
            ->where('name', 'not like', '%(TEST ING)')
            ->get();
    }

    public function test_the_order_of_the_sample_ing03_sheet_waits_to_be_identified(): void
    {
        $order = DB::table('entry_orders')->where('company_id', $this->companyId)->where('code', 'EN-20260928-0019')->first();

        $this->assertNotNull($order);
        $this->assertSame('RECEIVED', $order->status);
        $this->assertSame(12, DB::table('entry_orders')->where('company_id', $this->companyId)->count());

        $dte = DB::table('entry_order_dtes')->where('entry_order_id', $order->id)->first();
        $this->assertSame('DTE-TEST-ING-016', $dte->dte_number);
        $this->assertSame(6, (int) $dte->uncaravaned_head_count);

        $sheet = DB::table('entry_order_receipt_sheets')->where('entry_order_id', $order->id)->first();
        $this->assertSame('ISSUED', $sheet->status);
        $this->assertSame('IDENTIFY', $sheet->destination_mode);
        $legend = json_decode((string) $sheet->lot_legend, true);
        $this->assertSame(['L1', 'L2'], array_column($legend, 'code'));
        $this->assertSame(['Recría Macho (TEST ING)', 'Reposición Vaquillonas (TEST ING)'], array_column($legend, 'name'));
    }

    public function test_the_order_of_the_sample_ing03_reception_waits_in_transit(): void
    {
        $order = DB::table('entry_orders')->where('company_id', $this->companyId)->where('code', 'EN-20260928-0020')->first();

        $this->assertNotNull($order);
        $this->assertSame(['IN_TRANSIT', 'MALE', null], [$order->status, $order->sex_composition, $order->batch_id]);
        $this->assertSame('Sección B - El Trébol', DB::table('farms')->where('id', $order->farm_id)->value('name'));
        $this->assertSame(0, DB::table('entry_order_destinations')->where('entry_order_id', $order->id)->count());

        $dte = DB::table('entry_order_dtes')->where('entry_order_id', $order->id)->first();
        $this->assertSame(['DTE-TEST-ING-017', 3], [$dte->dte_number, (int) $dte->head_count]);

        $sheet = DB::table('entry_order_receipt_sheets')->where('entry_order_id', $order->id)->first();
        $this->assertSame(['ISSUED', 'RULE', 'WRITTEN', 3], [$sheet->status, $sheet->destination_mode, $sheet->reference_mode, (int) $sheet->expected_head_count]);
    }

    public function test_the_order_of_the_sample_ing03_reception_by_sex_waits_in_transit(): void
    {
        $order = DB::table('entry_orders')->where('company_id', $this->companyId)->where('code', 'EN-20260928-0021')->first();

        $this->assertNotNull($order);
        $this->assertSame(['IN_TRANSIT', 'MIXED', 5, 5], [$order->status, $order->sex_composition, (int) $order->male_count, (int) $order->female_count]);
        $this->assertSame('Sección A - El Trébol', DB::table('farms')->where('id', $order->farm_id)->value('name'));
        $plan = DB::table('entry_order_destinations')->join('batches', 'batches.id', '=', 'entry_order_destinations.destination_batch_id')
            ->where('entry_order_id', $order->id)->orderBy('sex_scope')->pluck('batches.name', 'sex_scope')->all();
        $this->assertSame(['H' => 'Reposición Vaquillonas (TEST ING)', 'M' => 'Recría Macho (TEST ING)'], $plan);

        $dte = DB::table('entry_order_dtes')->where('entry_order_id', $order->id)->first();
        $this->assertSame(['DTE-TEST-ING-018', 10], [$dte->dte_number, (int) $dte->head_count]);
        $sheet = DB::table('entry_order_receipt_sheets')->where('entry_order_id', $order->id)->first();
        $this->assertSame(['RULE', 'WRITTEN', 10], [$sheet->destination_mode, $sheet->reference_mode, (int) $sheet->expected_head_count]);
    }

    public function test_the_orders_of_the_sample_ing03_receptions_by_breed_name_it_by_code_and_in_words(): void
    {
        foreach (['EN-20260928-0022' => ['DTE-TEST-ING-019', 'CODE'], 'EN-20260928-0023' => ['DTE-TEST-ING-020', 'WRITTEN']] as $code => [$dteNumber, $reference]) {
            $order = DB::table('entry_orders')->where('company_id', $this->companyId)->where('code', $code)->first();

            $this->assertNotNull($order, $code);
            $this->assertSame(['IN_TRANSIT', 'MIXED'], [$order->status, $order->sex_composition]);
            $breeds = DB::table('entry_order_breeds')->join('breeds', 'breeds.id', '=', 'entry_order_breeds.breed_id')
                ->where('entry_order_id', $order->id)->orderBy('position')
                ->get(['breeds.name', 'head_count', 'male_count', 'female_count'])->map(fn ($b) => [$b->name, (int) $b->head_count, (int) $b->male_count, (int) $b->female_count])->all();
            $this->assertSame([['Angus', 5, 5, 0], ['Braford', 5, 0, 5]], $breeds);
            $this->assertSame(4, DB::table('entry_order_destinations')->where('entry_order_id', $order->id)->whereNotNull('entry_order_breed_id')->count());

            $this->assertSame($dteNumber, DB::table('entry_order_dtes')->where('entry_order_id', $order->id)->value('dte_number'));
            $sheet = DB::table('entry_order_receipt_sheets')->where('entry_order_id', $order->id)->first();
            $this->assertSame(['RULE', $reference, 10], [$sheet->destination_mode, $sheet->reference_mode, (int) $sheet->expected_head_count]);
        }
    }

    public function test_the_samples_of_tanda_1_wait_in_transit_with_their_sheet(): void
    {
        $expected = [
            'EN-20260928-0024' => [10, 10, 2],
            'EN-20260928-0025' => [10, 10, 2],
            'EN-20260928-0029' => [10, 10, 2],
            'EN-20260928-0030' => [20, 20, 1],
            'EN-20260928-0031' => [10, 10, 1],
            'EN-20260928-0032' => [10, 10, 1],
            'EN-20260928-0033' => [5, 5, 1],
        ];

        foreach ($expected as $code => [$head, $sheetHead, $rules]) {
            $order = DB::table('entry_orders')->where('company_id', $this->companyId)->where('code', $code)->first();
            $this->assertNotNull($order, $code);
            $this->assertSame('IN_TRANSIT', $order->status, $code);
            $this->assertSame($head, (int) DB::table('entry_order_dtes')->where('entry_order_id', $order->id)->value('head_count'), $code);
            $this->assertSame($rules, DB::table('entry_order_destinations')->where('entry_order_id', $order->id)->count(), $code);
            $sheet = DB::table('entry_order_receipt_sheets')->where('entry_order_id', $order->id)->first();
            $this->assertSame(['RULE', $sheetHead], [$sheet->destination_mode, (int) $sheet->expected_head_count], $code);
        }

        // Two pages: 20 head and 4 free lines.
        $twoPages = DB::table('entry_order_receipt_sheets')->join('entry_orders', 'entry_orders.id', '=', 'entry_order_receipt_sheets.entry_order_id')
            ->where('entry_orders.code', 'EN-20260928-0030')->value('page_count');
        $this->assertSame(2, (int) $twoPages);
        // Part received by count: 6 wait for their caravan, 4 in transit.
        $mixed = DB::table('entry_order_dtes')->join('entry_orders', 'entry_orders.id', '=', 'entry_order_dtes.entry_order_id')
            ->where('entry_orders.code', 'EN-20260928-0031')->first(['uncaravaned_head_count', 'heads_received_at']);
        $this->assertSame(6, (int) $mixed->uncaravaned_head_count);
        $this->assertSame('2026-10-03', substr((string) $mixed->heads_received_at, 0, 10));
    }

    public function test_the_company_starts_with_ten_active_batches_all_with_animals(): void
    {
        $batches = $this->ownBatches();

        $this->assertCount(10, $batches);
        $this->assertSame(10, $batches->where('is_active', true)->count());

        foreach ($batches as $batch) {
            $this->assertGreaterThan(0, DB::table('caravans')->where('batch_id', $batch->id)->count(), "{$batch->name} está vacío");
        }

        $this->assertSame(0, DB::table('caravans')->where('company_id', $this->companyId)->whereNull('batch_id')->count());
    }

    public function test_two_batches_are_under_a_natural_service_with_fit_bulls_among_their_cows(): void
    {
        $orders = DB::table('service_orders')->where('company_id', $this->companyId)->get();

        $this->assertCount(2, $orders);

        foreach ($orders as $order) {
            $this->assertSame('APPROVED', $order->status);
            $this->assertSame('NATURAL', $order->service_method);

            $batchId = DB::table('service_order_batches')->where('service_order_id', $order->id)->orderBy('id')->value('batch_id');
            $cows = DB::table('caravans')->where('batch_id', $batchId)->where('sex', 'H')->count();
            $this->assertSame($cows, DB::table('service_order_females')->where('service_order_id', $order->id)->count());

            $bulls = DB::table('service_order_males')->where('service_order_id', $order->id)->pluck('male_caravan_id');
            $this->assertCount(2, $bulls);
            $this->assertSame(2, DB::table('caravans')->where('batch_id', $batchId)->whereIn('id', $bulls)->count());
            foreach (Caravan::withoutGlobalScopes()->whereIn('id', $bulls)->with('bullHealthEvaluation')->get() as $bull) {
                $this->assertSame('APT', $bull->bullHealthEvaluation?->status);
            }
        }
    }

    public function test_every_animal_has_its_category_and_a_current_weight(): void
    {
        $animals = DB::table('caravans')->where('company_id', $this->companyId);

        $this->assertGreaterThan(200, (clone $animals)->count());
        $this->assertSame(0, (clone $animals)->whereNull('category_id')->count());
        $this->assertSame(0, (clone $animals)->whereNull('breed_id')->count());
        $this->assertSame(
            (clone $animals)->count(),
            (clone $animals)->join('caravan_weights', 'caravan_weights.caravan_id', '=', 'caravans.id')->where('caravan_weights.current', true)->count(),
            'Cada animal tiene exactamente un peso vigente'
        );
    }

    public function test_the_figures_of_each_batch_come_from_its_animals(): void
    {
        foreach ($this->ownBatches() as $batch) {
            $weights = DB::table('caravans')
                ->join('caravan_weights', 'caravan_weights.caravan_id', '=', 'caravans.id')
                ->where('caravans.batch_id', $batch->id)
                ->where('caravan_weights.current', true)
                // The weights describe the herd: a bull of a running service is stock, but passing through.
                ->whereNotExists(fn ($stay) => $stay->selectRaw('1')
                    ->from('service_order_males')
                    ->join('service_orders', 'service_orders.id', '=', 'service_order_males.service_order_id')
                    ->join('service_order_batches', 'service_order_batches.service_order_id', '=', 'service_orders.id')
                    ->whereColumn('service_order_males.male_caravan_id', 'caravans.id')
                    ->whereColumn('service_order_batches.batch_id', 'caravans.batch_id')
                    ->where('service_order_males.status', 'ACTIVE')
                    ->where('service_orders.status', 'APPROVED'));

            $this->assertSame(DB::table('caravans')->where('batch_id', $batch->id)->count(), (int) $batch->caravans_count, $batch->name);
            $this->assertSame((clone $weights)->count(), (int) $batch->weighed_count, $batch->name);
            $this->assertEqualsWithDelta((float) (clone $weights)->sum('caravan_weights.weight'), (float) $batch->total_weight, 0.01, $batch->name);
            $this->assertGreaterThanOrEqual(4, DB::table('batch_weights')->where('batch_id', $batch->id)->count(), "{$batch->name} sin curva");
        }
    }

    public function test_the_calves_at_foot_are_tied_to_their_mothers(): void
    {
        $batchId = DB::table('batches')->where('name', 'Vacas con Cría al Pie')->value('id');

        $this->assertSame(14, (int) Batch::withNursingCalves()->find($batchId)->nursing_count);
        $this->assertSame(14, DB::table('caravan_lineage')->where('is_nursing', true)->whereNotNull('mother_id')->count());
    }

    public function test_the_test_scenarios_can_still_be_seeded_on_top(): void
    {
        $this->seed(\Database\Seeders\TestScenariosSeeder::class);

        foreach (['LOTE TEST CRIA', 'Lote Testing Parición', 'Srv Rodeo en Servicio', 'Prueba Castración'] as $scenario) {
            $this->assertTrue(DB::table('batches')->where('name', $scenario)->exists(), "Falta {$scenario}");
        }
        $this->assertTrue(DB::table('caravans')->where('identification', 'DST-T-01')->exists());
        $this->assertTrue(DB::table('caravans')->where('identification', 'PAR-V-01')->exists());
    }
}
