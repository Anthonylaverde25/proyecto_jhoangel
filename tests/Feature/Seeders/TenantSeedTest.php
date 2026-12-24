<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\Batch;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use App\Application\UseCases\Paddocks\DrawPaddockBoundaryUseCase;
use Database\Seeders\EntryOrderSampleSheetSeeder;
use Database\Seeders\PaddockBoundaryDemoSeeder;
use Database\Seeders\PaddockCoverDemoSeeder;
use Database\Seeders\PaddockEnvironmentDemoSeeder;
use Database\Seeders\PaddockWaterloggingDemoSeeder;
use Database\Seeders\PaddockWaterTableDemoSeeder;
use Database\Seeders\RodeoDemoSeeder;
use Database\Seeders\SanitaryBullsScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A new tenant starts with a small, clean rodeo in its paddocks: the figures on its screens come from
 * its animals, no order is running, and the test scenarios (the ING-03 sample orders among them) stay
 * out of it until someone asks for them.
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
        $this->seed(EntryOrderSampleSheetSeeder::class);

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
        $this->seed(EntryOrderSampleSheetSeeder::class);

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
        $this->seed(EntryOrderSampleSheetSeeder::class);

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
        $this->seed(EntryOrderSampleSheetSeeder::class);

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
        $this->seed(EntryOrderSampleSheetSeeder::class);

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

    public function test_the_company_starts_with_five_batches_all_with_animals(): void
    {
        $batches = $this->ownBatches();

        $this->assertEqualsCanonicalizing(
            [RodeoDemoSeeder::BATCH_COWS, RodeoDemoSeeder::BATCH_HEIFERS, RodeoDemoSeeder::BATCH_RECRIA, RodeoDemoSeeder::BATCH_BULLS, RodeoDemoSeeder::BATCH_FATTENING],
            $batches->pluck('name')->all()
        );
        $this->assertSame(5, $batches->where('is_active', true)->count());

        foreach ($batches as $batch) {
            $this->assertGreaterThan(0, DB::table('caravans')->where('batch_id', $batch->id)->count(), "{$batch->name} está vacío");
        }

        $this->assertSame(81, DB::table('caravans')->where('company_id', $this->companyId)->count());
        $this->assertSame(0, DB::table('caravans')->where('company_id', $this->companyId)->whereNull('batch_id')->count());
    }

    public function test_every_batch_grazes_its_paddock_and_the_este_rests(): void
    {
        $this->assertSame([...array_keys(RodeoDemoSeeder::PADDOCKS), ...array_keys(PaddockCoverDemoSeeder::MAIN_PADDOCKS)], DB::table('paddocks')->where('company_id', $this->companyId)->orderBy('id')->pluck('name')->all());

        $openStays = DB::table('batch_paddock_stays')
            ->join('batches', 'batches.id', '=', 'batch_paddock_stays.batch_id')
            ->join('paddocks', 'paddocks.id', '=', 'batch_paddock_stays.paddock_id')
            ->where('batches.company_id', $this->companyId)
            ->whereNull('batch_paddock_stays.left_on')
            ->selectRaw('batches.name as batch_name, paddocks.name as paddock_name')
            ->pluck('paddock_name', 'batch_name')
            ->all();

        $this->assertEquals([
            RodeoDemoSeeder::BATCH_COWS => 'Potrero Norte',
            RodeoDemoSeeder::BATCH_HEIFERS => 'Potrero Norte',
            RodeoDemoSeeder::BATCH_RECRIA => 'Potrero Sur',
            RodeoDemoSeeder::BATCH_BULLS => 'Corral de toros',
            RodeoDemoSeeder::BATCH_FATTENING => 'Corral de engorde',
        ], $openStays);

        $este = DB::table('paddocks')->where('company_id', $this->companyId)->where('name', 'Potrero Este')->value('id');
        $this->assertSame(0, DB::table('batch_paddock_stays')->where('paddock_id', $este)->whereNull('left_on')->count());
        $this->assertSame(1, DB::table('batch_paddock_stays')->where('paddock_id', $este)->whereNotNull('left_on')->count());
    }

    public function test_no_order_is_running(): void
    {
        foreach (['service_orders', 'entry_orders', 'weaning_orders', 'birth_orders'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_the_torada_holds_four_fit_bulls_and_one_never_evaluated(): void
    {
        $toradaId = DB::table('batches')->where('company_id', $this->companyId)->where('name', RodeoDemoSeeder::BATCH_BULLS)->value('id');
        $bulls = Caravan::withoutGlobalScopes()->where('batch_id', $toradaId)->with('bullHealthEvaluation')->get();

        $this->assertCount(5, $bulls);
        $fit = $bulls->filter(fn (Caravan $bull): bool => $bull->bullHealthEvaluation?->status === 'APT');
        $this->assertEqualsCanonicalizing(RodeoDemoSeeder::BULL_TAGS, $fit->pluck('identification')->all());
        $unevaluated = $bulls->reject(fn (Caravan $bull): bool => in_array($bull->identification, RodeoDemoSeeder::BULL_TAGS, true));
        $this->assertCount(1, $unevaluated);
        // The aptitude engine leaves it pending: no examination and no laboratory row of its own.
        $this->assertNotSame('APT', $unevaluated->first()->bullHealthEvaluation?->status);
        $this->assertSame(0, DB::table('bull_lab_samples')->where('caravan_id', $unevaluated->first()->id)->count());
    }

    public function test_every_animal_has_its_category_and_a_current_weight(): void
    {
        $animals = DB::table('caravans')->where('company_id', $this->companyId);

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
                ->where('caravan_weights.current', true);

            $this->assertSame(DB::table('caravans')->where('batch_id', $batch->id)->count(), (int) $batch->caravans_count, $batch->name);
            $this->assertSame((clone $weights)->count(), (int) $batch->weighed_count, $batch->name);
            $this->assertEqualsWithDelta((float) (clone $weights)->sum('caravan_weights.weight'), (float) $batch->total_weight, 0.01, $batch->name);
            $this->assertGreaterThanOrEqual(4, DB::table('batch_weights')->where('batch_id', $batch->id)->count(), "{$batch->name} sin curva");
        }
    }

    public function test_the_calves_at_foot_are_tied_to_their_mothers(): void
    {
        $batchId = DB::table('batches')->where('company_id', $this->companyId)->where('name', RodeoDemoSeeder::BATCH_COWS)->value('id');

        $this->assertSame(RodeoDemoSeeder::COWS_WITH_CALF, (int) Batch::withNursingCalves()->find($batchId)->nursing_count);
        $this->assertSame(RodeoDemoSeeder::COWS_WITH_CALF, DB::table('caravan_lineage')->where('is_nursing', true)->whereNotNull('mother_id')->count());
    }

    public function test_the_batches_of_the_second_company_share_a_single_paddock(): void
    {
        $companyId = (int) Company::query()->where('name', 'Hacienda Secundaria')->value('id');

        $this->assertSame(['Potrero Único', 'La Avena'], DB::table('paddocks')->where('company_id', $companyId)->orderBy('id')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Vientres', 'Recría', 'Toros'], DB::table('batches')->where('company_id', $companyId)->pluck('name')->all());
        $this->assertSame(20, DB::table('caravans')->where('company_id', $companyId)->count());

        $inPaddock = DB::table('batch_paddock_stays')
            ->join('batches', 'batches.id', '=', 'batch_paddock_stays.batch_id')
            ->where('batches.company_id', $companyId)
            ->whereNull('batch_paddock_stays.left_on')
            ->pluck('batches.name')
            ->all();
        $this->assertEqualsCanonicalizing(['Vientres', 'Recría'], $inPaddock);
    }

    /** @return array<string, list<string>> paddock => its uses, oldest first: "USE start>end plants" */
    private function usesByPaddock(): array
    {
        $uses = [];
        foreach (DB::table('paddock_forage_covers as c')->join('paddocks as p', 'p.id', '=', 'c.paddock_id')->orderBy('c.id')->get(['c.*', 'p.name']) as $cover) {
            $plants = DB::table('paddock_cover_forages as cf')->join('forages as f', 'f.id', '=', 'cf.forage_id')
                ->where('cf.paddock_forage_cover_id', $cover->id)->orderBy('f.code')->pluck('f.code')->implode('+');
            $day = static fn (?string $date): string => $date === null ? '' : substr($date, 0, 10);
            $uses[$cover->name][] = trim("{$cover->land_use} {$day($cover->started_on)}>{$day($cover->ended_on)} {$plants}");
        }

        return $uses;
    }

    public function test_every_pasture_has_its_use_and_between_them_all_four_are_seen(): void
    {
        $this->assertEquals([
            'Potrero Norte' => ['CROP 2023-11-05>2024-03-20 SOYBEAN', 'FORAGE 2024-03-20> TALL_FESCUE+WHITE_CLOVER'],
            'Potrero Sur' => ['FORAGE 2025-03-25> ALFALFA+ORCHARDGRASS'],
            'Potrero Este' => ['FORAGE 2026-03-10>2026-12-05 HAIRY_VETCH+WHITE_OAT', 'FORAGE 2026-12-05> FORAGE_SORGHUM'],
            'Potrero Oeste' => ['CROP 2025-11-15>2026-04-20 SOYBEAN', 'STUBBLE 2026-04-20>2026-10-20 SOYBEAN', 'CROP 2026-10-20> MAIZE'],
            'Potrero Chico' => ['CROP 2026-07-05>2026-12-12 FORAGE_BARLEY', 'STUBBLE 2026-12-12> FORAGE_BARLEY'],
            'Potrero Bajo' => ['NATURAL > NARROWLEAF_TREFOIL'],
            'Potrero Único' => ['NATURAL >'],
            'La Avena' => ['FORAGE 2026-03-10>2026-08-15 WHITE_OAT', 'CROP 2026-08-15> WHITE_OAT'],
        ], $this->usesByPaddock());
    }

    public function test_no_batch_stands_on_a_crop(): void
    {
        $this->assertSame(0, DB::table('batch_paddock_stays as s')
            ->join('paddock_forage_covers as c', 'c.paddock_id', '=', 's.paddock_id')
            ->whereNull('s.left_on')->whereNull('c.ended_on')->where('c.land_use', 'CROP')->count());
    }

    public function test_seeding_the_uses_again_only_fills_the_paddocks_without_one(): void
    {
        $expected = $this->usesByPaddock();
        $id = static fn (string $name): int => (int) DB::table('paddocks')->where('name', $name)->value('id');
        // The producer changed one and the other lost its history.
        DB::table('paddock_forage_covers')->where('paddock_id', $id('Potrero Sur'))->update(['land_use' => 'NATURAL']);
        DB::table('paddock_forage_covers')->where('paddock_id', $id('Potrero Oeste'))->delete();
        $paddocks = DB::table('paddocks')->count();

        $this->seed(PaddockCoverDemoSeeder::class);

        $expected['Potrero Sur'] = ['NATURAL 2025-03-25> ALFALFA+ORCHARDGRASS'];
        $this->assertEquals($expected, $this->usesByPaddock());
        $this->assertSame($paddocks, DB::table('paddocks')->count());
    }

    public function test_three_paddocks_come_with_their_kinds_of_land_and_seeding_again_keeps_the_changes(): void
    {
        $expected = [
            'Potrero Sur' => ['UPLAND' => null],
            'Potrero Oeste' => ['UPLAND' => 60.0, 'MIDSLOPE' => 20.0],
            'Potrero Bajo' => ['SWEET_LOWLAND' => 35.0, 'SALINE_LOWLAND' => 25.0],
        ];
        $this->assertEquals($expected, $this->environmentsByPaddock());

        // The producer corrected one and cleared another.
        $id = static fn (string $name): int => (int) DB::table('paddocks')->where('name', $name)->value('id');
        DB::table('paddock_environments')->where('paddock_id', $id('Potrero Sur'))->update(['environment' => 'MIDSLOPE']);
        DB::table('paddock_environments')->where('paddock_id', $id('Potrero Bajo'))->delete();

        $this->seed(PaddockEnvironmentDemoSeeder::class);

        $expected['Potrero Sur'] = ['MIDSLOPE' => null];
        $this->assertEquals($expected, $this->environmentsByPaddock());
    }

    public function test_two_paddocks_come_with_their_water_and_seeding_again_keeps_what_was_corrected(): void
    {
        $rows = static fn (string $name): \Illuminate\Support\Collection => DB::table('paddock_waterloggings')
            ->join('paddocks', 'paddocks.id', '=', 'paddock_waterloggings.paddock_id')
            ->where('paddocks.name', $name)->orderBy('started_on')->pluck('ended_on');

        $this->assertDatabaseCount('paddock_waterloggings', 4);
        $this->assertCount(3, $rows('Potrero Bajo'));
        $this->assertNull($rows('Potrero Bajo')->last());
        $this->assertNotNull($rows('Potrero Oeste')->sole());

        // The water is gone: seeding again does not bring it back.
        DB::table('paddock_waterloggings')->whereNull('ended_on')->update(['ended_on' => now()->toDateString()]);
        $this->seed(PaddockWaterloggingDemoSeeder::class);

        $this->assertDatabaseCount('paddock_waterloggings', 4);
        $this->assertNotNull($rows('Potrero Bajo')->last());
    }

    public function test_two_paddocks_come_with_their_water_table_and_seeding_again_keeps_what_was_corrected(): void
    {
        $this->assertDatabaseCount('paddock_water_table_readings', 6);

        $this->assertDatabaseCount('paddock_water_table_salinities', 3);

        $last = DB::table('paddock_water_table_readings')->orderByDesc('measured_on')->orderBy('id')->value('id');
        DB::table('paddock_water_table_readings')->where('id', $last)->update(['depth_m' => 0.9]);
        $this->seed(PaddockWaterTableDemoSeeder::class);

        $this->assertDatabaseCount('paddock_water_table_readings', 6);
        $this->assertEquals(0.9, DB::table('paddock_water_table_readings')->where('id', $last)->value('depth_m'));
        $this->assertDatabaseCount('paddock_water_table_salinities', 3);
    }

    /** @return array<string, array<string, ?float>> paddock name => kind of land => hectares */
    private function environmentsByPaddock(): array
    {
        $byPaddock = [];
        foreach (DB::table('paddock_environments')->join('paddocks', 'paddocks.id', '=', 'paddock_environments.paddock_id')
            ->get(['paddocks.name', 'paddock_environments.environment', 'paddock_environments.area_ha']) as $row) {
            $byPaddock[$row->name][$row->environment] = $row->area_ha === null ? null : (float) $row->area_ha;
        }

        return $byPaddock;
    }

    /** @return array<string, float> paddock name => hectares of its current outline */
    private function currentOutlines(): array
    {
        return DB::table('paddock_boundaries')
            ->join('paddocks', 'paddocks.id', '=', 'paddock_boundaries.paddock_id')
            ->whereNull('paddock_boundaries.superseded_at')
            ->pluck('paddock_boundaries.area_ha', 'paddocks.name')
            ->map(static fn ($ha): float => (float) $ha)
            ->all();
    }

    public function test_the_paddocks_come_drawn_on_the_map_one_case_each(): void
    {
        $outlines = $this->currentOutlines();

        $this->assertEqualsCanonicalizing(['Potrero Norte', 'Potrero Sur', 'Potrero Este', 'Corral de toros', 'Corral de engorde', 'Potrero Oeste', 'Potrero Chico', 'Potrero Bajo', 'Potrero Único', 'La Avena'], array_keys($outlines));
        foreach (PaddockCoverDemoSeeder::MAIN_PADDOCKS + PaddockCoverDemoSeeder::SECONDARY_PADDOCKS as $name => $declared) {
            $this->assertEqualsWithDelta($declared, $outlines[$name], $declared * 0.05, "{$name} is within 5 % of its hectares.");
        }
        // Norte within 5 % of its 100 ha, Sur beyond 5 % of its 120 ha, Único within 5 % of its 150 ha.
        $this->assertEqualsWithDelta(98.1, $outlines['Potrero Norte'], 0.1);
        $this->assertGreaterThan(126.0, $outlines['Potrero Sur']);
        $this->assertEqualsWithDelta(80.0, $outlines['Potrero Este'], 4.0);
        $this->assertEqualsWithDelta(144.3, $outlines['Potrero Único'], 0.1);
        $this->assertLessThan(1.0, $outlines['Corral de toros']);
        $this->assertNull(DB::table('paddocks')->where('name', 'Corral de toros')->value('area_ha'), 'The pen is drawn without declared hectares.');

        $secondaryId = (int) DB::table('paddocks')->where('name', 'Potrero Único')->value('company_id');
        $this->assertNotSame($this->companyId, $secondaryId);
    }

    public function test_seeding_the_outlines_again_neither_duplicates_nor_overwrites_a_drawing(): void
    {
        $norteId = (int) DB::table('paddocks')->where('company_id', $this->companyId)->where('name', 'Potrero Norte')->value('id');
        $redrawn = [[-58.29, -37.765], [-58.285, -37.765], [-58.285, -37.769], [-58.29, -37.769], [-58.29, -37.765]];
        app(DrawPaddockBoundaryUseCase::class)($norteId, $this->companyId, ['type' => 'Polygon', 'coordinates' => [$redrawn]], null);
        $rows = DB::table('paddock_boundaries')->count();
        $before = $this->currentOutlines();

        $this->seed(PaddockBoundaryDemoSeeder::class);

        $this->assertSame($rows, DB::table('paddock_boundaries')->count());
        $this->assertSame($before, $this->currentOutlines(), 'The hand-drawn Norte stays as the producer left it.');
    }

    public function test_the_test_scenarios_can_still_be_seeded_on_top(): void
    {
        $this->seed(\Database\Seeders\TestScenariosSeeder::class);

        foreach (['LOTE TEST CRIA', 'Lote Testing Parición', 'Srv Rodeo en Servicio', 'Prueba Castración', SanitaryBullsScenarioSeeder::BATCH_NAME, 'Lote Testing Trazabilidad Genética', 'Vaquillonas 9 (TEST)'] as $scenario) {
            $this->assertTrue(DB::table('batches')->where('name', $scenario)->exists(), "Falta {$scenario}");
        }
        foreach (['DST-T-01', 'PAR-V-01', 'TR-030', SanitaryBullsScenarioSeeder::ACT_BULL_PREFIX . '01'] as $tag) {
            $this->assertTrue(DB::table('caravans')->where('identification', $tag)->exists(), "Falta {$tag}");
        }
        $this->assertTrue(DB::table('entry_orders')->where('code', 'EN-20260928-0019')->exists());

        // The Torada of the base keeps its bulls.
        $toradaId = DB::table('batches')->where('company_id', $this->companyId)->where('name', RodeoDemoSeeder::BATCH_BULLS)->value('id');
        $this->assertSame(5, DB::table('caravans')->where('batch_id', $toradaId)->count());
    }
}
