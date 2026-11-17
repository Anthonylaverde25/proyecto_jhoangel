<?php

declare(strict_types=1);

namespace Tests\Feature\Caravans;

use App\Core\Access\Permission;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\DiagnosisStatus;
use App\Core\Enums\ReproductiveAptitudeStatus;
use App\Core\Enums\SystemRole;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Breed;
use App\Models\BullHealthEvaluation;
use App\Models\Caravan;
use App\Models\CaravanBodyCondition;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\CaravanMovement;
use App\Models\CaravanWeight;
use App\Models\Color;
use App\Models\Company;
use App\Models\Pathogen;
use App\Models\User;
use App\Models\Veterinarian;
use App\Models\VeterinaryDiagnosis;
use App\Models\WeighingType;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

class CaravanDatasheetTest extends VeterinaryTestCase
{
    public function test_returns_complete_datasheet_for_own_female_caravan(): void
    {
        $this->company->update(['renspa' => '01.002.0.00345/00']);

        $vacaCategory = AnimalCategory::where('code', 'VACA')->firstOrFail();
        $vaquillonaCategory = AnimalCategory::where('code', 'VAQUILLONA')->firstOrFail();
        $terneraCategory = AnimalCategory::where('code', 'TERNERO')->firstOrFail();
        $breed = Breed::firstOrFail();
        $color = Color::first();

        $originBatch = $this->anyBatch();
        $targetBatch = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Lote Cría Norte',
            'is_active' => true,
        ]);

        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $originBatch->id,
            'breed_id' => $breed->id,
            'identification' => 'MADRE-001',
            'sex' => AnimalSex::FEMALE,
            'category_id' => $vacaCategory->id,
            'teeth' => 8,
            'renspa' => '01.002.0.00345/00',
        ]);

        $father = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $originBatch->id,
            'breed_id' => $breed->id,
            'identification' => 'PADRE-001',
            'sex' => AnimalSex::MALE,
            'teeth' => 6,
            'renspa' => '01.002.0.00345/00',
        ]);

        $cow = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $targetBatch->id,
            'breed_id' => $breed->id,
            'color_id' => $color?->id,
            'category_id' => $vacaCategory->id,
            'identification' => 'DS-COW-100',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 6,
            'entry_date' => '2025-06-10',
            'entry_weight' => 320.00,
            'renspa' => '01.002.0.00345/00',
        ]);

        CaravanLineage::create([
            'caravan_id' => $cow->id,
            'mother_id' => $mother->id,
            'father_id' => $father->id,
            'birth_date' => '2022-09-15',
            'is_nursing' => false,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $targetBatch->id,
            'breed_id' => $breed->id,
            'category_id' => $terneraCategory->id,
            'identification' => 'DS-CALF-101',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 0,
            'renspa' => '01.002.0.00345/00',
        ]);

        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'mother_id' => $cow->id,
            'father_id' => $father->id,
            'birth_date' => '2026-08-20',
            'is_nursing' => true,
        ]);

        $controlType = WeighingType::where('code', 'CONTROL')->firstOrFail();
        $entryType = WeighingType::where('code', 'ENTRY')->firstOrFail();

        CaravanWeight::create([
            'caravan_id' => $cow->id,
            'weighing_type_id' => $entryType->id,
            'weight' => 320.00,
            'current' => false,
            'weighing_date' => '2026-01-01',
            'method' => 'INDIVIDUAL',
            'shrunk_condition' => 'FULL_WEIGHT',
            'notes' => 'Ingreso',
        ]);

        CaravanWeight::create([
            'caravan_id' => $cow->id,
            'weighing_type_id' => $controlType->id,
            'weight' => 340.00,
            'current' => false,
            'weighing_date' => '2026-02-01',
            'method' => 'INDIVIDUAL',
            'shrunk_condition' => 'FULL_WEIGHT',
            'notes' => 'Primer control',
        ]);

        CaravanWeight::create([
            'caravan_id' => $cow->id,
            'weighing_type_id' => $controlType->id,
            'weight' => 370.00,
            'current' => true,
            'weighing_date' => '2026-03-03',
            'method' => 'INDIVIDUAL',
            'shrunk_condition' => 'SHRUNK_12H',
            'notes' => 'Segundo control',
        ]);

        // Closed successful gestation + active gestation
        $pastGestation = CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => '2025-11-10',
            'estimated_due_date' => '2026-08-20',
            'is_current' => false,
            'success' => true,
            'end_date' => '2026-08-20',
            'notes' => 'Parición normal',
        ]);
        $pastGestation->sires()->attach($father->id, ['is_confirmed' => true]);

        $activeGestation = CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => '2026-09-25',
            'estimated_due_date' => '2027-07-04',
            'is_current' => true,
            'gestation_months' => 2.0,
            'notes' => 'Tacto positivo',
        ]);
        $activeGestation->sires()->attach($father->id, ['is_confirmed' => false]);

        CaravanBodyCondition::create([
            'caravan_id' => $cow->id,
            'score' => 3.5,
            'current' => true,
            'assessed_at' => '2026-03-03',
            'source' => CaravanBodyCondition::SOURCE_MANUAL,
            'notes' => 'Buen estado corporal',
        ]);

        $vet = Veterinarian::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->first()
            ?? Veterinarian::create([
                'company_id' => $this->company->id,
                'name' => 'Dr. Gómez',
                'license_number' => 'MP-9999',
                'is_active' => true,
            ]);
        $pathogen = Pathogen::first() ?? Pathogen::create([
            'code' => 'CAMPYLOBACTER',
            'name' => 'Campylobacteriosis',
            'category' => 'VENEREAL',
            'is_disqualifying' => true,
        ]);

        VeterinaryDiagnosis::create([
            'company_id' => $this->company->id,
            'caravan_id' => $cow->id,
            'pathogen_id' => $pathogen->id,
            'veterinarian_id' => $vet->id,
            'diagnosis_date' => '2026-02-15',
            'status' => DiagnosisStatus::RESOLVED->value,
            'resolution_date' => '2026-03-01',
            'treatment_notes' => 'Tratamiento completo',
            'source_context' => 'ROUTINE',
        ]);

        CaravanMovement::create([
            'company_id' => $this->company->id,
            'caravan_id' => $cow->id,
            'from_batch_id' => $originBatch->id,
            'to_batch_id' => $targetBatch->id,
            'from_renspa' => '01.002.0.00001/00',
            'renspa' => '01.002.0.00345/00',
            'type' => 'TRANSFER',
            'movement_date' => '2026-01-15 10:00:00',
            'observations' => 'Paso a lote cría',
        ]);

        CaravanCategoryChange::create([
            'company_id' => $this->company->id,
            'caravan_id' => $cow->id,
            'from_category_id' => $vaquillonaCategory->id,
            'to_category_id' => $vacaCategory->id,
            'cause' => CategoryChangeCause::MANAGEMENT_DECISION->value,
            'occurred_on' => '2026-08-20',
            'source_type' => CategoryChangeSource::MANUAL->value,
            'notes' => 'Primer parto registrado',
        ]);

        $response = $this->apiAs('GET', "/caravans/{$cow->id}/datasheet")
            ->assertOk()
            ->assertJsonPath('data.company.id', $this->company->id)
            ->assertJsonPath('data.company.renspa', '01.002.0.00345/00')
            ->assertJsonPath('data.permissions.can_view_weights', true)
            ->assertJsonPath('data.permissions.can_view_health', true)
            ->assertJsonPath('data.permissions.can_view_breeding', true)
            ->assertJsonPath('data.animal.id', $cow->id)
            ->assertJsonPath('data.animal.identification', 'DS-COW-100')
            ->assertJsonPath('data.animal.entry_date', '2025-06-10')
            ->assertJsonPath('data.animal.batch_name', 'Lote Cría Norte')
            ->assertJsonPath('data.animal.castration', null)
            ->assertJsonPath('data.weights.allowed', true)
            ->assertJsonPath('data.weights.summary.total_weighings', 3)
            ->assertJsonPath('data.weights.summary.entry_weight', 320)
            ->assertJsonPath('data.weights.summary.current_weight', 370)
            ->assertJsonPath('data.weights.summary.total_gain_kg', 50)
            ->assertJsonPath('data.weights.summary.days_tracked', 61)
            ->assertJsonPath('data.weights.summary.adpv_kg_day', 1)
            ->assertJsonPath('data.weights.records.0.weight', 370)
            ->assertJsonPath('data.weights.records.0.diff_prev', 30)
            ->assertJsonPath('data.weights.records.1.diff_prev', 20)
            ->assertJsonPath('data.weights.records.2.diff_prev', null)
            ->assertJsonPath('data.reproduction.allowed', true)
            ->assertJsonPath('data.reproduction.active_gestation.service_start_date', '2026-09-25')
            ->assertJsonPath('data.reproduction.active_gestation.sires.0.identification', 'PADRE-001')
            ->assertJsonCount(2, 'data.reproduction.gestations_history')
            ->assertJsonPath('data.health.allowed', true)
            ->assertJsonPath('data.health.body_conditions.0.score', 3.5)
            ->assertJsonPath('data.health.diagnoses.0.veterinarian', $vet->name)
            ->assertJsonPath('data.lineage.birth_date', '2022-09-15')
            ->assertJsonPath('data.lineage.mother.identification', 'MADRE-001')
            ->assertJsonPath('data.lineage.father.identification', 'PADRE-001')
            ->assertJsonPath('data.lineage.offspring.0.identification', 'DS-CALF-101')
            ->assertJsonPath('data.traceability.movements.0.from_batch', $originBatch->name)
            ->assertJsonPath('data.traceability.movements.0.to_batch', 'Lote Cría Norte')
            ->assertJsonPath('data.traceability.category_changes.0.from_category', $vaquillonaCategory->name)
            ->assertJsonPath('data.traceability.category_changes.0.to_category', $vacaCategory->name);

        $this->assertNotEmpty($response->json('data.generated_at'));
    }

    public function test_returns_bull_evaluations_for_male_caravan(): void
    {
        $toroCategory = AnimalCategory::where('code', 'TORO')->firstOrFail();

        $bull = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->anyBatch()->id,
            'category_id' => $toroCategory->id,
            'identification' => 'DS-BULL-200',
            'sex' => AnimalSex::MALE,
            'teeth' => 6,
            'renspa' => 'NO_DEFINIDO',
        ]);

        BullHealthEvaluation::create([
            'company_id' => $this->company->id,
            'caravan_id' => $bull->id,
            'last_evaluation_date' => '2026-04-10',
            'scrotal_circumference_cm' => 36.5,
            'body_condition_score' => 3.5,
            'libido' => 'ALTA',
            'status' => ReproductiveAptitudeStatus::APT->value,
            'observations' => 'Apto para servicio',
        ]);

        $this->apiAs('GET', "/caravans/{$bull->id}/datasheet")
            ->assertOk()
            ->assertJsonPath('data.animal.castration.status', 'INTACT')
            ->assertJsonPath('data.reproduction.physiological_state', null)
            ->assertJsonPath('data.reproduction.bull_evaluations.0.result', 'APT')
            ->assertJsonPath('data.reproduction.bull_evaluations.0.scrotal_circumference', 36.5)
            ->assertJsonPath('data.reproduction.bull_evaluations.0.notes', 'Apto para servicio');
    }

    public function test_isolates_foreign_company_caravans_and_lineage(): void
    {
        $otherCompany = Company::create(['name' => 'Empresa Ajena', 'is_active' => true]);

        $foreignCaravan = Caravan::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'identification' => 'FOREIGN-999',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 4,
            'renspa' => 'NO_DEFINIDO',
        ]);

        CaravanWeight::create([
            'caravan_id' => $foreignCaravan->id,
            'weighing_type_id' => WeighingType::where('code', 'CONTROL')->firstOrFail()->id,
            'weight' => 410.00,
            'current' => true,
            'weighing_date' => '2026-03-01',
        ]);

        $this->apiAs('GET', "/caravans/{$foreignCaravan->id}/datasheet")
            ->assertNotFound();

        // Also ensure foreign offspring is never exposed under an own caravan's lineage.
        $ownCow = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'OWN-COW-500',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 6,
            'renspa' => 'NO_DEFINIDO',
        ]);

        CaravanLineage::create([
            'caravan_id' => $foreignCaravan->id,
            'mother_id' => $ownCow->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => false,
        ]);

        $this->apiAs('GET', "/caravans/{$ownCow->id}/datasheet")
            ->assertOk()
            ->assertJsonCount(0, 'data.lineage.offspring');
    }

    public function test_filters_sections_by_member_permissions(): void
    {
        $caravan = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'PERM-COW-300',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 4,
            'renspa' => 'NO_DEFINIDO',
        ]);

        CaravanWeight::create([
            'caravan_id' => $caravan->id,
            'weighing_type_id' => WeighingType::where('code', 'CONTROL')->firstOrFail()->id,
            'weight' => 350.00,
            'current' => true,
            'weighing_date' => '2026-04-01',
        ]);

        CaravanBodyCondition::create([
            'caravan_id' => $caravan->id,
            'score' => 3.0,
            'current' => true,
            'assessed_at' => '2026-04-01',
            'source' => CaravanBodyCondition::SOURCE_MANUAL,
        ]);

        // 1. FOREMAN has herd.animals.view, herd.weighings.view, breeding.*, but NO health.evaluations.view.
        $foreman = $this->createMember('foreman', SystemRole::FOREMAN);
        $this->apiAsUser($foreman, 'GET', "/caravans/{$caravan->id}/datasheet")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_view_weights', true)
            ->assertJsonPath('data.permissions.can_view_breeding', true)
            ->assertJsonPath('data.permissions.can_view_health', false)
            ->assertJsonPath('data.weights.allowed', true)
            ->assertJsonCount(1, 'data.weights.records')
            ->assertJsonPath('data.reproduction.allowed', true)
            ->assertJsonPath('data.health.allowed', false)
            ->assertJsonCount(0, 'data.health.body_conditions')
            ->assertJsonCount(0, 'data.health.diagnoses');

        // 2. VETERINARIAN without herd.animals.view is rejected with 403.
        $vet = $this->createMember('vet', SystemRole::VETERINARIAN);
        $this->apiAsUser($vet, 'GET', "/caravans/{$caravan->id}/datasheet")
            ->assertForbidden();

        // 3. Grant only herd.animals.view to the veterinarian: weights, health, breeding are masked.
        $companyUserId = DB::table('company_user')
            ->where('user_id', $vet->id)
            ->where('company_id', $this->company->id)
            ->value('id');
        $permissionId = DB::table('permissions')
            ->where('code', Permission::HERD_ANIMALS_VIEW)
            ->value('id');

        DB::table('company_user_permissions')->insert([
            'company_user_id' => $companyUserId,
            'permission_id' => $permissionId,
            'granted_by_user_id' => $this->user->id,
            'starts_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->apiAsUser($vet, 'GET', "/caravans/{$caravan->id}/datasheet")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_view_weights', false)
            ->assertJsonPath('data.permissions.can_view_health', false)
            ->assertJsonPath('data.permissions.can_view_breeding', false)
            ->assertJsonPath('data.weights.allowed', false)
            ->assertJsonPath('data.weights.summary', null)
            ->assertJsonCount(0, 'data.weights.records')
            ->assertJsonPath('data.reproduction.allowed', false)
            ->assertJsonCount(0, 'data.reproduction.gestations_history')
            ->assertJsonPath('data.health.allowed', false)
            ->assertJsonCount(0, 'data.health.body_conditions');
    }

    public function test_returns_not_found_for_unknown_caravan_and_requires_authentication(): void
    {
        $this->apiAs('GET', '/caravans/999999/datasheet')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson($this->url('/caravans/1/datasheet'))
            ->assertStatus(401);
    }

    private function createMember(string $prefix, SystemRole $role): User
    {
        $user = User::create([
            'name' => ucfirst($prefix).' Test',
            'email' => $prefix.'-'.uniqid().'@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($user, (int) $this->company->id, $role);

        return $user;
    }
}
