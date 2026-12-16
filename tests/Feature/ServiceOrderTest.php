<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\Company;
use App\Models\ServiceOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\AnimalCategory;
use App\Core\Enums\ServiceOrderStatus;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ServiceOrderTest extends TestCase
{
    private Tenant $tenant;
    private Company $company;
    private User $user;
    private Batch $sourceBatch;
    private Batch $targetBatch;
    private Caravan $bull1;
    private Caravan $bull2;
    private Caravan $cow1;
    private Caravan $cow2;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Manually migrate Landlord database
        Artisan::call('migrate');

        // 2. Create Tenant (triggers tenant migrations)
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);

        // 3. Initialize Tenancy context
        tenancy()->initialize($this->tenant);

        // 4. Get seeded company and user
        $this->company = Company::first();
        $this->assertNotNull($this->company);

        // Mock CompanyContext
        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        // Create or get user
        $this->user = User::first() ?? User::create([
            'company_id' => $this->company->id,
            'name'       => 'Test User',
            'email'      => 'test@example.com',
            'password'   => bcrypt('password'),
        ]);

        // Create CRIA activity
        $criaActivity = \App\Models\Activity::updateOrCreate(
            ['code' => 'CRIA'],
            ['name' => 'Cría']
        );

        // Create batches: the cows live in the batch that enters service, the bulls come from another.
        $this->sourceBatch = Batch::create([
            'company_id'  => $this->company->id,
            'name'        => 'Source Batch',
            'is_active'   => true,
            'activity_id' => $criaActivity->id,
        ]);

        $this->targetBatch = Batch::create([
            'company_id'  => $this->company->id,
            'name'        => 'Target Service Batch',
            'is_active'   => true,
            'activity_id' => $criaActivity->id,
        ]);

        // Create animals
        $this->bull1 = Caravan::create([
            'company_id'     => $this->company->id,
            'identification' => 99901,
            'sex'            => AnimalSex::MALE,
            'category'       => AnimalCategory::TORO,
            'batch_id'       => $this->sourceBatch->id,
        ]);

        $this->bull2 = Caravan::create([
            'company_id'     => $this->company->id,
            'identification' => 99902,
            'sex'            => AnimalSex::MALE,
            'category'       => AnimalCategory::TORO,
            'batch_id'       => $this->sourceBatch->id,
        ]);

        $this->cow1 = Caravan::create([
            'company_id'     => $this->company->id,
            'identification' => 99903,
            'sex'            => AnimalSex::FEMALE,
            'category'       => AnimalCategory::VACA,
            'batch_id'       => $this->targetBatch->id,
        ]);

        $this->cow2 = Caravan::create([
            'company_id'     => $this->company->id,
            'identification' => 99904,
            'sex'            => AnimalSex::FEMALE,
            'category'       => AnimalCategory::VACA,
            'batch_id'       => $this->targetBatch->id,
        ]);

        // F5/ADR-5: el candado sanitario pasó a ser fail-closed. Un reproductor sin evaluación
        // queda bloqueado, de modo que el fixture debe declarar la aptitud de cada toro igual que
        // lo haría un protocolo diagnóstico cargado.
        foreach ([$this->bull1, $this->bull2] as $bull) {
            \App\Models\BullHealthEvaluation::create([
                'company_id'               => $this->company->id,
                'caravan_id'               => $bull->id,
                'last_evaluation_date'     => now()->subDays(10)->toDateString(),
                'aplomo_notes'             => 'Aplomos correctos verificados en manga.',
                'scrotal_circumference_cm' => 36.0,
                'body_condition_score'     => 3.5,
                'libido'                   => 'ALTA',
                'status'                   => 'APT',
                'observations'             => 'Doble raspaje negativo y examen andrológico satisfactorio.',
            ]);
        }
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

    public function test_can_create_service_order_in_draft(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-TEST-001',
                'planned_start_date'   => '2026-06-01',
                'observations'         => 'Test observations',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow1->id, $this->cow2->id],
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('status', ServiceOrderStatus::DRAFT->value);
        // The code is always generated by the backend (SO-YYYY-NNN), whatever the client sent.
        $code = (string) $response->json('code');
        $this->assertMatchesRegularExpression('/^SO-2026-\d{3}$/', $code);
        $this->assertNotSame('SO-TEST-001', $code);

        $this->assertDatabaseHas('service_orders', [
            'code'   => $code,
            'status' => ServiceOrderStatus::DRAFT->value,
        ]);
        // The draft is planned on its batch (P17): a served-batch row still without dates.
        $this->assertDatabaseHas('service_order_batches', [
            'service_order_id' => $response->json('id'),
            'batch_id'         => $this->targetBatch->id,
            'served_from'      => null,
        ]);

        $this->assertDatabaseHas('service_order_males', [
            'male_caravan_id' => $this->bull1->id,
        ]);

        $this->assertDatabaseHas('service_order_females', [
            'female_caravan_id' => $this->cow1->id,
        ]);
    }

    public function test_cannot_create_service_order_with_conflicting_animals(): void
    {
        // 1. Create a service order first with bull1
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-FIRST-001',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id],
                'female_caravan_ids'   => [$this->cow1->id],
            ])
            ->assertStatus(201);

        // 2. Try to create a second order using bull1 (should fail due to overlap)
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-CONFLICT-002',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow2->id],
            ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['message']);
    }

    public function test_complete_state_flow_of_service_order(): void
    {
        // 1. Create draft
        $responseCreate = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-FLOW-001',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id],
                'female_caravan_ids'   => [$this->cow1->id],
            ]);
        $orderId = $responseCreate->json('id');

        // 2. Approve: nobody moves; the bull stays in his batch and serves the cows' batch.
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson("http://test.localhost/api/service-orders/{$orderId}/approve", [
                'approve' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', ServiceOrderStatus::APPROVED->value);

        $this->assertEquals($this->sourceBatch->id, Caravan::find($this->bull1->id)->batch_id);
        $this->assertEquals($this->targetBatch->id, Caravan::find($this->cow1->id)->batch_id);
        $this->assertDatabaseMissing('caravan_movements', ['caravan_id' => $this->bull1->id]);
        $this->assertDatabaseMissing('caravan_movements', ['caravan_id' => $this->cow1->id]);
        $this->assertDatabaseHas('service_order_batches', [
            'service_order_id' => $orderId,
            'batch_id'         => $this->targetBatch->id,
            'served_until'     => null,
        ]);

        // Approval starts the exposure of the cows.
        $this->assertDatabaseMissing('service_order_females', [
            'service_order_id' => $orderId,
            'exposed_from'     => null,
        ]);

        // 3. Close the order by its diagnosis, with the bull still in the batch: the cow is
        // scanned empty that day, the bull goes back now and the empty cow leaves the batch.
        $today = now()->toDateString();
        // Natural service exposes every female of the batch: all of them need a verdict.
        $femaleIds = ServiceOrder::find($orderId)->females()->pluck('caravans.id')->all();
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson("http://test.localhost/api/service-orders/{$orderId}/close-diagnosis", [
                'closing_date' => $today,
                'observations' => 'Finished service season.',
                'diagnoses' => array_map(fn ($id) => ['caravan_id' => $id, 'is_pregnant' => false], $femaleIds),
                'bull_action' => 'MOVE_NOW',
                'bull_destination_batch_id' => $this->sourceBatch->id,
                'empties_target_batch_id' => $this->sourceBatch->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('order.status', ServiceOrderStatus::SUCCESS->value)
            ->assertJsonPath('order.final_pregnancy_rate', 0)
            ->assertJsonPath('order.diagnosis_completed_at', $today);

        // The empty cow and the bull left the service batch.
        $this->assertEquals($this->sourceBatch->id, Caravan::find($this->cow1->id)->batch_id);
        $this->assertEquals($this->sourceBatch->id, Caravan::find($this->bull1->id)->batch_id);
    }

    public function test_can_update_status_via_patch_toggle(): void
    {
        // 1. Create draft
        $responseCreate = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-PATCH-001',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id],
                'female_caravan_ids'   => [$this->cow1->id],
            ]);
        $orderId = $responseCreate->json('id');

        // 2. Change status to APPROVED via PATCH toggle
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->patchJson("http://test.localhost/api/service-orders/{$orderId}/status", [
                'status' => 'APPROVED',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', ServiceOrderStatus::APPROVED->value);

        // Nobody moves: the bull stays in his batch.
        $this->assertEquals($this->sourceBatch->id, Caravan::find($this->bull1->id)->batch_id);
        $this->assertEquals($this->targetBatch->id, Caravan::find($this->cow1->id)->batch_id);
        $this->assertDatabaseMissing('caravan_movements', ['caravan_id' => $this->cow1->id]);

        // 3. Change status back to DRAFT via PATCH toggle
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->patchJson("http://test.localhost/api/service-orders/{$orderId}/status", [
                'status' => 'DRAFT',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', ServiceOrderStatus::DRAFT->value);
    }

    public function test_list_returns_all_orders_regardless_of_status(): void
    {
        // 1. Create a draft order and cancel it (a batch holds a single active service)
        $responseCreate1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id],
                'female_caravan_ids'   => [$this->cow1->id],
            ]);
        $orderId1 = $responseCreate1->json('id');

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->patchJson("http://test.localhost/api/service-orders/{$orderId1}/status", [
                'status' => 'CANCELLED',
            ])
            ->assertStatus(200);

        // 2. Create another draft order on the same batch and approve it
        $responseCreate2 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull2->id],
                'female_caravan_ids'   => [$this->cow2->id],
            ]);
        $responseCreate2->assertStatus(201);
        $orderId2 = $responseCreate2->json('id');

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson("http://test.localhost/api/service-orders/{$orderId2}/approve", [
                'approve' => true,
            ])
            ->assertStatus(200);

        // 3. Fetch list, verify both orders (CANCELLED and APPROVED) are returned
        $responseList = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->getJson('http://test.localhost/api/service-orders');

        $responseList->assertStatus(200);
        $orderIds = collect($responseList->json())->pluck('id')->toArray();

        $this->assertContains($orderId1, $orderIds);
        $this->assertContains($orderId2, $orderIds);
    }

    public function test_a_batch_cannot_hold_two_active_services(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'           => $this->targetBatch->id,
                'planned_start_date' => '2026-06-01',
                'male_caravan_ids'   => [$this->bull1->id],
                'female_caravan_ids' => [$this->cow1->id],
            ])
            ->assertStatus(201);

        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'           => $this->targetBatch->id,
                'planned_start_date' => '2026-06-01',
                'male_caravan_ids'   => [$this->bull2->id],
                'female_caravan_ids' => [$this->cow2->id],
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('ya tiene un servicio activo', (string) $response->json('message'));
    }

    public function test_natural_service_exposes_every_female_of_the_batch(): void
    {
        // Only cow1 was picked, but under natural service the bull reaches cow2 as well.
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'           => $this->targetBatch->id,
                'planned_start_date' => '2026-06-01',
                'male_caravan_ids'   => [$this->bull1->id],
                'female_caravan_ids' => [$this->cow1->id],
            ]);

        $response->assertStatus(201);
        $this->assertEqualsCanonicalizing([$this->cow1->id, $this->cow2->id], $response->json('female_caravan_ids'));
    }

    public function test_can_create_multi_sire_cooperative_service_order(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-MULTI-COOP',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow1->id, $this->cow2->id],
                'service_type'         => 'multi',
                'is_controlled_service'=> false,
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('service_type', 'multi');
        $response->assertJsonPath('is_controlled_service', false);

        $this->assertDatabaseHas('service_orders', [
            'id'                    => $response->json('id'),
            'service_type'          => 'multi',
            'is_controlled_service' => false,
        ]);
        $this->assertDatabaseHas('service_order_batches', ['service_order_id' => $response->json('id'), 'batch_id' => $this->targetBatch->id]);
    }

    public function test_can_create_multi_sire_controlled_service_order(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-MULTI-CONT',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow1->id, $this->cow2->id],
                'service_type'         => 'multi',
                'is_controlled_service'=> true,
                'female_sire_assignments' => [
                    [
                        'female_caravan_id' => $this->cow1->id,
                        'assigned_male_caravan_id' => $this->bull1->id,
                    ],
                    [
                        'female_caravan_id' => $this->cow2->id,
                        'assigned_male_caravan_id' => $this->bull2->id,
                    ]
                ]
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('service_type', 'multi');
        $response->assertJsonPath('is_controlled_service', true);

        $this->assertDatabaseHas('service_orders', [
            'id'                    => $response->json('id'),
            'service_type'          => 'multi',
            'is_controlled_service' => true,
        ]);
        $this->assertDatabaseHas('service_order_batches', ['service_order_id' => $response->json('id'), 'batch_id' => $this->targetBatch->id]);

        $this->assertDatabaseHas('service_order_females', [
            'female_caravan_id'        => $this->cow1->id,
            'assigned_male_caravan_id' => $this->bull1->id,
        ]);

        $this->assertDatabaseHas('service_order_females', [
            'female_caravan_id'        => $this->cow2->id,
            'assigned_male_caravan_id' => $this->bull2->id,
        ]);
    }

    public function test_cannot_create_controlled_service_order_without_assignments(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-MULTI-FAIL-1',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow1->id, $this->cow2->id],
                'service_type'         => 'multi',
                'is_controlled_service'=> true,
                // Missing female_sire_assignments
            ]);

        $response->assertStatus(422);
    }

    public function test_cannot_create_controlled_service_order_with_missing_female_assignments(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'             => $this->targetBatch->id,
                'code'                 => 'SO-MULTI-FAIL-2',
                'planned_start_date'   => '2026-06-01',
                'male_caravan_ids'     => [$this->bull1->id, $this->bull2->id],
                'female_caravan_ids'   => [$this->cow1->id, $this->cow2->id],
                'service_type'         => 'multi',
                'is_controlled_service'=> true,
                'female_sire_assignments' => [
                    [
                        'female_caravan_id' => $this->cow1->id,
                        'assigned_male_caravan_id' => $this->bull1->id,
                    ],
                    // cow2 is missing
                ]
            ]);

        $response->assertStatus(422);
    }

    public function test_cannot_create_service_order_with_a_fattening_batch(): void
    {
        $invernadaActivity = \App\Models\Activity::updateOrCreate(
            ['code' => 'INVERNADA'],
            ['name' => 'Invernada']
        );

        $invernadaBatch = Batch::create([
            'company_id'  => $this->company->id,
            'name'        => 'Lote Invernada Test',
            'is_active'   => true,
            'activity_id' => $invernadaActivity->id,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'           => $invernadaBatch->id,
                'code'               => 'SO-NON-CRIA-FAIL',
                'planned_start_date' => '2026-06-01',
                'male_caravan_ids'   => [$this->bull1->id],
                'female_caravan_ids' => [$this->cow1->id],
            ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => "El lote 'Lote Invernada Test' es de Invernada: sólo entran a servicio lotes de Cría o de Recría. Si son vaquillonas para servicio, pasalas antes a Recría."
        ]);
    }

    public function test_cannot_create_service_order_with_external_batch(): void
    {
        $criaActivity = \App\Models\Activity::where('code', 'CRIA')->first();

        $provider = \Tests\Support\TestPartner::create([
            'company_id' => $this->company->id,
            'name'       => 'External Provider Test',
            'cuit'       => '20-12345678-9',
        ]);

        $externalFarm = \App\Models\Farm::create([
            'company_id'  => $this->company->id,
            'name'        => 'External Farm Test',
            'provider_id' => $provider->id,
            'renspa'      => '00.000.0.00000/00',
            'is_active'   => true,
        ]);

        $externalCriaBatch = Batch::create([
            'company_id'  => $this->company->id,
            'name'        => 'Lote Cria Externo Test',
            'farm_id'     => $externalFarm->id,
            'is_active'   => true,
            'activity_id' => $criaActivity->id,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string)$this->company->id)
            ->postJson('http://test.localhost/api/service-orders', [
                'batch_id'           => $externalCriaBatch->id,
                'code'               => 'SO-EXT-CRIA-FAIL',
                'planned_start_date' => '2026-06-01',
                'male_caravan_ids'   => [$this->bull1->id],
                'female_caravan_ids' => [$this->cow1->id],
            ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => "El lote 'Lote Cria Externo Test' es externo: un servicio sólo se inicia sobre un lote propio."
        ]);
    }
}
