<?php

declare(strict_types=1);

namespace Tests\Feature\CategoryChanges;

use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanCastration;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanGestation;
use App\Models\Company;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Manual category change (POST /caravans/category-changes and GET /caravans/{id}/category-options):
 * the sex, castration and calving rules always apply; going back in age is only a correction.
 */
class ChangeCaravanCategoryTest extends TestCase
{
    private const URL = 'http://test.localhost/api/caravans/';

    private Tenant $tenant;
    private Company $company;
    private Batch $batch;

    /** @var array<string, int> */
    private array $cat = [];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();
        $this->assertNotNull($this->company);

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $user = User::first() ?? User::create([
            'company_id' => $this->company->id,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => bcrypt('password'),
        ]);
        Sanctum::actingAs($user, ['*']);

        $this->batch = Batch::first();
        $this->cat = AnimalCategory::pluck('id', 'code')->map(fn ($id) => (int) $id)->all();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        parent::tearDown();
    }

    public function test_a_castrated_calf_becomes_novillito_as_a_management_decision(): void
    {
        $calf = $this->caravan('CC-CALF-01', 'M', 'TERNERO');
        $this->castrate($calf, '2026-05-10');

        $this->change([$calf->id], 'NOVILLITO', 'MANAGEMENT_DECISION', notes: 'Pasa a recría')
            ->assertCreated()
            ->assertJsonPath('data.0.changed', true)
            ->assertJsonPath('data.0.to_category_name', 'Novillito');

        $this->assertSame($this->cat['NOVILLITO'], (int) $calf->fresh()->category_id);

        $change = CaravanCategoryChange::where('caravan_id', $calf->id)->firstOrFail();
        $this->assertSame('MANAGEMENT_DECISION', $change->cause);
        $this->assertSame('MANUAL', $change->source_type);
        $this->assertSame('Pasa a recría', $change->notes);
        $this->assertSame($this->cat['TERNERO'], (int) $change->from_category_id);
    }

    public function test_an_entire_male_becomes_a_steer_only_after_its_castration_is_registered(): void
    {
        // Only a castrated male is a steer: without a castration on record it is entire.
        $calf = $this->caravan('CC-CALF-02', 'M', 'TERNERO');
        $bull = $this->caravan('CC-TOR-02', 'M', 'TORITO');

        $this->change([$calf->id, $bull->id], 'NOVILLITO', 'MANAGEMENT_DECISION')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'registrá primero la castración'));
        $this->change([$bull->id], 'NOVILLO', 'MANAGEMENT_DECISION')->assertStatus(422);

        $this->assertSame($this->cat['TERNERO'], (int) $calf->fresh()->category_id);
        $this->assertSame(0, CaravanCategoryChange::count());

        // A load mistake (it always was a novillito) is fixed as a correction.
        $this->change([$calf->id], 'NOVILLITO', 'CORRECTION')->assertCreated();
        $this->assertSame($this->cat['NOVILLITO'], (int) $calf->fresh()->category_id);
    }

    public function test_a_castrated_animal_never_becomes_torito_or_toro(): void
    {
        $steer = $this->caravan('CC-NOV-01', 'M', 'NOVILLO');
        $calf = $this->caravan('CC-CALF-03', 'M', 'TERNERO');
        $this->castrate($calf, '2026-05-10');

        $this->change([$steer->id, $calf->id], 'TORO', 'MANAGEMENT_DECISION')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['caravan_ids.0', 'caravan_ids.1']);

        // A castration on record is never undone by a correction: it is voided from the record.
        $this->change([$calf->id], 'TORITO', 'CORRECTION')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'anulala'));

        $this->assertSame($this->cat['NOVILLO'], (int) $steer->fresh()->category_id);
        $this->assertSame($this->cat['TERNERO'], (int) $calf->fresh()->category_id);
        $this->assertSame(0, CaravanCategoryChange::count());
    }

    public function test_a_steer_loaded_by_mistake_is_fixed_only_as_a_correction(): void
    {
        $steer = $this->caravan('CC-NOV-02', 'M', 'NOVILLITO');

        $this->change([$steer->id], 'TORITO', 'MANAGEMENT_DECISION')->assertStatus(422);
        $this->change([$steer->id], 'TORITO', 'CORRECTION')->assertCreated();

        $this->assertSame($this->cat['TORITO'], (int) $steer->fresh()->category_id);
        $this->assertSame('CORRECTION', CaravanCategoryChange::where('caravan_id', $steer->id)->value('cause'));
    }

    public function test_going_back_in_age_is_only_a_correction(): void
    {
        $steer = $this->caravan('CC-NOV-03', 'M', 'NOVILLO');

        $this->change([$steer->id], 'TERNERO', 'MANAGEMENT_DECISION')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'Corrección de carga'));

        $this->change([$steer->id], 'TERNERO', 'CORRECTION')->assertCreated();
        $this->assertSame($this->cat['TERNERO'], (int) $steer->fresh()->category_id);
    }

    public function test_the_category_must_match_the_sex(): void
    {
        $cow = $this->caravan('CC-VACA-01', 'H', 'VACA');
        $bull = $this->caravan('CC-TORO-01', 'M', 'TORO');

        $this->change([$cow->id], 'TORO', 'CORRECTION')->assertStatus(422);
        $this->change([$bull->id], 'VACA', 'CORRECTION')->assertStatus(422);

        $this->assertSame(\App\Core\Enums\AnimalSex::FEMALE, $cow->fresh()->sex);
        $this->assertSame($this->cat['VACA'], (int) $cow->fresh()->category_id);
    }

    public function test_a_cow_that_calved_never_goes_back_to_vaquillona(): void
    {
        $cow = $this->caravan('CC-VACA-02', 'H', 'VACA');
        CaravanGestation::create([
            'caravan_id' => $cow->id,
            'is_current' => false,
            'success' => true,
            'start_date' => '2025-06-01',
            'end_date' => '2026-03-10',
        ]);
        $boughtCow = $this->caravan('CC-VACA-03', 'H', 'VACA');

        $this->change([$cow->id], 'VAQUILLONA', 'CORRECTION')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'parto'));

        // Without a calving on record (bought cow loaded wrong), a correction is accepted.
        $this->change([$boughtCow->id], 'VAQUILLONA', 'CORRECTION')->assertCreated();
    }

    public function test_a_selection_changes_together_or_not_at_all_and_skips_the_ones_already_there(): void
    {
        $a = $this->caravan('CC-SEL-01', 'H', 'VAQUILLONA');
        $b = $this->caravan('CC-SEL-02', 'H', 'VAQUILLONA');
        $already = $this->caravan('CC-SEL-03', 'H', 'VACA');
        $sub = (int) AnimalSubcategory::where('code', 'RODEO_GENERAL')->value('id');

        $this->change([$a->id, $b->id, $already->id], 'VACA', 'MANAGEMENT_DECISION', subcategoryId: $sub)
            ->assertCreated()
            ->assertJsonCount(3, 'data');

        // The cow already had VACA without subcategory: it moves to the subcategory chosen.
        $this->assertSame(3, CaravanCategoryChange::count());

        $male = $this->caravan('CC-SEL-04', 'M', 'TORITO');
        $c = $this->caravan('CC-SEL-05', 'H', 'TERNERO');
        $this->change([$c->id, $male->id], 'VAQUILLONA', 'MANAGEMENT_DECISION')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['caravan_ids.1'])
            ->assertJsonMissingValidationErrors(['caravan_ids.0']);

        $this->assertSame($this->cat['TERNERO'], (int) $c->fresh()->category_id);
    }

    public function test_a_bull_working_in_an_open_service_keeps_its_category(): void
    {
        $bull = $this->caravan('CC-TORO-02', 'M', 'TORITO');
        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'code' => 'SO-CAT-01',
            'status' => 'IN_SERVICE',
            'planned_start_date' => '2026-10-01',
        ]);
        \App\Models\ServiceOrderBatch::forOrder($order, (int) $order->batch_id);
        ServiceOrderMale::create(['service_order_id' => $order->id, 'male_caravan_id' => $bull->id, 'status' => 'ACTIVE']);

        $this->change([$bull->id], 'NOVILLO', 'MANAGEMENT_DECISION')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'SO-CAT-01'));

        // Torito -> toro stays possible: it keeps working as a bull.
        $this->change([$bull->id], 'TORO', 'MANAGEMENT_DECISION')->assertCreated();
    }

    public function test_dates_follow_the_history(): void
    {
        $calf = $this->caravan('CC-DATE-01', 'M', 'TERNERO');

        $this->change([$calf->id], 'TORITO', 'MANAGEMENT_DECISION', date: '2026-09-01')->assertCreated();
        $this->change([$calf->id], 'TORO', 'MANAGEMENT_DECISION', date: '2026-08-01')
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['caravan_ids.0'][0], 'posterior'));

        $this->change([$calf->id], 'TORO', 'MANAGEMENT_DECISION', date: now()->addDay()->toDateString())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['occurred_on']);
    }

    public function test_options_tell_which_cause_each_category_needs(): void
    {
        $steer = $this->caravan('CC-OPT-01', 'M', 'NOVILLO');

        $options = collect(
            $this->withHeader('X-Company-ID', (string) $this->company->id)
                ->getJson(self::URL . "{$steer->id}/category-options")
                ->assertOk()
                ->json('data.options')
        )->keyBy('code');

        $this->assertFalse($options->has('VACA'));
        $this->assertSame(['CORRECTION'], $options['TORITO']['allowed_as']);
        $this->assertTrue($options['TORITO']['requires_correction']);
        $this->assertSame(['CORRECTION'], $options['TERNERO']['allowed_as']);
        $this->assertTrue($options['NOVILLO']['is_current']);
        // Novillo -> novillito goes back in age.
        $this->assertSame(['CORRECTION'], $options['NOVILLITO']['allowed_as']);
    }

    public function test_history_shows_the_note_and_the_source(): void
    {
        $calf = $this->caravan('CC-HIST-01', 'M', 'TERNERO');
        $this->change([$calf->id], 'TORITO', 'MANAGEMENT_DECISION', notes: 'Elegido para reposición')->assertCreated();

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson(self::URL . "{$calf->id}/category-changes")
            ->assertOk()
            ->assertJsonPath('data.0.notes', 'Elegido para reposición')
            ->assertJsonPath('data.0.cause_label', 'Decisión de manejo')
            ->assertJsonPath('data.0.source_label', 'Manual');
    }

    public function test_the_ai_route_changes_one_caravan_with_the_same_rules(): void
    {
        $calf = $this->caravan('CC-AI-01', 'M', 'TERNERO');
        $steer = $this->caravan('CC-AI-02', 'M', 'NOVILLO');
        $body = ['category_id' => $this->cat['TORITO'], 'cause' => 'MANAGEMENT_DECISION', 'occurred_on' => '2026-10-01'];

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . "{$calf->id}/ai-category-change", $body)
            ->assertCreated()
            ->assertJsonPath('data.to_category_name', 'Torito');
        $this->assertSame('AI', CaravanCategoryChange::where('caravan_id', $calf->id)->value('source_type'));

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . "{$steer->id}/ai-category-change", $body)
            ->assertStatus(422);

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . "{$steer->id}/ai-category-change", [...$body, 'caravan_ids' => [$calf->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['caravan_ids']);
    }

    public function test_a_novillito_that_becomes_novillo_moves_to_novillos_in_the_same_step(): void
    {
        $steers = $this->typedBatch('Novillitos 2026', 'GROWING_STEERS');
        $adults = $this->typedBatch('Novillos 2026', 'GROWING_ADULT_STEERS');
        $animal = $this->caravan('CC-NOV-01', 'M', 'NOVILLITO');
        $animal->update(['batch_id' => $steers->id]);
        $this->castrate($animal, '2026-03-01');

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . 'category-changes', [
                'caravan_ids' => [$animal->id],
                'category_id' => $this->cat['NOVILLO'],
                'cause' => 'MANAGEMENT_DECISION',
                'occurred_on' => '2026-10-01',
                'target_batch_id' => $adults->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.0.moved', true)
            ->assertJsonPath('data.0.batch_name', 'Novillos 2026')
            ->assertJsonPath('data.0.fits_batch', true);

        $this->assertSame($adults->id, (int) $animal->fresh()->batch_id);
        $this->assertSame($this->cat['NOVILLO'], (int) $animal->fresh()->category_id);
    }

    public function test_a_change_inside_the_batch_is_kept_and_says_it_no_longer_fits(): void
    {
        $steers = $this->typedBatch('Novillitos 2026', 'GROWING_STEERS');
        $animal = $this->caravan('CC-NOV-02', 'M', 'NOVILLITO');
        $animal->update(['batch_id' => $steers->id]);
        $this->castrate($animal, '2026-03-01');

        $this->change([$animal->id], 'NOVILLO', 'MANAGEMENT_DECISION')
            ->assertCreated()
            ->assertJsonPath('data.0.moved', false)
            ->assertJsonPath('data.0.fits_batch', false);

        $this->assertSame($steers->id, (int) $animal->fresh()->batch_id);
    }

    public function test_the_target_batch_must_receive_the_new_category(): void
    {
        $steers = $this->typedBatch('Novillitos 2026', 'GROWING_STEERS');
        $heifers = $this->typedBatch('Vaquillonas 2026', 'GROWING_HEIFERS');
        $animal = $this->caravan('CC-NOV-03', 'M', 'NOVILLITO');
        $animal->update(['batch_id' => $steers->id]);
        $this->castrate($animal, '2026-03-01');

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . 'category-changes', [
                'caravan_ids' => [$animal->id],
                'category_id' => $this->cat['NOVILLO'],
                'cause' => 'MANAGEMENT_DECISION',
                'occurred_on' => '2026-10-01',
                'target_batch_id' => $heifers->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');

        // All or nothing: the category does not change either.
        $this->assertSame($this->cat['NOVILLITO'], (int) $animal->fresh()->category_id);
        $this->assertSame($steers->id, (int) $animal->fresh()->batch_id);
    }

    private function typedBatch(string $name, string $typeCode): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'batch_type_id' => \App\Models\BatchType::where('code', $typeCode)->value('id'),
            'is_active' => true,
        ]);
    }

    /** @param list<int> $ids */
    private function change(
        array $ids,
        string $code,
        string $cause,
        ?int $subcategoryId = null,
        ?string $notes = null,
        string $date = '2026-10-01'
    ): TestResponse {
        return $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson(self::URL . 'category-changes', [
                'caravan_ids' => $ids,
                'category_id' => $this->cat[$code],
                'subcategory_id' => $subcategoryId,
                'cause' => $cause,
                'occurred_on' => $date,
                'notes' => $notes,
            ]);
    }

    private function caravan(string $identification, string $sex, string $code): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => $identification,
            'sex' => $sex,
            'category_id' => $this->cat[$code],
            'teeth' => 0,
        ]);
    }

    private function castrate(Caravan $caravan, string $on): void
    {
        CaravanCastration::create([
            'company_id' => $this->company->id,
            'caravan_id' => $caravan->id,
            'castrated_on' => $on,
            'from_category_id' => $caravan->category_id,
        ]);
    }
}
