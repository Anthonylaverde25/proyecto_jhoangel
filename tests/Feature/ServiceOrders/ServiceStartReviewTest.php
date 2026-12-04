<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * "¿Puedo largar los toros a este lote tal día?": blockers and warnings of starting a service,
 * read only. ANTHONY-TORO-TEST-004 is seeded APT.
 */
class ServiceStartReviewTest extends VeterinaryTestCase
{
    private Batch $rodeo;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = Batch::create(['company_id' => $this->company->id, 'name' => 'Rodeo Largada Test', 'is_active' => true, 'activity_id' => $cria->id]);
    }

    public function test_a_ready_batch_can_start_and_warns_about_the_rest(): void
    {
        $this->cow('SR-RESTED', calvedDaysAgo: 80);
        $this->cow('SR-RECENT', calvedDaysAgo: 10);

        $review = $this->review(['start_date' => now()->toDateString()])->assertOk();

        $review->assertJsonPath('can_start', true)
            ->assertJsonPath('blockers', [])
            ->assertJsonPath('females.empty', 2)
            ->assertJsonPath('postpartum_rest.not_rested.0.identification', 'SR-RECENT')
            ->assertJsonPath('postpartum_rest.not_rested.0.missing_rest_days', 35)
            ->assertJsonPath('postpartum_rest.all_rested_from', now()->addDays(35)->toDateString())
            // Without the withdrawal day nobody is said not to complete it.
            ->assertJsonPath('postpartum_rest.not_completing_before_end', 0);
        $this->assertGreaterThanOrEqual(1, $review->json('bulls.fit_free'));
        $this->assertStringContainsString('1 vaca no completa los 45 días de descanso', $this->warning($review->json('warnings'), 'POSTPARTUM_REST'));
        // ANTHONY-TORO-TEST-004 is APT: only the others are named, with the share of the free ones.
        if ($review->json('bulls.without_evaluation') > 0) {
            $message = $this->warning($review->json('warnings'), 'BULLS_WITHOUT_EVALUATION');
            $this->assertStringContainsString("de los {$review->json('bulls.fit_free')} toros aptos libres", $message);
            $this->assertStringNotContainsString('ANTHONY-TORO-TEST-004', $message);
        }
    }

    public function test_with_the_withdrawal_day_it_tells_who_does_not_complete_the_rest(): void
    {
        $this->cow('SR-RECENT', calvedDaysAgo: 10);

        $review = $this->review(['start_date' => now()->toDateString(), 'end_date' => now()->addDays(20)->toDateString()])->assertOk();

        $review->assertJsonPath('postpartum_rest.not_completing_before_end', 1);
        $this->assertStringContainsString('no lo completan antes del retiro', $this->warning($review->json('warnings'), 'POSTPARTUM_REST'));
    }

    public function test_a_batch_with_a_running_service_cannot_start_another(): void
    {
        $this->cow('SR-COW', calvedDaysAgo: 80);
        $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => [$this->bull()->id],
            'planned_start_date' => now()->toDateString(),
            'planned_end_date' => now()->addDays(60)->toDateString(),
            'service_type' => 'single',
        ])->assertStatus(201);

        $review = $this->review(['start_date' => now()->addDays(7)->toDateString()])->assertOk();

        $review->assertJsonPath('can_start', false)->assertJsonPath('blockers.0.code', 'BATCH');
        $this->assertStringContainsString('ya tiene un servicio activo en curso', $review->json('blockers.0.message'));
    }

    public function test_a_batch_without_empty_females_cannot_start(): void
    {
        $cow = $this->cow('SR-PREGNANT', calvedDaysAgo: 400);
        CaravanGestation::create(['caravan_id' => $cow->id, 'start_date' => now()->subDays(60)->toDateString(), 'is_current' => true]);

        $this->review(['start_date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonPath('can_start', false)
            ->assertJsonPath('blockers.0.code', 'NO_FEMALES');
    }

    public function test_an_insemination_does_not_look_at_bulls(): void
    {
        $this->cow('SR-COW', calvedDaysAgo: 80);

        $this->review(['start_date' => now()->toDateString(), 'service_method' => 'AI'])
            ->assertOk()
            ->assertJsonPath('bulls', null)
            ->assertJsonPath('can_start', true);
    }

    public function test_the_start_day_is_required(): void
    {
        $this->review([])->assertStatus(422)->assertJsonValidationErrors('start_date');
    }

    private function review(array $params)
    {
        return $this->apiAs('GET', '/service-orders/start-review?' . http_build_query(['batch_id' => $this->rodeo->id, ...$params]));
    }

    /**
     * @param list<array{code: string, message: string}> $warnings
     */
    private function warning(array $warnings, string $code): string
    {
        return (string) collect($warnings)->firstWhere('code', $code)['message'];
    }

    private function cow(string $tag, int $calvedDaysAgo): Caravan
    {
        $cow = Caravan::create(['company_id' => $this->company->id, 'batch_id' => $this->rodeo->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
        CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => now()->subDays($calvedDaysAgo + 283)->toDateString(),
            'is_current' => false,
            'success' => true,
            'end_date' => now()->subDays($calvedDaysAgo)->toDateString(),
        ]);

        return $cow;
    }

    private function bull(): Caravan
    {
        return Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', 'ANTHONY-TORO-TEST-004')
            ->firstOrFail();
    }
}
