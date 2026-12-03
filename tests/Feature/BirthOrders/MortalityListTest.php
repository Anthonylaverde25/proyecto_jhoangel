<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Caravan;
use App\Models\DeathCause;

/**
 * "¿Cuántas murieron, de qué y en qué lote?": one row per death, filtered by period, batch or
 * cause, with the live heads of today as the base of a rate.
 */
class MortalityListTest extends BirthOrderTestCase
{
    public function test_each_death_comes_with_its_cause_batch_and_activity(): void
    {
        $old = $this->pregnantFemale('MTA-1');
        $recent = $this->pregnantFemale('MTA-2', $this->breedingB);
        $alive = $this->pregnantFemale('MTA-3');
        $this->die($old, 'ACCIDENT', now()->subDays(40)->toDateString());
        $this->die($recent, 'DIARRHEA', now()->subDays(2)->toDateString());

        $response = $this->apiAs('GET', '/deaths')->assertOk();
        $rows = $this->mine($response->json('data'), 'MTA-');

        // Newest first.
        $this->assertSame(['MTA-2', 'MTA-1'], array_column($rows, 'identification'));
        $this->assertSame('Diarrea', $rows[0]['cause_name']);
        $this->assertSame($this->breedingB->id, $rows[0]['batch_id']);
        $this->assertNotNull($rows[0]['activity_name']);
        // The live animal of batch A is the base of its rate; the dead ones are not.
        $this->assertSame(1, $response->json("live_heads.by_batch.{$this->breedingA->id}"));
        $this->assertGreaterThanOrEqual(1, $response->json('live_heads.total'));
        $this->assertNotNull($alive->id);
    }

    public function test_the_period_batch_and_cause_filter_the_rows(): void
    {
        $this->die($this->pregnantFemale('MT-F1'), 'ACCIDENT', now()->subDays(40)->toDateString());
        $this->die($this->pregnantFemale('MT-F2'), 'DIARRHEA', now()->subDays(2)->toDateString());
        $diarrhea = DeathCause::where('company_id', $this->company->id)->where('code', 'DIARRHEA')->firstOrFail();

        $tags = fn (string $query): array => array_column(
            $this->mine($this->apiAs('GET', "/deaths{$query}")->assertOk()->json('data'), 'MT-F'),
            'identification',
        );

        $this->assertSame(['MT-F2'], $tags('?from=' . now()->subDays(7)->toDateString()));
        $this->assertSame(['MT-F2'], $tags("?cause_id={$diarrhea->id}"));
        $this->assertSame([], $tags("?batch_id={$this->breedingB->id}"));
        $this->apiAs('GET', '/deaths?from=2026-12-10&to=2026-12-01')->assertStatus(422);
    }

    /**
     * The rows of this test (the test database keeps other tests' deaths).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function mine(array $rows, string $prefix): array
    {
        return array_values(array_filter($rows, fn (array $r): bool => str_starts_with((string) $r['identification'], $prefix)));
    }

    private function die(Caravan $animal, string $cause, string $date): void
    {
        $this->apiAs('POST', '/caravans/deaths', [
            'caravan_ids' => [$animal->id],
            'death_date' => $date,
            'death_cause_id' => DeathCause::where('company_id', $this->company->id)->where('code', $cause)->value('id'),
        ])->assertStatus(201);
    }
}
