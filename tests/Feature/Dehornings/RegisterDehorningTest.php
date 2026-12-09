<?php

declare(strict_types=1);

namespace Tests\Feature\Dehornings;

use App\Core\Enums\DehorningMethod;
use App\Core\Enums\DehorningStatus;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanCastration;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanDeath;
use App\Models\CaravanDehorning;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\DeathCause;
use App\Models\ExitOrder;
use App\Models\ExitOrderAnimal;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\TestCase;

class RegisterDehorningTest extends TestCase
{
    use ActsAsCompanyOwner;

    private const URL = 'http://test.localhost/api/caravans/dehornings';

    private Tenant $tenant;
    private Company $company;
    private Company $otherCompany;
    private Batch $batch;
    private int $terneroCatId;
    private int $novillitoCatId;
    private int $novilloCatId;
    private int $toritoCatId;
    private int $toroCatId;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();
        $this->assertNotNull($this->company);
        $this->otherCompany = Company::create(['name' => 'Otra Empresa', 'is_active' => true]);

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->batch = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Descorne Reg', 'is_active' => true]);

        $categories = AnimalCategory::pluck('id', 'code');
        $this->terneroCatId = (int) $categories['TERNERO'];
        $this->novillitoCatId = (int) $categories['NOVILLITO'];
        $this->novilloCatId = (int) $categories['NOVILLO'];
        $this->toritoCatId = (int) $categories['TORITO'];
        $this->toroCatId = (int) $categories['TORO'];

        $this->actAsOwnerOfEveryCompany();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        parent::tearDown();
    }

    public function test_registers_dehorning_across_all_male_stages_without_changing_categories(): void
    {
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'MADRE-DH-01',
            'sex' => 'H',
            'teeth' => 6,
        ]);

        // 1. Nursing untagged calf (mamón sin caravana)
        $untaggedCalf = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => null,
            'sex' => 'M',
            'category_id' => $this->terneroCatId,
            'teeth' => 0,
        ]);
        CaravanLineage::create([
            'caravan_id' => $untaggedCalf->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-09-01',
            'is_nursing' => true,
        ]);

        // 2. Weaned calf (destetado) already castrated
        $weanedCalf = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-TERN-01',
            'sex' => 'M',
            'category_id' => $this->terneroCatId,
            'teeth' => 0,
        ]);
        CaravanLineage::create([
            'caravan_id' => $weanedCalf->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-01-15',
            'is_nursing' => false,
        ]);
        CaravanCastration::create([
            'company_id' => $this->company->id,
            'caravan_id' => $weanedCalf->id,
            'castrated_on' => '2026-03-01',
            'from_category_id' => $this->terneroCatId,
        ]);

        // 3. Novillito (castrado joven)
        $novillito = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-NOVTO-01',
            'sex' => 'M',
            'category_id' => $this->novillitoCatId,
            'teeth' => 2,
        ]);

        // 4. Novillo (castrado adulto)
        $novillo = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-NOV-01',
            'sex' => 'M',
            'category_id' => $this->novilloCatId,
            'teeth' => 4,
        ]);

        // 5. Torito in active service order (should still be dehornable)
        $torito = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-TORITO-01',
            'sex' => 'M',
            'category_id' => $this->toritoCatId,
            'teeth' => 2,
        ]);
        $so = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'code' => 'SO-DH-001',
            'status' => 'APPROVED',
            'planned_start_date' => '2026-10-01',
        ]);
        \App\Models\ServiceOrderBatch::forOrder($so, (int) $so->batch_id);
        ServiceOrderMale::create([
            'company_id' => $this->company->id,
            'service_order_id' => $so->id,
            'male_caravan_id' => $torito->id,
            'status' => 'ACTIVE',
        ]);

        // 6. Toro adulto (entero adulto)
        $toro = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-TORO-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);

        $response = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL, [
                'dehorned_on' => '2026-10-30',
                'method' => DehorningMethod::GUILLOTINE->value,
                'notes' => 'Descorne en manga',
                'items' => [
                    ['caravan_id' => $untaggedCalf->id],
                    ['caravan_id' => $weanedCalf->id],
                    ['caravan_id' => $novillito->id],
                    ['caravan_id' => $novillo->id],
                    ['caravan_id' => $torito->id],
                    ['caravan_id' => $toro->id],
                ],
            ]);

        $response->assertStatus(201);
        $this->assertCount(6, $response->json());
        $this->assertSame(DehorningMethod::GUILLOTINE->label(), $response->json('0.method_label'));

        $expectedCategories = [
            [$untaggedCalf, $this->terneroCatId],
            [$weanedCalf, $this->terneroCatId],
            [$novillito, $this->novillitoCatId],
            [$novillo, $this->novilloCatId],
            [$torito, $this->toritoCatId],
            [$toro, $this->toroCatId],
        ];

        foreach ($expectedCategories as [$animal, $expectedCatId]) {
            $animal->refresh();
            $this->assertSame($expectedCatId, (int) $animal->category_id);

            $record = CaravanDehorning::where('caravan_id', $animal->id)->first();
            $this->assertNotNull($record);
            $this->assertSame('2026-10-30', $record->dehorned_on->format('Y-m-d'));
            $this->assertSame(DehorningMethod::GUILLOTINE->value, $record->method);
            $this->assertSame('Descorne en manga', $record->notes);
            $this->assertSame($expectedCatId, (int) $record->category_id);
            $this->assertNull($record->voided_at);

            $this->assertSame(0, CaravanCategoryChange::where('caravan_id', $animal->id)->count());
        }

        // Verify CaravanResource, CaravanSummaryResource and DatasheetResource serialization
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/caravans/{$toro->id}")
            ->assertOk()
            ->assertJsonPath('data.dehorning_status', DehorningStatus::DEHORNED->value)
            ->assertJsonPath('data.dehorning_status_label', DehorningStatus::DEHORNED->label())
            ->assertJsonPath('data.dehorning.dehorned_on', '2026-10-30')
            ->assertJsonPath('data.dehorning.method', DehorningMethod::GUILLOTINE->value)
            ->assertJsonPath('data.dehorning.method_label', DehorningMethod::GUILLOTINE->label())
            ->assertJsonPath('data.dehorning.category_code', 'TORO')
            ->assertJsonPath('data.dehorning.category_name', 'Toro Reproductor');

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/caravans/{$toro->id}/datasheet")
            ->assertOk()
            ->assertJsonPath('data.animal.dehorning.status', DehorningStatus::DEHORNED->value)
            ->assertJsonPath('data.animal.dehorning.date', '2026-10-30')
            ->assertJsonPath('data.animal.dehorning.method', DehorningMethod::GUILLOTINE->value)
            ->assertJsonPath('data.animal.dehorning.method_label', DehorningMethod::GUILLOTINE->label())
            ->assertJsonPath('data.animal.dehorning.category_name', 'Toro Reproductor');

        $summaryRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/caravans/summary?batch_id={$this->batch->id}&search=DH-TORO-01")
            ->assertOk();
        $this->assertSame(DehorningStatus::DEHORNED->value, $summaryRes->json('data.0.dehorning_status'));
        $this->assertSame('TORO', $summaryRes->json('data.0.dehorning.category_code'));

        // Female has null dehorning_status and null dehorning on datasheet
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/caravans/{$mother->id}")
            ->assertOk()
            ->assertJsonPath('data.dehorning_status', null)
            ->assertJsonPath('data.dehorning', null);
    }

    public function test_row_refusals_and_all_or_nothing(): void
    {
        $female = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-FEMALE-01',
            'sex' => 'H',
            'category_id' => $this->terneroCatId,
            'teeth' => 0,
        ]);

        $alreadyDehorned = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-DUP-01',
            'sex' => 'M',
            'category_id' => $this->novilloCatId,
            'teeth' => 4,
        ]);
        CaravanDehorning::create([
            'company_id' => $this->company->id,
            'caravan_id' => $alreadyDehorned->id,
            'dehorned_on' => '2026-09-15',
            'category_id' => $this->novilloCatId,
        ]);

        $dead = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-DEAD-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);
        $cause = DeathCause::firstOrCreate(['code' => 'TEST_CAUSE'], ['name' => 'Accidente', 'is_active' => true]);
        CaravanDeath::create([
            'company_id' => $this->company->id,
            'caravan_id' => $dead->id,
            'death_date' => '2026-10-01',
            'death_cause_id' => $cause->id,
            'from_batch_id' => $this->batch->id,
            'death_batch_id' => $this->batch->id,
        ]);

        $exited = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-EXIT-01',
            'sex' => 'M',
            'category_id' => $this->novillitoCatId,
            'teeth' => 2,
        ]);
        $exitOrder = ExitOrder::create([
            'company_id' => $this->company->id,
            'code' => 'EX-DH-01',
            'status' => 'EXECUTED',
            'kind' => 'REGISTERED',
            'reason' => 'SALE',
            'planned_head_count' => 1,
            'exit_date' => '2026-10-05',
        ]);
        ExitOrderAnimal::create([
            'company_id' => $this->company->id,
            'exit_order_id' => $exitOrder->id,
            'caravan_id' => $exited->id,
            'status' => 'EXITED',
            'exited_at' => '2026-10-05',
        ]);

        $noCategory = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-NOCAT-01',
            'sex' => 'M',
            'category_id' => null,
            'teeth' => 0,
        ]);

        $foreign = Caravan::withoutGlobalScopes()->create([
            'company_id' => $this->otherCompany->id,
            'identification' => 'DH-FOREIGN-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);

        $eligible = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-ELIGIBLE-01',
            'sex' => 'M',
            'category_id' => $this->novilloCatId,
            'teeth' => 4,
        ]);

        $response = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL, [
                'dehorned_on' => '2026-10-30',
                'items' => [
                    ['caravan_id' => $female->id],
                    ['caravan_id' => $alreadyDehorned->id],
                    ['caravan_id' => $dead->id],
                    ['caravan_id' => $exited->id],
                    ['caravan_id' => $noCategory->id],
                    ['caravan_id' => $foreign->id],
                    ['caravan_id' => $eligible->id],
                ],
            ]);

        $response->assertStatus(422);
        $errors = $response->json('errors');

        $this->assertStringContainsString('sólo se descornan machos', $errors['items.0.caravan_id'][0]);
        $this->assertStringContainsString('ya está descornado desde 15/09/2026', $errors['items.1.caravan_id'][0]);
        $this->assertStringContainsString('muerto', $errors['items.2.caravan_id'][0]);
        $this->assertStringContainsString('egresó', $errors['items.3.caravan_id'][0]);
        $this->assertStringContainsString('asigná la categoría primero', $errors['items.4.caravan_id'][0]);
        $this->assertStringContainsString('no existe o no pertenece a la empresa', $errors['items.5.caravan_id'][0]);

        // All or nothing: eligible male was NOT dehorned
        $this->assertDatabaseMissing('caravan_dehornings', [
            'caravan_id' => $eligible->id,
        ]);
    }

    public function test_refuses_future_date_date_before_birth_and_invalid_method(): void
    {
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-MOTHER-02',
            'sex' => 'H',
            'teeth' => 6,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-CALF-BIRTH',
            'sex' => 'M',
            'category_id' => $this->terneroCatId,
            'teeth' => 0,
        ]);
        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-08-01',
        ]);

        // Date before birth
        $responseBefore = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL, [
                'dehorned_on' => '2026-07-15',
                'items' => [
                    ['caravan_id' => $calf->id],
                ],
            ]);
        $responseBefore->assertStatus(422);
        $this->assertStringContainsString('no puede ser anterior al nacimiento', $responseBefore->json('errors')['items.0.caravan_id'][0]);

        // Future date
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL, [
                'dehorned_on' => date('Y-m-d', strtotime('+5 days')),
                'items' => [
                    ['caravan_id' => $calf->id],
                ],
            ])
            ->assertStatus(422);

        // Invalid method
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL, [
                'dehorned_on' => '2026-10-30',
                'method' => 'INVALID_METHOD',
                'items' => [
                    ['caravan_id' => $calf->id],
                ],
            ])
            ->assertStatus(422);
    }
}
