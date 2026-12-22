<?php

declare(strict_types=1);

namespace Tests\Feature\Activities;

use App\Application\DTOs\Batches\PassToBreedingDTO;
use App\Application\Services\BreedingStepReview;
use App\Application\UseCases\Batches\PassToBreedingUseCase;
use App\Core\Enums\BreedingStepAnswer;
use App\Models\Batch;
use App\Models\BreedingStep;
use App\Models\CaravanDeath;
use App\Models\CaravanGestation;
use App\Models\CaravanMovement;
use App\Models\DeathCause;
use Tests\Feature\ServiceOrders\ServiceFieldTestCase;

/**
 * A batch that became Cría as a whole: what happened before still counts in Recría, and the step
 * itself is one «stage change» per animal in the movements between activities.
 */
class BatchActivityAtStepTest extends ServiceFieldTestCase
{
    private Batch $heifers;
    private Batch $cows;

    protected function setUp(): void
    {
        parent::setUp();
        CaravanMovement::query()->delete();
        $this->heifers = $this->batch('Vaquillonas 2025', $this->recria, females: 3);
        $this->cows = $this->batch('Vientres', $this->cria);
    }

    public function test_movements_count_in_the_activity_the_batch_had_that_day(): void
    {
        [$a, $b, $c] = $this->femaleIds($this->heifers);
        $weaned = $this->movement($a, $this->cows, $this->heifers, -300, 'WEANING');
        $sameDayBefore = $this->movement($b, $this->cows, $this->heifers, -5);
        $this->step(-5);
        $sameDayAfter = $this->movement($c, $this->cows, $this->heifers, -5);
        $later = $this->movement($c, $this->heifers, $this->cows, -1);

        $rows = collect($this->movements())->where('kind', '!=', 'STAGE_CHANGE')->keyBy('id');
        $this->assertSame(['Cría', 'Recría', true], $this->flow($rows[$weaned]));
        $this->assertSame(['Cría', 'Recría', true], $this->flow($rows[$sameDayBefore]));
        $this->assertSame(['Cría', 'Cría', false], $this->flow($rows[$sameDayAfter]));
        $this->assertSame(['Cría', 'Cría', false], $this->flow($rows[$later]));

        // The filters go by the same activity.
        $intoGrowing = array_column($this->movements(['to_activity_id' => $this->recria]), 'id');
        sort($intoGrowing);
        $this->assertSame([$weaned, $sameDayBefore], $intoGrowing);

        // An undone step never happened.
        BreedingStep::query()->update(['voided_at' => now()]);
        $this->heifers->refresh()->update(['activity_id' => $this->recria]);
        $rows = collect($this->movements())->keyBy('id');
        $this->assertCount(4, $rows);
        $this->assertSame(['Cría', 'Recría', true], $this->flow($rows[$sameDayAfter]));
        $this->assertSame(['Recría', 'Cría', true], $this->flow($rows[$later]));
    }

    public function test_the_step_is_one_stage_change_per_animal(): void
    {
        $ids = $this->femaleIds($this->heifers);
        $this->step(-5);

        $rows = $this->movements(['kind' => 'STAGE_CHANGE']);
        $this->assertEqualsCanonicalizing($ids, array_column($rows, 'caravan_id'));
        $this->assertSame(['Recría', 'Cría', true], $this->flow($rows[0]));
        $this->assertSame([$this->heifers->id, $this->heifers->id], [$rows[0]['from_batch']['id'], $rows[0]['to_batch']['id']]);
        $this->assertSame([$this->day(-5), 'UNCHANGED', null], [$rows[0]['movement_date'], $rows[0]['category_basis'], $rows[0]['order']]);

        $this->assertCount(3, $this->movements(['from_activity_id' => $this->recria, 'to_activity_id' => $this->cria]));
        $this->assertCount(0, $this->movements(['kind' => 'TRANSFER']));
        $this->assertCount(0, $this->movements(['to' => $this->day(-6)]));
        $this->assertCount(1, $this->movements(['caravan_id' => $ids[0]]));
    }

    public function test_deaths_count_in_the_activity_of_their_day(): void
    {
        [$a, $b] = $this->femaleIds($this->heifers);
        $before = $this->death($a, -200);
        $this->step(-5);
        $after = $this->death($b, -1);

        $rows = collect($this->apiAs('GET', '/deaths')->assertOk()->json('data'))->keyBy('death_id');
        $this->assertSame('Recría', $rows[$before]['activity_name']);
        $this->assertSame('Cría', $rows[$after]['activity_name']);
    }

    public function test_a_transfer_order_keeps_the_activity_its_batch_had(): void
    {
        [$a, , $c] = $this->femaleIds($this->heifers);
        $before = $this->transfer($a, -20);
        $this->step(-5);
        $after = $this->transfer($c, -1);

        $this->assertSame('Recría', $this->sourceActivity($before));
        $this->assertSame('Cría', $this->sourceActivity($after));
    }

    private function step(int $day): void
    {
        foreach ($this->femaleIds($this->heifers) as $id) {
            CaravanGestation::create(['caravan_id' => $id, 'start_date' => $this->day(-90), 'is_current' => true]);
        }
        $batch = app(BreedingStepReview::class)->batch((int) $this->heifers->id, (int) $this->company->id);
        app(PassToBreedingUseCase::class)(new PassToBreedingDTO((int) $this->heifers->id, BreedingStepAnswer::WHOLE_BATCH, toReplacement: false), $batch, $this->day($day), (int) $this->company->id, null);
    }

    private function transfer(int $caravanId, int $day): int
    {
        return (int) $this->apiAs('POST', '/transfer-orders/register', [
            'source_batch_id' => $this->heifers->id,
            'destination_activity_id' => $this->cria,
            'destination_mode' => 'single',
            'movement_date' => $this->day($day),
            'destinations' => [['key' => 'dest', 'label' => 'Vientres', 'target_batch_id' => $this->cows->id]],
            'animals' => [['caravan_id' => $caravanId, 'destination_key' => 'dest']],
        ])->assertSuccessful()->json('order.id');
    }

    private function sourceActivity(int $orderId): ?string
    {
        $body = $this->apiAs('GET', "/transfer-orders/{$orderId}")->assertOk()->json();

        return $body['source_activity_name'] ?? $body['data']['source_activity_name'] ?? $body['order']['source_activity_name'] ?? null;
    }

    private function death(int $caravanId, int $day): int
    {
        return (int) CaravanDeath::create([
            'company_id' => $this->company->id,
            'caravan_id' => $caravanId,
            'death_date' => $this->day($day),
            'death_cause_id' => DeathCause::query()->value('id'),
            'from_batch_id' => $this->heifers->id,
            'death_batch_id' => $this->batch("Muertes {$caravanId}")->id,
            'source' => 'SCREEN',
        ])->id;
    }

    private function movement(int $caravanId, Batch $from, Batch $to, int $day, string $type = 'TRANSFER'): int
    {
        return (int) CaravanMovement::create([
            'company_id' => $this->company->id,
            'caravan_id' => $caravanId,
            'renspa' => 'NO_DEFINIDO',
            'type' => $type,
            'movement_date' => $this->day($day),
            'from_batch_id' => $from->id,
            'to_batch_id' => $to->id,
        ])->id;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function movements(array $filters = []): array
    {
        return $this->apiAs('GET', '/activities/movements?' . http_build_query($filters))->assertOk()->json();
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string, 2: bool}
     */
    private function flow(array $row): array
    {
        return [$row['from_activity']['name'], $row['to_activity']['name'], $row['changes_activity']];
    }
}
