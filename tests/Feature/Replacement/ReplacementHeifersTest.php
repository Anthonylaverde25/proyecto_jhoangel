<?php

declare(strict_types=1);

namespace Tests\Feature\Replacement;

use App\Core\Enums\WeighingTypeCode;
use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanLineage;
use App\Models\CaravanWeight;
use App\Models\Company;
use App\Models\Farm;
use App\Models\WeighingType;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;
use Tests\Support\TestPartner;

/**
 * GET /replacement/heifers: one flat row per replacement heifer of the own herd (plus heifers
 * with no destination declared yet), with generation, origin, genealogy, batch and whether the
 * batch receives it, and its current weight.
 */
class ReplacementHeifersTest extends VeterinaryTestCase
{
    private Batch $replacementBatch;
    private Batch $commercialBatch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->replacementBatch = $this->batch('Vientres de Reposición REP', 'RECRIA', 'GROWING_REPLACEMENT_FEMALES');
        $this->commercialBatch = $this->batch('Recría Vaquillonas REP', 'RECRIA', 'GROWING_HEIFERS');
    }

    public function test_a_heifer_born_here_is_a_row_with_generation_genealogy_and_weight(): void
    {
        $mother = $this->caravan('REP-M1', 'H', 'VACA');
        $sire = $this->caravan('REP-T1', 'M', 'TORO');
        $heifer = $this->heifer('REP-1', $this->replacementBatch);
        $birth = now()->subMonths(14)->toDateString();
        CaravanLineage::create([
            'caravan_id' => $heifer->id, 'mother_id' => $mother->id, 'father_id' => $sire->id,
            'birth_date' => $birth, 'is_nursing' => false,
        ]);
        $this->weigh($heifer, 280.5, now()->subDays(3)->toDateString());

        $rows = $this->ownRows();
        $this->assertCount(1, $rows);
        $row = $rows[0];

        $this->assertSame($heifer->id, $row['caravan_id']);
        $this->assertSame('REP-1', $row['label']);
        $this->assertSame('REPLACEMENT', $row['destination']);
        $this->assertSame($birth, $row['birth_date']);
        $this->assertSame((int) substr($birth, 0, 4), $row['generation']);
        $this->assertSame(14, $row['age_months']);
        $this->assertSame('BORN', $row['origin']);
        $this->assertSame(['id' => $mother->id, 'label' => 'REP-M1'], $row['mother']);
        $this->assertSame(['id' => $sire->id, 'label' => 'REP-T1'], $row['sire']);
        $this->assertSame($this->replacementBatch->id, $row['batch']['id']);
        $this->assertSame('GROWING_REPLACEMENT_FEMALES', $row['batch_type']['code']);
        $this->assertTrue($row['in_replacement_batch']);
        $this->assertTrue($row['batch_fits_category']);
        $this->assertSame('Recría', $row['activity']['name']);
        $this->assertTrue($row['breeding_eligible']);
        $this->assertEqualsWithDelta(280.5, $row['weight_kg'], 0.001);
        $this->assertFalse($row['weight_is_batch_average']);
        $this->assertArrayNotHasKey('category_id', $row);
    }

    public function test_a_replacement_heifer_in_a_commercial_batch_does_not_fit(): void
    {
        $this->heifer('REP-2', $this->commercialBatch);

        $row = $this->ownRows()[0];

        $this->assertFalse($row['in_replacement_batch']);
        $this->assertFalse($row['batch_fits_category']);
    }

    public function test_undeclared_heifers_come_marked_and_slaughter_heifers_males_and_cows_stay_out(): void
    {
        $undeclared = $this->caravan('REP-3', 'H', 'VAQUILLONA', null, $this->commercialBatch);
        $this->caravan('REP-4', 'H', 'VAQUILLONA', 'DESCARTE_FAENA', $this->commercialBatch);
        $this->caravan('REP-5', 'H', 'VACA', null, $this->replacementBatch);
        $this->caravan('REP-6', 'M', 'TORITO', null, $this->replacementBatch);

        $rows = $this->ownRows();
        $this->assertCount(1, $rows);

        $this->assertSame($undeclared->id, $rows[0]['caravan_id']);
        $this->assertSame('UNDECLARED', $rows[0]['destination']);
        $this->assertTrue($rows[0]['batch_fits_category']);
        $this->assertNull($rows[0]['origin']);
        $this->assertNull($rows[0]['generation']);
        $this->assertNull($rows[0]['weight_kg']);
    }

    public function test_heifers_dead_sold_or_on_a_third_party_field_are_not_herd(): void
    {
        $this->heifer('REP-7', $this->batch('Lote de Bajas REP', null, 'INTERNAL_DEATH'));
        $this->heifer('REP-8', $this->batch('Lote de Egresos REP', null, 'INTERNAL_EXIT'));

        $provider = TestPartner::create(['company_id' => $this->company->id, 'name' => 'Campo Ajeno', 'cuit' => '30-71555555-1', 'is_active' => true]);
        $farm = Farm::create(['company_id' => $this->company->id, 'name' => 'Campo Ajeno', 'renspa' => '22.22.2.22222/22', 'provider_id' => $provider->id, 'is_active' => true]);
        $this->heifer('REP-9', Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Externo REP', 'farm_id' => $farm->id, 'is_active' => true]));

        $this->assertSame([], $this->ownRows());
    }

    public function test_a_purchased_heifer_and_a_batch_average_weight_are_flagged(): void
    {
        $provider = TestPartner::create(['company_id' => $this->company->id, 'name' => 'Cabaña Vendedora', 'cuit' => '30-71555556-0', 'is_active' => true]);
        $heifer = $this->heifer('REP-10', $this->replacementBatch);
        $heifer->update(['provider_id' => $provider->id]);
        $this->weigh($heifer, 300, now()->toDateString(), WeighingTypeCode::BATCH_AVERAGE);

        $row = $this->ownRows()[0];

        $this->assertSame('PURCHASED', $row['origin']);
        $this->assertTrue($row['weight_is_batch_average']);
    }

    public function test_filters_by_batch_and_another_company_sees_nothing(): void
    {
        $inReplacement = $this->heifer('REP-11', $this->replacementBatch);
        $this->heifer('REP-12', $this->commercialBatch);

        $this->heifers(['batch_id' => $this->replacementBatch->id])
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.caravan_id', $inReplacement->id);

        $other = Company::create(['name' => 'Otra Empresa REP', 'cuit' => '30-71888886-3']);
        $this->linkUserToCompany($this->user, $other->id);

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $other->id)
            ->getJson($this->url('/replacement/heifers'))
            ->assertOk()
            ->assertJsonCount(0);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The rows of the heifers this test created: the base seed brings heifers of its own.
     *
     * @return list<array<string, mixed>>
     */
    private function ownRows(): array
    {
        return array_values(array_filter(
            $this->heifers()->assertOk()->json(),
            fn (array $row) => str_starts_with((string) $row['label'], 'REP-')
        ));
    }

    /** @param array<string, string|int> $query */
    private function heifers(array $query = []): TestResponse
    {
        return $this->apiAs('GET', '/replacement/heifers' . ($query !== [] ? '?' . http_build_query($query) : ''));
    }

    private function heifer(string $tag, Batch $batch): Caravan
    {
        return $this->caravan($tag, 'H', 'VAQUILLONA', 'REPOSICION', $batch);
    }

    private function caravan(string $tag, string $sex, string $category, ?string $subcategory = null, ?Batch $batch = null): Caravan
    {
        $categoryId = (int) AnimalCategory::where('code', $category)->value('id');

        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch?->id,
            'identification' => $tag,
            'sex' => $sex,
            'category_id' => $categoryId,
            'subcategory_id' => $subcategory !== null
                ? (int) AnimalSubcategory::where('category_id', $categoryId)->where('code', $subcategory)->value('id')
                : null,
        ]);
    }

    private function weigh(Caravan $caravan, float $kg, string $date, WeighingTypeCode $type = WeighingTypeCode::CONTROL): void
    {
        CaravanWeight::create([
            'weighing_type_id' => WeighingType::idOf($type),
            'caravan_id' => $caravan->id,
            'weight' => $kg,
            'current' => true,
            'weighing_date' => $date,
        ]);
    }

    private function batch(string $name, ?string $activity, string $type): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'activity_id' => $activity !== null ? (int) Activity::withoutGlobalScopes()->where('code', $activity)->value('id') : null,
            'batch_type_id' => (int) BatchType::withoutGlobalScopes()->where('code', $type)->value('id'),
            'is_confined' => false,
            'is_active' => true,
        ]);
    }
}
