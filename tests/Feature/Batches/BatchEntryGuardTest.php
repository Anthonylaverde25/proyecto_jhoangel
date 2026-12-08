<?php

declare(strict_types=1);

namespace Tests\Feature\Batches;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\Company;
use App\Models\Farm;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\Support\TestPartner;
use Tests\TestCase;

/**
 * The door of a batch: an animal only enters a batch whose type receives its category and sex
 * (BatchEntryGuard), whatever path moves it. Nothing moves when one animal does not fit.
 */
class BatchEntryGuardTest extends TestCase
{
    use ActsAsCompanyOwner;

    private Tenant $tenant;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->actAsOwnerOfEveryCompany();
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

    private function batch(string $name, ?string $typeCode, string $activity = 'RECRIA', ?int $farmId = null): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'farm_id' => $farmId,
            'activity_id' => Activity::where('code', $activity)->value('id'),
            'batch_type_id' => $typeCode !== null ? BatchType::where('code', $typeCode)->value('id') : null,
            'is_active' => true,
        ]);
    }

    private function animal(string $tag, string $category, string $sex, Batch $batch): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'identification' => $tag,
            'sex' => $sex,
            'teeth' => 0,
            'batch_id' => $batch->id,
            'category_id' => AnimalCategory::where('code', $category)->value('id'),
        ]);
    }

    private function transfer(array $caravanIds, Batch $target)
    {
        return $this->postJson('http://test.localhost/api/caravans/bulk-transfer', [
            'caravan_ids' => $caravanIds,
            'target_batch_id' => $target->id,
        ], ['X-Company-ID' => (string) $this->company->id]);
    }

    public function test_a_novillo_does_not_enter_novillitos_and_nothing_moves(): void
    {
        $source = $this->batch('Recría General', 'GROWING_MIXED');
        $steers = $this->batch('Novillitos 2026', 'GROWING_STEERS');
        $novillito = $this->animal('G-1', 'NOVILLITO', 'M', $source);
        $novillo = $this->animal('G-2', 'NOVILLO', 'M', $source);

        $response = $this->transfer([$novillito->id, $novillo->id], $steers);

        $response->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');
        $this->assertStringContainsString('G-2', (string) $response->json('message'));
        $this->assertSame($source->id, (int) $novillito->fresh()->batch_id, 'All or nothing.');
        $this->assertSame(0, CaravanMovement::where('to_batch_id', $steers->id)->count());

        $this->transfer([$novillito->id], $steers)->assertOk();
        $this->assertSame($steers->id, (int) $novillito->fresh()->batch_id);
    }

    public function test_a_calf_type_split_by_sex_refuses_the_other_sex(): void
    {
        $weaning = $this->batch('Destete 2026', 'WEANING', 'CRIA');
        $males = $this->batch('Terneros M 2026', 'GROWING_MALE_CALVES');
        $calfFemale = $this->animal('T-H', 'TERNERO', 'H', $weaning);
        $calfMale = $this->animal('T-M', 'TERNERO', 'M', $weaning);

        $response = $this->transfer([$calfFemale->id], $males)->assertStatus(422);
        $this->assertStringContainsString('Ternero hembra', (string) $response->json('message'));

        $this->transfer([$calfMale->id], $males)->assertOk();
    }

    public function test_a_general_batch_receives_any_animal(): void
    {
        $source = $this->batch('Novillitos', 'GROWING_STEERS');
        $operational = $this->batch('Operativo', 'OPERATIONAL', 'CRIA');
        $novillito = $this->animal('O-1', 'NOVILLITO', 'M', $source);

        $this->transfer([$novillito->id], $operational)->assertOk();
    }

    public function test_the_card_does_not_put_an_animal_in_a_batch_that_does_not_receive_it(): void
    {
        $heifers = $this->batch('Vaquillonas 2026', 'GROWING_HEIFERS');
        $steers = $this->batch('Novillitos 2026', 'GROWING_STEERS');
        $heifer = $this->animal('C-1', 'VAQUILLONA', 'H', $heifers);

        $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'C-1',
            'sex' => 'H',
            'teeth' => 0,
            'batch_id' => $steers->id,
        ], ['X-Company-ID' => (string) $this->company->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        $this->assertSame($heifers->id, (int) $heifer->fresh()->batch_id);
    }

    public function test_a_purchase_is_assigned_only_to_a_batch_that_receives_it(): void
    {
        $provider = TestPartner::create(['name' => 'Cabaña San Pedro', 'cuit' => '30-99887766-5', 'is_active' => true]);
        $farm = Farm::create(['name' => 'Origen', 'renspa' => '01.002.3.00456/00', 'provider_id' => $provider->id, 'is_active' => true]);
        $external = $this->batch('Remate 14', null, 'RECRIA', $farm->id);
        $steers = $this->batch('Novillitos 2026', 'GROWING_STEERS');
        $heifer = $this->animal('X-1', 'VAQUILLONA', 'H', $external);

        $this->postJson('http://test.localhost/api/batches/assign-to-own', [
            'caravan_ids' => [$heifer->id],
            'target_batch_id' => $steers->id,
        ], ['X-Company-ID' => (string) $this->company->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        $this->assertSame($external->id, (int) $heifer->fresh()->batch_id);
    }

    public function test_an_animal_whose_category_changed_inside_its_batch_is_listed_out_of_type(): void
    {
        $calves = $this->batch('Terneros 2026', 'GROWING_CALVES');
        $steers = $this->batch('Novillitos 2026', 'GROWING_STEERS');
        $this->batch('Operativo 2026', 'OPERATIONAL', 'CRIA');
        $grown = $this->animal('OT-1', 'NOVILLITO', 'M', $calves);
        $this->animal('OT-2', 'TERNERO', 'M', $calves);

        $rows = $this->getJson('http://test.localhost/api/batches/out-of-type?batch_id=' . $calves->id, ['X-Company-ID' => (string) $this->company->id])
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($grown->id, $rows[0]['caravan_id']);
        $this->assertSame('Terneros 2026', $rows[0]['batch_name']);
        $this->assertSame('Novillito', $rows[0]['category']);
        // Only batches of a type that names the category: a general one says nothing.
        $receivers = array_column($rows[0]['batches_that_receive_it'], 'name');
        $this->assertContains('Novillitos 2026', $receivers);
        $this->assertNotContains('Operativo 2026', $receivers);
    }
}
