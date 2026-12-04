<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\GestationLossReason;
use App\Models\ServiceOrder;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * 45 days of rest after calving before a cow is served. A cow that becomes fit during the service
 * enters with a warning; one that would not be fit before it ends enters only on the user's word.
 * Abortions are not calvings; a calf born dead is.
 *
 * ANTHONY-TORO-TEST-004 is seeded APT.
 */
class PostpartumRestTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = $this->batch('Rodeo Descanso Test', $cria->id);
        $this->bullPaddock = $this->batch('Torada Descanso Test', $cria->id);
    }

    public function test_the_sheet_lists_the_cows_without_their_rest(): void
    {
        $this->calved($this->cow('PP-RESTED'), now()->subDays(60)->toDateString());
        $this->calved($this->cow('PP-DURING'), now()->subDays(20)->toDateString());
        $this->cow('PP-HEIFER');

        $response = $this->apiAs('GET', '/service-orders/postpartum-rest?' . http_build_query([
            'batch_ids' => [$this->rodeo->id],
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(90)->toDateString(),
            'service_method' => 'NATURAL',
        ]));

        $response->assertOk()->assertJsonPath('rest_days', 45);
        $this->assertCount(1, $response->json('females'));
        $this->assertSame('PP-DURING', $response->json('females.0.identification'));
        $this->assertSame('FIT_DURING', $response->json('females.0.status'));
        $this->assertSame(20, $response->json('females.0.days_since_calving'));
        $this->assertSame(66, $response->json('females.0.useful_days'));
    }

    public function test_a_cow_fit_during_the_service_enters_with_a_warning(): void
    {
        $this->calved($this->cow('PP-DURING'), now()->subDays(20)->toDateString());

        $response = $this->issue(endInDays: 90);

        $response->assertStatus(201);
        $this->assertStringContainsString('PP-DURING (los cumple el', implode(' ', $response->json('warnings')));
    }

    public function test_a_cow_not_fit_in_the_service_stops_it_until_the_user_includes_her(): void
    {
        $this->calved($this->cow('PP-LATE'), now()->subDays(5)->toDateString());

        $this->issue(endInDays: 30)->assertStatus(422)->assertJsonStructure(['errors' => ['lots.0']]);
        $this->assertSame(0, ServiceOrder::where('batch_id', $this->rodeo->id)->count());

        $response = $this->issue(endInDays: 30, accept: true);

        $response->assertStatus(201);
        $this->assertStringContainsString('no lo completan antes de que termine el servicio: PP-LATE', implode(' ', $response->json('warnings')));
    }

    public function test_starting_from_the_batch_stops_too(): void
    {
        $this->calved($this->cow('PP-LATE'), now()->subDays(5)->toDateString());
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $payload = [
            'male_caravan_ids' => [$bull->id],
            'planned_start_date' => now()->toDateString(),
            'planned_end_date' => now()->addDays(30)->toDateString(),
            'service_type' => 'single',
        ];

        $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'No llega a cumplir los 45 días de descanso tras el parto antes de que termine el servicio: PP-LATE. Para incluirlas igual, confirmalo en la orden.']);

        $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [...$payload, 'accept_not_rested' => true])->assertStatus(201);
    }

    public function test_an_abortion_is_not_a_calving_but_a_calf_born_dead_is(): void
    {
        $this->lost($this->cow('PP-ABORTED'), now()->subDays(5)->toDateString(), 'ABORTION');
        $this->lost($this->cow('PP-STILLBORN'), now()->subDays(5)->toDateString(), 'STILLBORN');

        $response = $this->issue(endInDays: 30);

        $response->assertStatus(422);
        $this->assertStringContainsString('PP-STILLBORN', (string) json_encode($response->json('errors')));
        $this->assertStringNotContainsString('PP-ABORTED', (string) json_encode($response->json('errors')));
    }

    public function test_a_planned_service_asks_too_and_its_start_does_not_ask_again(): void
    {
        $this->calved($this->cow('PP-LATE'), now()->subDays(5)->toDateString());

        $this->issue(endInDays: 30, startInDays: 3)->assertStatus(422);

        $planned = $this->issue(endInDays: 30, startInDays: 3, accept: true)->assertStatus(201);
        $orderId = (int) $planned->json('orders.0.id');

        $this->apiAs('POST', "/service-orders/{$orderId}/start", ['start_date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonPath('order.status', 'APPROVED');
    }

    public function test_the_tacto_compares_rested_cows_with_cows_that_were_not(): void
    {
        $rested = $this->cow('PP-RESTED');
        $short = $this->cow('PP-SHORT');
        $shortPending = $this->cow('PP-SHORT-PENDING');
        $this->cow('PP-HEIFER');
        $this->calved($rested, now()->subDays(150)->toDateString());
        $this->calved($short, now()->subDays(100)->toDateString());
        $this->calved($shortPending, now()->subDays(95)->toDateString());

        $orderId = $this->startNinetyDaysAgo();

        // Compressed test data: a calving of this very service, on its first day. It is not the
        // calving before the service and must not count.
        CaravanGestation::create([
            'caravan_id' => $rested->id,
            'service_order_id' => $orderId,
            'start_date' => now()->subDays(90)->toDateString(),
            'is_current' => false,
            'success' => true,
            'end_date' => now()->subDays(90)->toDateString(),
        ]);

        $this->pregnantIn($orderId, $rested);
        $this->pregnantIn($orderId, $short);

        $comparison = $this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json('postpartum_rest');

        $this->assertSame(45, $comparison['rest_days']);
        $this->assertSame(['cows' => 1, 'diagnosed' => 1, 'pregnant' => 1, 'empty' => 0, 'pending' => 0, 'pregnancy_rate' => 100, 'female_ids' => [$rested->id]], $comparison['rested']);
        $this->assertSame(2, $comparison['not_rested']['cows']);
        $this->assertSame(1, $comparison['not_rested']['pregnant']);
        $this->assertSame(1, $comparison['not_rested']['pending']);
        $this->assertSame(['PP-SHORT', 'PP-SHORT-PENDING'], array_column($comparison['not_rested']['females'], 'identification'));
        $this->assertSame([10, 5], array_column($comparison['not_rested']['females'], 'days_since_calving'));
        $this->assertSame([35, 40], array_column($comparison['not_rested']['females'], 'missing_rest_days'));
        $this->assertSame(1, $comparison['without_previous_calving']);
        $this->assertTrue($comparison['small_sample']);
    }

    public function test_no_comparison_when_every_cow_was_rested(): void
    {
        $this->calved($this->cow('PP-RESTED'), now()->subDays(150)->toDateString());

        $orderId = $this->startNinetyDaysAgo();

        $this->assertNull($this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json('postpartum_rest'));
    }

    private function startNinetyDaysAgo(): int
    {
        return (int) $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => [$this->bullIn('ANTHONY-TORO-TEST-004')->id],
            'planned_start_date' => now()->subDays(90)->toDateString(),
            'planned_end_date' => now()->toDateString(),
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
    }

    private function pregnantIn(int $orderId, Caravan $cow): void
    {
        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_stage' => 'head',
            'diagnosis_date' => now()->subDays(5)->toDateString(),
        ])->assertStatus(200);
    }

    private function issue(int $endInDays, bool $accept = false, int $startInDays = 0)
    {
        return $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->addDays($startInDays)->toDateString(),
            'end_date' => now()->addDays($endInDays)->toDateString(),
            'accept_not_rested' => $accept,
            'lots' => [['batch_id' => $this->rodeo->id, 'male_caravan_ids' => [$this->bullIn('ANTHONY-TORO-TEST-004')->id], 'service_type' => 'single']],
        ]);
    }

    private function calved(Caravan $cow, string $day): void
    {
        CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => now()->subDays(300)->toDateString(),
            'is_current' => false,
            'success' => true,
            'end_date' => $day,
        ]);
    }

    private function lost(Caravan $cow, string $day, string $reasonCode): void
    {
        $reason = GestationLossReason::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->company->id, 'code' => $reasonCode],
            ['name' => $reasonCode, 'is_active' => true]
        );

        CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => now()->subDays(250)->toDateString(),
            'is_current' => false,
            'success' => false,
            'loss_reason_id' => $reason->id,
            'end_date' => $day,
        ]);
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'is_active' => true,
            'activity_id' => $activityId,
        ]);
    }

    private function cow(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
        ]);
    }

    private function bullIn(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        if ($bull->batch_id !== $this->rodeo->id) {
            $bull->update(['batch_id' => $this->bullPaddock->id]);
        }

        return $bull;
    }
}
