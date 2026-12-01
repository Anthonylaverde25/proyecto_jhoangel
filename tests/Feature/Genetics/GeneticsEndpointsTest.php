<?php

declare(strict_types=1);

namespace Tests\Feature\Genetics;

use App\Core\Enums\AnimalSex;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Breed;
use App\Models\Caravan;
use App\Models\CaravanDeath;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\DeathCause;
use App\Models\ExitOrder;
use App\Models\ExitOrderAnimal;
use App\Models\Farm;
use App\Models\Partner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Insemination\InseminationTestCase;

class GeneticsEndpointsTest extends InseminationTestCase
{
    public function test_pedigree_descendants_kinship_inbreeding_and_mating_simulation_endpoints(): void
    {
        $angus = Breed::firstOrCreate(['name' => 'Angus']);
        $hereford = Breed::firstOrCreate(['name' => 'Hereford']);

        $founderBull = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'TR-GEN-OLD',
            'sex' => AnimalSex::MALE,
            'breed_id' => $angus->id,
            'batch_id' => $this->bullPaddock->id,
        ]);
        $founderCow1 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'V-GEN-001',
            'sex' => AnimalSex::FEMALE,
            'breed_id' => $hereford->id,
            'batch_id' => $this->rodeo->id,
        ]);
        $founderCow2 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'V-GEN-002',
            'sex' => AnimalSex::FEMALE,
            'breed_id' => $angus->id,
            'batch_id' => $this->rodeo->id,
        ]);

        // Half-siblings via TR-GEN-OLD
        $sireSon = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'TR-GEN-002',
            'sex' => AnimalSex::MALE,
            'breed_id' => $angus->id,
            'batch_id' => $this->bullPaddock->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $sireSon->id,
            'father_id' => $founderBull->id,
            'mother_id' => $founderCow1->id,
            'birth_date' => '2021-08-15',
            'is_nursing' => false,
            'sire_identification_method' => 'operational',
        ]);

        $damDaughter = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'V-GEN-118',
            'sex' => AnimalSex::FEMALE,
            'breed_id' => $angus->id,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $damDaughter->id,
            'father_id' => $founderBull->id,
            'mother_id' => $founderCow2->id,
            'birth_date' => '2021-09-10',
            'is_nursing' => false,
            'sire_identification_method' => 'operational',
        ]);

        // Calf born from half-siblings -> F = 12.5% HIGH
        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'VQ-GEN-0412',
            'sex' => AnimalSex::FEMALE,
            'breed_id' => $angus->id,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'father_id' => $sireSon->id,
            'mother_id' => $damDaughter->id,
            'birth_date' => '2024-09-30',
            'is_nursing' => false,
            'sire_identification_method' => 'operational',
        ]);

        // 1. GET /caravans/{id}/pedigree
        $pedigree = $this->apiAs('GET', "/caravans/{$calf->id}/pedigree?generations=3")->assertOk();
        $pedigree->assertJsonPath('animal.identification', 'VQ-GEN-0412')
            ->assertJsonPath('inbreeding.f', 12.5)
            ->assertJsonPath('inbreeding.risk', 'HIGH')
            ->assertJsonPath('inbreeding.common_ancestors.0.identification', 'TR-GEN-OLD')
            ->assertJsonPath('inbreeding.common_ancestors.0.contribution', 12.5)
            ->assertJsonPath('bloodline.sire_status', 'CONFIRMED_CARAVAN')
            ->assertJsonPath('bloodline.sire_identification_method', 'OPERATIONAL')
            ->assertJsonPath('bloodline.known_blood_pct', 100)
            ->assertJsonPath('bloodline.unknown_origin_pct', 0)
            ->assertJsonPath('completeness.max_depth_known', 2);

        // 2. GET /caravans/{id}/descendants
        $descendants = $this->apiAs('GET', "/caravans/{$founderBull->id}/descendants?generations=2")->assertOk();
        $descendants->assertJsonPath('animal.identification', 'TR-GEN-OLD')
            ->assertJsonPath('summary.total_descendants', 3)
            ->assertJsonPath('summary.children_total', 2)
            ->assertJsonPath('summary.grandchildren_total', 1)
            ->assertJsonPath('summary.children_in_herd', 2)
            ->assertJsonPath('summary.sons_in_herd', 1)
            ->assertJsonPath('summary.daughters_in_herd', 1);

        $grandchildRow = collect($descendants->json('descendants'))->firstWhere('id', $calf->id);
        $this->assertNotNull($grandchildRow);
        $this->assertSame(2, $grandchildRow['generation']);
        $this->assertSame(12.5, $grandchildRow['inbreeding']['f']);

        // 3. GET /genetics/kinship
        // phi(sireSon, calf) = 0.5 * (phi(sireSon, sireSon) + phi(sireSon, damDaughter)) = 0.5 * (0.5 + 0.125) = 31.25%
        $kinship = $this->apiAs('GET', "/genetics/kinship?a={$sireSon->id}&b={$calf->id}")->assertOk();
        $kinship->assertJsonPath('kinship', 31.25)
            ->assertJsonPath('has_sufficient_pedigree', true);
    }

    public function test_kinship_math_and_strict_null_semantics(): void
    {
        $founderBull = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'F-BULL',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        $founderCow = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'F-COW',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        $unrelatedCow = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'UNREL-COW',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        $daughter = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'DAU-01',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $daughter->id,
            'father_id' => $founderBull->id,
            'mother_id' => $founderCow->id,
            'birth_date' => '2023-05-01',
        ]);

        // Father x Daughter -> kinship = 25.0%, offspring_inbreeding = 25.0% CRITICAL
        $fd = $this->apiAs('GET', "/genetics/kinship?a={$founderBull->id}&b={$daughter->id}")->assertOk();
        $fd->assertJsonPath('kinship', 25)
            ->assertJsonPath('has_sufficient_pedigree', true)
            ->assertJsonPath('relationship_label', 'Padre e hija')
            ->assertJsonPath('offspring_inbreeding.f', 25)
            ->assertJsonPath('offspring_inbreeding.risk', 'CRITICAL');

        // Unrelated founder (G1=0) vs daughter (G1=2), phi=0 -> kinship = null, has_sufficient_pedigree = false
        $insufficient = $this->apiAs('GET', "/genetics/kinship?a={$founderBull->id}&b={$unrelatedCow->id}")->assertOk();
        $insufficient->assertJsonPath('has_sufficient_pedigree', false)
            ->assertJsonPath('kinship', null)
            ->assertJsonPath('offspring_inbreeding.f', null)
            ->assertJsonPath('offspring_inbreeding.risk', 'UNKNOWN');

        // Same animal
        $self = $this->apiAs('GET', "/genetics/kinship?a={$daughter->id}&b={$daughter->id}")->assertOk();
        $self->assertJsonPath('kinship', 50)
            ->assertJsonPath('has_sufficient_pedigree', true)
            ->assertJsonPath('offspring_inbreeding', null);
    }

    public function test_pending_paternity_untagged_calves_and_vital_status_precedence(): void
    {
        $bull1 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'TORO-P1',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        $bull2 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'TORO-P2',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        $grandDam = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'ABUELA-1',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        $dam = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MADRE-99',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $dam->id,
            'father_id' => $bull1->id,
            'mother_id' => $grandDam->id,
            'birth_date' => '2021-01-01',
        ]);

        $gestation = CaravanGestation::create([
            'caravan_id' => $dam->id,
            'start_date' => '2025-01-01',
            'estimated_due_date' => '2025-10-10',
            'is_current' => false,
            'success' => true,
            'end_date' => '2025-10-08',
        ]);
        DB::table('gestation_sires')->insert([
            ['gestation_id' => $gestation->id, 'sire_id' => $bull1->id, 'is_confirmed' => false, 'created_at' => now(), 'updated_at' => now()],
            ['gestation_id' => $gestation->id, 'sire_id' => $bull2->id, 'is_confirmed' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Untagged calf with pending paternity (bull1 -> 25%, bull2 -> UNKNOWN because bull2 G1=0)
        $untaggedCalf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => null,
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $untaggedCalf->id,
            'father_id' => null,
            'mother_id' => $dam->id,
            'gestation_id' => $gestation->id,
            'birth_date' => '2025-10-08',
            'is_nursing' => true,
        ]);

        // Confirmed dead calf, exited calf, external farm calf, and calf with provider_id (must stay IN_HERD!)
        $deadBatch = Batch::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Muertos Test'],
            ['batch_type_id' => BatchType::where('code', 'INTERNAL_DEATH')->value('id')]
        );
        $deadCause = DeathCause::firstOrCreate(['code' => 'TEST_CAUSE'], ['name' => 'Causa Test']);
        $deadCalf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MUERTO-1',
            'sex' => AnimalSex::MALE,
            'batch_id' => $deadBatch->id,
        ]);
        CaravanLineage::create(['caravan_id' => $deadCalf->id, 'father_id' => $bull1->id, 'mother_id' => $grandDam->id, 'birth_date' => '2024-01-01']);
        CaravanDeath::create([
            'company_id' => $this->company->id,
            'caravan_id' => $deadCalf->id,
            'death_date' => '2024-02-01',
            'death_cause_id' => $deadCause->id,
            'death_batch_id' => $deadBatch->id,
        ]);

        $provider = Partner::create(['company_id' => $this->company->id, 'name' => 'Proveedor Campo', 'cuit' => '20-11111111-1']);
        $externalFarm = Farm::create(['company_id' => $this->company->id, 'name' => 'Campo Externo', 'provider_id' => $provider->id]);
        $externalBatch = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Externo', 'farm_id' => $externalFarm->id]);
        $extCalf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'EXT-1',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $externalBatch->id,
        ]);
        CaravanLineage::create(['caravan_id' => $extCalf->id, 'father_id' => $bull1->id, 'mother_id' => $grandDam->id, 'birth_date' => '2024-03-01']);

        $boughtInHerd = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'COMPRA-PROPIA',
            'sex' => AnimalSex::FEMALE,
            'provider_id' => $provider->id, // provider_id alone MUST NOT mark as EXTERNAL!
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create(['caravan_id' => $boughtInHerd->id, 'father_id' => $bull1->id, 'mother_id' => $grandDam->id, 'birth_date' => '2024-04-01']);

        $exitBatch = Batch::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Egresos Test'],
            ['batch_type_id' => BatchType::where('code', 'INTERNAL_EXIT')->value('id')]
        );
        $buyer = Partner::create(['company_id' => $this->company->id, 'name' => 'Comprador', 'cuit' => '20-22222222-2']);
        $exitOrder = ExitOrder::create([
            'company_id' => $this->company->id,
            'code' => 'EG-20260101-0001',
            'kind' => 'REGISTERED',
            'reason' => 'SALE',
            'status' => 'EXECUTED',
            'buyer_partner_id' => $buyer->id,
            'exit_date' => '2025-01-01',
            'planned_head_count' => 1,
        ]);
        $exitedCalf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'VENDIDO-1',
            'sex' => AnimalSex::MALE,
            'batch_id' => $exitBatch->id,
        ]);
        CaravanLineage::create(['caravan_id' => $exitedCalf->id, 'father_id' => $bull1->id, 'mother_id' => $grandDam->id, 'birth_date' => '2024-05-01']);
        ExitOrderAnimal::create([
            'company_id' => $this->company->id,
            'exit_order_id' => $exitOrder->id,
            'caravan_id' => $exitedCalf->id,
            'status' => 'EXITED',
            'exited_at' => '2025-01-01 10:00:00',
        ]);

        // Pending paternity on untagged calf
        $ped = $this->apiAs('GET', "/caravans/{$untaggedCalf->id}/pedigree")->assertOk();
        $ped->assertJsonPath('animal.identification', null)
            ->assertJsonPath('animal.is_tagged', false)
            ->assertJsonPath('animal.label', 'Cría de MADRE-99 ♀')
            ->assertJsonPath('inbreeding.f', null)
            ->assertJsonPath('inbreeding.risk', 'PENDING_PATERNITY')
            ->assertJsonPath('pending_paternity.gestation_id', $gestation->id)
            ->assertJsonPath('pending_paternity.f_min', 25)
            ->assertJsonPath('pending_paternity.f_max', 25);

        // Descendants of bull1: 5 confirmed children (dam, dead, ext, bought, exited) + 1 pending candidate (untaggedCalf)
        $desc = $this->apiAs('GET', "/caravans/{$bull1->id}/descendants")->assertOk();
        $desc->assertJsonPath('summary.children_total', 5)
            ->assertJsonPath('summary.children_in_herd', 2)
            ->assertJsonPath('summary.children_dead', 1)
            ->assertJsonPath('summary.children_exited', 1)
            ->assertJsonPath('summary.children_external', 1)
            ->assertJsonPath('summary.pending_paternity_as_candidate_count', 1);
    }

    public function test_company_isolation_hides_cross_company_parents_without_leak(): void
    {
        $otherCompany = Company::create(['name' => 'Empresa Ajena', 'cuit' => '30-79999999-1']);
        $foreignBull = Caravan::create([
            'company_id' => $otherCompany->id,
            'identification' => 'AJENO-SECRET-999',
            'sex' => AnimalSex::MALE,
        ]);
        $ownCow = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'PROPIA-10',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CRIA-MIX-1',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'father_id' => $foreignBull->id,
            'mother_id' => $ownCow->id,
            'birth_date' => '2025-02-01',
        ]);

        // Cross-company parent must not leak and must flag has_cross_company_parent = true
        $res = $this->apiAs('GET', "/caravans/{$calf->id}/pedigree")->assertOk();
        $res->assertJsonPath('bloodline.has_cross_company_parent', true)
            ->assertJsonPath('inbreeding.risk', 'UNKNOWN')
            ->assertJsonPath('inbreeding.f', null);
        $this->assertStringNotContainsString('AJENO-SECRET-999', $res->getContent());

        // Direct query on another company's animal returns 404
        $this->apiAs('GET', "/caravans/{$foreignBull->id}/pedigree")->assertStatus(404);
        $this->apiAs('GET', "/caravans/{$foreignBull->id}/descendants")->assertStatus(404);
    }

    public function test_inbreeding_list_mating_simulation_summary_exact_match_and_mcp_read_token(): void
    {
        $bull = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => '12',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        Caravan::create(['company_id' => $this->company->id, 'identification' => '012', 'sex' => AnimalSex::FEMALE, 'batch_id' => $this->rodeo->id]);
        Caravan::create(['company_id' => $this->company->id, 'identification' => '1012', 'sex' => AnimalSex::FEMALE, 'batch_id' => $this->rodeo->id]);
        $dam = Caravan::create(['company_id' => $this->company->id, 'identification' => '120', 'sex' => AnimalSex::FEMALE, 'batch_id' => $this->rodeo->id]);

        $daughter = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'HIJA-12',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $daughter->id,
            'father_id' => $bull->id,
            'mother_id' => $dam->id,
            'birth_date' => '2024-01-01',
        ]);

        // Exact-match priority in GET /api/caravans/summary?search=12
        $summary = $this->apiAs('GET', '/caravans/summary?search=12&scope=all')->assertOk();
        $this->assertSame('12', $summary->json('data.0.identification'));

        // GET /api/genetics/inbreeding & GET /api/genetics/mating-simulation with MCP read token
        $token = (string) $this->apiAs('POST', '/mcp/connections', ['name' => 'Claude Genetics', 'ttl_days' => 30])
            ->assertCreated()->json('meta.plain_text_token');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $headers = ['Authorization' => 'Bearer ' . $token, 'X-Company-ID' => (string) $this->company->id];

        $this->withHeaders($headers)
            ->getJson($this->url("/caravans/{$daughter->id}/pedigree"))
            ->assertOk()
            ->assertJsonPath('inbreeding.risk', 'NONE');

        $this->withHeaders($headers)
            ->getJson($this->url("/caravans/{$bull->id}/descendants"))
            ->assertOk()
            ->assertJsonPath('summary.children_total', 1);

        $this->withHeaders($headers)
            ->getJson($this->url("/genetics/kinship?a={$bull->id}&b={$daughter->id}"))
            ->assertOk()
            ->assertJsonPath('kinship', 25);

        $inbreeding = $this->withHeaders($headers)
            ->getJson($this->url('/genetics/inbreeding?in_herd_only=1'))
            ->assertOk();
        $inbreeding->assertJsonStructure([
            'data' => [['id', 'identification', 'label', 'sex', 'category', 'status', 'batch_id', 'batch', 'father', 'mother', 'f', 'risk', 'risk_label', 'completeness_index_5g']],
            'summary' => ['total', 'by_risk'],
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

        $sim = $this->withHeaders($headers)
            ->getJson($this->url("/genetics/mating-simulation?bull_ids[]={$bull->id}&female_ids[]={$daughter->id}&female_ids[]={$dam->id}"))
            ->assertOk();
        $sim->assertJsonPath('summary.pairs', 2)
            ->assertJsonPath('summary.critical', 1)
            ->assertJsonPath('risky_pairs.0.female_id', $daughter->id)
            ->assertJsonPath('risky_pairs.0.f', 25);
    }

    public function test_sire_check_rejects_descendant_as_father_without_birth_dates(): void
    {
        $founder = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'FOUNDER-NO-DATE',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MOM-NO-DATE',
            'sex' => AnimalSex::FEMALE,
            'batch_id' => $this->rodeo->id,
        ]);
        $son = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'SON-DESC',
            'sex' => AnimalSex::MALE,
            'batch_id' => $this->bullPaddock->id,
        ]);
        CaravanLineage::create([
            'caravan_id' => $son->id,
            'father_id' => $founder->id,
            'mother_id' => $mother->id,
            'birth_date' => '2020-01-01',
        ]);

        $sireCheck = $this->app->make(\App\Application\Services\Paternity\SireCheck::class);
        $result = $sireCheck->check($son->id, '2018-01-01', $founder->id, $this->company->id);
        $this->assertNotNull($result['refusal']);
        $this->assertStringContainsString('Ciclo', $result['refusal']);
    }
}
