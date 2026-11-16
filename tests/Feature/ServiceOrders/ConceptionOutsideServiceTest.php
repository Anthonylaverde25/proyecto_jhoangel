<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\ServiceOrderIncident;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * R1 (ciclo de cría): the months declared at a tacto imply a conception day (tacto minus months)
 * that must fall inside the female's service, give or take 15 days. Outside it the tacto is
 * recorded anyway, with an open incident, a warning on the row and no confirmed sire.
 *
 * The service starts 90 days ago; the tacto is 5 days ago. ANTHONY-TORO-TEST-004 is seeded APT.
 */
class ConceptionOutsideServiceTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = Batch::create(['company_id' => $this->company->id, 'name' => 'Rodeo Concepción', 'is_active' => true, 'activity_id' => $cria->id]);
        $this->bullPaddock = Batch::create(['company_id' => $this->company->id, 'name' => 'Torada Concepción', 'is_active' => true, 'activity_id' => $cria->id]);
    }

    public function test_months_that_fit_the_service_raise_nothing_and_confirm_the_sole_bull(): void
    {
        [$cow, $bull, $orderId] = $this->scenario('CON-01');

        // 2.5 months: conceived 81 days ago, inside the service.
        $response = $this->tacto($orderId, $cow, 2.5)->assertStatus(200);

        $this->assertNull($response->json('conception_warning'));
        $this->assertSame(0, $this->openIncidents($orderId));
        $this->assertSame([$bull->id => true], $this->siresOf($cow));
    }

    public function test_a_conception_before_the_service_is_recorded_with_a_warning_and_an_incident(): void
    {
        [$cow, $bull, $orderId] = $this->scenario('CON-02');

        // 4 months: conceived 127 days ago, 37 days before the bull came in.
        $response = $this->tacto($orderId, $cow, 4)->assertStatus(200);

        $this->assertSame('BEFORE', $response->json('conception_warning.direction'));
        $this->assertSame(37, $response->json('conception_warning.days'));
        $this->assertSame($this->day(-90), $response->json('conception_warning.boundary_date'));
        $this->assertStringContainsString('37 días antes de que empezara su servicio', $response->json('conception_warning.message'));

        $gestation = CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->firstOrFail();
        $this->assertEqualsWithDelta(4.0, (float) $gestation->gestation_months, 0.001);
        $this->assertSame(1, $this->openIncidents($orderId));
        $this->assertSame([$bull->id => false], $this->siresOf($cow), 'She may have come pregnant: the bull stays a candidate.');
    }

    public function test_within_the_margin_of_the_tacto_nothing_is_reported(): void
    {
        [$cow, , $orderId] = $this->scenario('CON-03');

        // 3.3 months: conceived 105 days ago, 15 days before the service: the precision of the tacto.
        $this->tacto($orderId, $cow, 3.3)->assertStatus(200)->assertJsonPath('conception_warning', null);

        $this->assertSame(0, $this->openIncidents($orderId));
    }

    public function test_a_conception_after_the_bulls_left_is_reported(): void
    {
        [$cow, $bull, $orderId] = $this->scenario('CON-04');
        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", [
            'withdrawal_date' => $this->day(-50),
            'default_destination_batch_id' => $this->bullPaddock->id,
        ])->assertStatus(200);

        // 0.5 months: conceived 20 days ago, 30 days after the bull left.
        $response = $this->tacto($orderId, $cow, 0.5)->assertStatus(200);

        $this->assertSame('AFTER', $response->json('conception_warning.direction'));
        $this->assertSame(30, $response->json('conception_warning.days'));
        $this->assertSame([$bull->id => false], $this->siresOf($cow));
    }

    public function test_a_stage_without_months_is_not_checked(): void
    {
        [$cow, $bull, $orderId] = $this->scenario('CON-05');

        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_stage' => 'tail',
            'diagnosis_date' => $this->day(-5),
        ])->assertStatus(200)->assertJsonPath('conception_warning', null);

        $this->assertSame([$bull->id => true], $this->siresOf($cow));
    }

    public function test_a_later_tacto_that_fits_settles_the_incident_and_confirms_the_sole_bull(): void
    {
        [$cow, $bull, $orderId] = $this->scenario('CON-06');
        $this->tacto($orderId, $cow, 4)->assertStatus(200);

        $this->tacto($orderId, $cow, 2.5, $this->day(-3))->assertStatus(200)->assertJsonPath('conception_warning', null);

        $this->assertSame(0, $this->openIncidents($orderId));
        $incident = ServiceOrderIncident::withoutGlobalScopes()->where('service_order_id', $orderId)->firstOrFail();
        $this->assertSame('RESOLVED', $incident->status);
        $this->assertSame([$bull->id => true], $this->siresOf($cow));
    }

    public function test_a_repeated_tacto_outside_keeps_a_single_open_incident(): void
    {
        [$cow, , $orderId] = $this->scenario('CON-07');
        $this->tacto($orderId, $cow, 4)->assertStatus(200);
        $this->tacto($orderId, $cow, 4.5, $this->day(-3))->assertStatus(200)->assertJsonPath('conception_warning.direction', 'BEFORE');

        $this->assertSame(1, $this->openIncidents($orderId));
    }

    public function test_the_bulk_tacto_carries_the_warning_of_each_row(): void
    {
        [$cow, , $orderId] = $this->scenario('CON-08');
        $other = $this->cow('CON-08B');
        DB::table('service_order_females')->insert([
            'service_order_id' => $orderId,
            'female_caravan_id' => $other->id,
            'exposed_from' => $this->day(-90),
        ] + $this->femalePivotDefaults($orderId));

        $response = $this->apiAs('POST', '/caravans/bulk-gestation-diagnosis', ['diagnoses' => [
            ['caravan_id' => $cow->id, 'service_order_id' => $orderId, 'is_pregnant' => true, 'gestation_months' => 4, 'diagnosis_date' => $this->day(-5)],
            ['caravan_id' => $other->id, 'service_order_id' => $orderId, 'is_pregnant' => true, 'gestation_months' => 2, 'diagnosis_date' => $this->day(-5)],
        ]])->assertStatus(201);

        $this->assertSame('BEFORE', $response->json('0.conception_warning.direction'));
        $this->assertNull($response->json('1.conception_warning'));
    }

    /**
     * @return array{0: Caravan, 1: Caravan, 2: int}
     */
    private function scenario(string $tag): array
    {
        $cow = $this->cow($tag);
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', 'ANTHONY-TORO-TEST-004')->firstOrFail();
        $bull->update(['batch_id' => $this->bullPaddock->id]);

        $orderId = (int) $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => [$bull->id],
            'planned_start_date' => $this->day(-90),
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');

        return [$cow, $bull, $orderId];
    }

    private function tacto(int $orderId, Caravan $cow, float $months, ?string $date = null)
    {
        return $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_months' => $months,
            'diagnosis_date' => $date ?? $this->day(-5),
        ]);
    }

    private function openIncidents(int $orderId): int
    {
        return ServiceOrderIncident::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('type', 'CONCEPTION_OUTSIDE_SERVICE')
            ->where('status', 'OPEN')
            ->count();
    }

    /** @return array<int, bool> sire id => confirmed */
    private function siresOf(Caravan $cow): array
    {
        $gestation = CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->firstOrFail();

        return DB::table('gestation_sires')
            ->where('gestation_id', $gestation->id)
            ->orderBy('sire_id')
            ->get(['sire_id', 'is_confirmed'])
            ->mapWithKeys(fn ($row) => [(int) $row->sire_id => (bool) $row->is_confirmed])
            ->all();
    }

    /** @return array<string, mixed> */
    private function femalePivotDefaults(int $orderId): array
    {
        return array_intersect_key(
            (array) DB::table('service_order_females')->where('service_order_id', $orderId)->first(),
            array_flip(['company_id', 'reproductive_status', 'created_at', 'updated_at'])
        );
    }

    private function cow(string $tag): Caravan
    {
        return Caravan::create(['company_id' => $this->company->id, 'batch_id' => $this->rodeo->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
    }

    private function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }
}
