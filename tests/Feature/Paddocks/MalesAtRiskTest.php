<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\Batch;
use App\Models\Caravan;
use Illuminate\Support\Facades\DB;

/** Males not castrated that live with females, and the age of service each company defines. */
class MalesAtRiskTest extends PaddockTestCase
{
    public function test_a_calf_that_grew_beside_females_is_listed_by_age(): void
    {
        $recria = $this->batch('Recría', 'GROWING_MIXED', 'RECRIA');
        $this->animal('VAQ-1', $recria, 'VAQUILLONA');
        $this->male('M-11', $recria, 11);
        $this->male('M-9', $recria, 9);
        $this->male('M-5', $recria, 5);
        $this->animal('M-SINFECHA', $recria, 'TERNERO', 'M');
        $this->animal('NOV-1', $recria, 'NOVILLITO', 'M');
        $castrated = $this->male('M-CASTRADO', $recria, 11);
        $this->castrate($castrated);

        $rows = $this->rows();
        $this->assertSame(
            ['M-11' => 'CAN_SERVE', 'M-9' => 'SOON', 'M-SINFECHA' => 'AGE_UNKNOWN'],
            array_column($rows, 'status', 'identification')
        );
        $this->assertSame(11, $rows[0]['age_months']);
        $this->assertSame(1, $rows[0]['females']);
        $this->assertNull($rows[0]['paddock_id']);
        $this->assertNull($rows[2]['age_months']);
    }

    public function test_together_means_the_same_paddock(): void
    {
        $norte = $this->paddock('Norte');
        $sur = $this->paddock('Sur');
        $machos = $this->batch('Machos', 'GROWING_MIXED', 'RECRIA');
        $hembras = $this->batch('Hembras', 'GROWING_MIXED', 'RECRIA');
        $this->male('M-12', $machos, 12);
        $this->animal('VAQ-1', $hembras, 'VAQUILLONA');
        $this->enter($machos, $norte->id);
        $this->enter($hembras, $sur->id);
        $this->assertSame([], $this->rows());

        $this->enter($hembras, $norte->id);
        $rows = $this->rows("?paddock_id={$norte->id}");
        $this->assertSame(['M-12'], array_column($rows, 'identification'));
        $this->assertSame('Norte', $rows[0]['paddock_name']);
        $this->assertSame([['id' => $hembras->id, 'name' => 'Hembras', 'females' => 1]], $rows[0]['female_batches']);

        // By batch: the rows are its own males, even when the females are in another one.
        $this->assertCount(1, $this->rows("?batch_id={$machos->id}"));
        $this->assertSame([], $this->rows("?batch_id={$hembras->id}"));
        $this->assertSame([], $this->rows("?paddock_id={$sur->id}"));
    }

    public function test_a_male_alone_or_beside_pregnant_females_only_is_not_a_risk(): void
    {
        $batch = $this->batch('Recría', 'GROWING_MIXED', 'RECRIA');
        $this->male('M-12', $batch, 12);
        $cow = $this->animal('VACA-1', $batch);
        $this->assertCount(1, $this->rows());

        DB::table('caravan_gestations')->insert(['caravan_id' => $cow->id, 'start_date' => now()->subMonth()->toDateString(), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], $this->rows());
    }

    public function test_the_company_defines_the_age_and_it_moves_the_warning(): void
    {
        $batch = $this->batch('Recría', 'GROWING_MIXED', 'RECRIA');
        $this->animal('VAQ-1', $batch, 'VAQUILLONA');
        $this->male('M-7', $batch, 7);

        $this->api('GET', '/settings/male-service-age')->assertOk()->assertExactJson(['service_age_months' => 10, 'warning_months' => 1]);
        $this->assertSame([], $this->rows());

        $this->api('PUT', '/settings/male-service-age', ['service_age_months' => 8, 'warning_months' => 1])->assertOk();
        $this->assertSame(['SOON'], array_column($this->rows(), 'status'));

        $this->api('PUT', '/settings/male-service-age', ['service_age_months' => 7, 'warning_months' => 0])->assertOk();
        $this->assertSame(['CAN_SERVE'], array_column($this->rows(), 'status'));
    }

    public function test_ages_out_of_range_are_refused(): void
    {
        $this->api('PUT', '/settings/male-service-age', ['service_age_months' => 80, 'warning_months' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['service_age_months' => 'La edad va de 6 a 18 meses.']);
        $this->api('PUT', '/settings/male-service-age', ['service_age_months' => 10, 'warning_months' => 9])
            ->assertStatus(422)->assertJsonValidationErrors(['warning_months' => 'La anticipación va de 0 a 3 meses.']);
    }

    public function test_moving_a_grown_calf_beside_females_raises_the_crossing_at_the_companys_age(): void
    {
        $norte = $this->paddock('Norte');
        $vientres = $this->batch('Vientres');
        $this->animal('VACA-1', $vientres);
        $machos = $this->batch('Machos', 'GROWING_MIXED', 'RECRIA');
        $this->male('M-8', $machos, 8);
        $this->enter($vientres, $norte->id);
        $this->enter($machos, $norte->id);
        $this->assertSame(0, DB::table('service_order_incidents')->where('type', 'UNPLANNED_CROSSING')->count());

        $this->api('PUT', '/settings/male-service-age', ['service_age_months' => 8, 'warning_months' => 1])->assertOk();
        $this->enter($machos, $this->paddock('Sur')->id);
        $this->enter($machos, $norte->id);
        $this->assertSame(1, DB::table('service_order_incidents')->where('type', 'UNPLANNED_CROSSING')->count());
    }

    /**
     * The males of the test: the seeded herd has its own.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $query = ''): array
    {
        $rows = $this->api('GET', "/batches/males-at-risk{$query}")->assertOk()->json('data');

        return array_values(array_filter($rows, static fn (array $row): bool => str_starts_with($row['identification'], 'M-')));
    }

    private function enter(Batch $batch, int $paddockId): void
    {
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $paddockId, 'date' => now()->toDateString()])->assertOk();
    }

    private function male(string $tag, Batch $batch, int $months): Caravan
    {
        $male = $this->animal($tag, $batch, 'TERNERO', 'M');
        $mother = $this->animal("MADRE-{$tag}", $this->batch("Madres de {$tag}"));
        DB::table('caravan_lineage')->insert([
            'caravan_id' => $male->id,
            'mother_id' => $mother->id,
            'birth_date' => now()->subMonths($months)->subDay()->toDateString(),
            'is_nursing' => false,
            'nursing_ended_at' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $male;
    }

    private function castrate(Caravan $male): void
    {
        $this->api('POST', '/caravans/castrations', [
            'items' => [['caravan_id' => $male->id]],
            'castrated_on' => now()->toDateString(),
        ])->assertSuccessful();
    }
}
