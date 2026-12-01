<?php

declare(strict_types=1);

namespace Tests\Feature\Genetics;

use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanLineage;
use App\Models\SemenSire;
use App\Models\ServiceOrder;
use Database\Seeders\ActivitySeeder;
use Database\Seeders\AnimalCategorySeeder;
use Database\Seeders\BatchTypeSeeder;
use Database\Seeders\BreedSeeder;
use Database\Seeders\GeneticTraceabilityTestSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Insemination\InseminationTestCase;

/**
 * Verifies GeneticTraceabilityTestSeeder: idempotency, 0-3 generations, natural + AI + SG1 own-bull
 * semen, mixed pending paternity, untagged calves, vital statuses, and all 7 InbreedingRisk tiers.
 */
class GeneticTraceabilityTestSeederTest extends InseminationTestCase
{
    public function test_seeder_is_idempotent_and_populates_all_genetic_scenarios(): void
    {
        $this->seed([
            BreedSeeder::class,
            AnimalCategorySeeder::class,
            ActivitySeeder::class,
            BatchTypeSeeder::class,
        ]);

        // Run twice to guarantee strict idempotency.
        $this->seed(GeneticTraceabilityTestSeeder::class);
        $this->seed(GeneticTraceabilityTestSeeder::class);

        $batch = Batch::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('name', GeneticTraceabilityTestSeeder::BATCH_NAME)
            ->firstOrFail();

        // 28 IN_HERD animals inside the main batch (27 tagged + 1 untagged nursing calf); 2 in terminal batches (DEAD, EXITED).
        $this->assertSame(
            28,
            Caravan::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('batch_id', $batch->id)
                ->count()
        );

        $this->assertSame(
            1,
            Caravan::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('batch_id', $batch->id)
                ->whereNull('identification')
                ->count()
        );

        $this->assertSame(
            1,
            SemenSire::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('registry_code', 'HBA-GEN-9001')
                ->count()
        );

        $this->assertSame(
            1,
            ServiceOrder::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('code', 'SRV-GEN-IA-REP-01')
                ->count()
        );

        $idOf = fn (string $tag): int => (int) Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->value('id');

        $untaggedId = (int) Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('batch_id', $batch->id)
            ->whereNull('identification')
            ->value('id');

        // 1. Check /api/genetics/inbreeding covers all 7 InbreedingRisk values inside the seeded batch.
        $list = $this->apiAs('GET', "/genetics/inbreeding?batch_id={$batch->id}&per_page=50")->assertOk();
        $list->assertJsonPath('summary.total', 28);
        $byRisk = $list->json('summary.by_risk');
        foreach (['UNKNOWN', 'PENDING_PATERNITY', 'NONE', 'VERY_LOW', 'MODERATE', 'HIGH', 'CRITICAL'] as $risk) {
            $this->assertGreaterThan(0, $byRisk[$risk] ?? 0, "Expected at least 1 animal with risk {$risk}");
        }

        // 2. Generation 2 & 3 exact inbreeding coefficients & bloodline checks via /pedigree.
        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-EXOGAMIA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 0)
            ->assertJsonPath('inbreeding.risk', 'NONE')
            ->assertJsonPath('bloodline.known_blood_pct', 100)
            ->assertJsonPath('completeness.max_depth_known', 2);

        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-PADRE-HIJA-CRITICA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 25)
            ->assertJsonPath('inbreeding.risk', 'CRITICAL')
            ->assertJsonPath('ancestors.0.status', 'DEAD')
            ->assertJsonPath('bloodline.paternal_line.founder_label', 'GEN-T0-PATRIARCA');

        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-HERMANOS-CRITICA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 25)
            ->assertJsonPath('inbreeding.risk', 'CRITICAL');

        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-IA-SEMEN-ALTA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 12.5)
            ->assertJsonPath('inbreeding.risk', 'HIGH')
            ->assertJsonPath('inbreeding.common_ancestors.0.node_type', 'SEMEN_SIRE');

        // Own-bull semen AI (SG1): resolves father to GEN-T1-PROPIO caravan node -> 12.5% HIGH.
        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-IA-TORO-PROPIO')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 12.5)
            ->assertJsonPath('inbreeding.risk', 'HIGH')
            ->assertJsonPath('ancestors.0.identification', 'GEN-T1-PROPIO')
            ->assertJsonPath('bloodline.paternal_line.path.0', 'GEN-T1-PROPIO');

        // Mother only -> UNKNOWN (50% known blood, never 0% Optimal).
        $this->apiAs('GET', "/caravans/{$idOf('GEN-V2-SOLO-MADRE')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', null)
            ->assertJsonPath('inbreeding.risk', 'UNKNOWN')
            ->assertJsonPath('bloodline.known_blood_pct', 50)
            ->assertJsonPath('bloodline.unknown_origin_pct', 50);

        // Untagged calf -> is_tagged = false, label "Cría de GEN-V1-MEDIA ♀", 12.5% HIGH.
        $this->apiAs('GET', "/caravans/{$untaggedId}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('animal.identification', null)
            ->assertJsonPath('animal.is_tagged', false)
            ->assertJsonPath('animal.label', 'Cría de GEN-V1-MEDIA ♀')
            ->assertJsonPath('inbreeding.f', 12.5)
            ->assertJsonPath('inbreeding.risk', 'HIGH');

        // Generation 3 cases: 6.25% MODERATE, 3.125% VERY_LOW, 37.5% CRITICAL, 0% AI depth=3, PENDING_PATERNITY [6.25, 25].
        $this->apiAs('GET', "/caravans/{$idOf('GEN-C3-PRIMOS-MODERADA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 6.25)
            ->assertJsonPath('inbreeding.risk', 'MODERATE')
            ->assertJsonPath('completeness.max_depth_known', 3);

        $this->apiAs('GET', "/caravans/{$idOf('GEN-C3-MUY-BAJA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 3.125)
            ->assertJsonPath('inbreeding.risk', 'VERY_LOW')
            ->assertJsonPath('completeness.max_depth_known', 3);

        $this->apiAs('GET', "/caravans/{$idOf('GEN-C3-ACUMULADA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 37.5)
            ->assertJsonPath('inbreeding.risk', 'CRITICAL')
            ->assertJsonPath('completeness.max_depth_known', 3);

        $this->apiAs('GET', "/caravans/{$idOf('GEN-C3-IA-EXOGAMIA')}/pedigree?generations=3")
            ->assertOk()
            ->assertJsonPath('inbreeding.f', 0)
            ->assertJsonPath('inbreeding.risk', 'NONE')
            ->assertJsonPath('bloodline.sire_status', 'CONFIRMED_SEMEN_SIRE')
            ->assertJsonPath('completeness.max_depth_known', 3);

        $pending = $this->apiAs('GET', "/caravans/{$idOf('GEN-C3-PENDIENTE-REP')}/pedigree?generations=3")->assertOk();
        $pending->assertJsonPath('inbreeding.f', null)
            ->assertJsonPath('inbreeding.risk', 'PENDING_PATERNITY')
            ->assertJsonPath('pending_paternity.f_min', 6.25)
            ->assertJsonPath('pending_paternity.f_max', 25);
        $this->assertCount(3, $pending->json('pending_paternity.candidates'));

        // 3. Descendants across 3 generations + untagged child + pending candidate count.
        $patriarcaDesc = $this->apiAs('GET', "/caravans/{$idOf('GEN-T0-PATRIARCA')}/descendants?generations=3")->assertOk();
        $this->assertSame('DEAD', $patriarcaDesc->json('animal.status'));
        $this->assertGreaterThanOrEqual(3, $patriarcaDesc->json('summary.children_total'));
        $this->assertGreaterThan(0, $patriarcaDesc->json('summary.grandchildren_total'));
        $this->assertGreaterThan(0, $patriarcaDesc->json('summary.by_generation.3') ?? 0);

        $propioDesc = $this->apiAs('GET', "/caravans/{$idOf('GEN-T1-PROPIO')}/descendants?generations=2")->assertOk();
        $propioDesc->assertJsonPath('summary.untagged_children', 1)
            ->assertJsonPath('summary.pending_paternity_as_candidate_count', 1);

        // 4. Kinship pairs (outcross NONE vs founder UNKNOWN).
        $this->apiAs('GET', "/genetics/kinship?a={$idOf('GEN-T1-EXOGAMO')}&b={$idOf('GEN-V1-HERMANA')}")
            ->assertOk()
            ->assertJsonPath('has_sufficient_pedigree', true)
            ->assertJsonPath('kinship', 0)
            ->assertJsonPath('offspring_inbreeding.risk', 'NONE');

        $this->apiAs('GET', "/genetics/kinship?a={$idOf('GEN-T0-EXTERNO')}&b={$idOf('GEN-V0-NUEVA')}")
            ->assertOk()
            ->assertJsonPath('has_sufficient_pedigree', false)
            ->assertJsonPath('kinship', null)
            ->assertJsonPath('offspring_inbreeding.risk', 'UNKNOWN');

        // 5. Mating simulation on the seeded batch comparing GEN-T1-PROPIO (inbred crosses) vs GEN-T1-EXOGAMO (outcross).
        $sim = $this->apiAs(
            'GET',
            "/genetics/mating-simulation?bull_ids[]={$idOf('GEN-T1-PROPIO')}&bull_ids[]={$idOf('GEN-T1-EXOGAMO')}&batch_id={$batch->id}"
        )->assertOk();
        $this->assertGreaterThan(0, $sim->json('summary.critical'));
        $this->assertGreaterThan(0, $sim->json('summary.high'));
        $this->assertGreaterThan(0, $sim->json('summary.none'));

        // Verify lineage table uses semen_sire_id for SG1 own bull without duplicate rows.
        $sg1Lineage = CaravanLineage::where('caravan_id', $idOf('GEN-V2-IA-TORO-PROPIO'))->firstOrFail();
        $this->assertNull($sg1Lineage->father_id);
        $this->assertNotNull($sg1Lineage->semen_sire_id);
    }
}
