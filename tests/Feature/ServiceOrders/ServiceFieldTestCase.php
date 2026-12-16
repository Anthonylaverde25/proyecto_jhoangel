<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderMale;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * A field with paddocks, batches of every activity and fit bulls, for the tests of a service that
 * meets several batches. The bulls ANTHONY-TORO-TEST-004, 005 and 006 are seeded APT.
 */
abstract class ServiceFieldTestCase extends VeterinaryTestCase
{
    protected const BULL_1 = 'ANTHONY-TORO-TEST-004';
    protected const BULL_2 = 'ANTHONY-TORO-TEST-005';
    protected const BULL_3 = 'ANTHONY-TORO-TEST-006';

    protected int $cria;
    protected int $recria;
    protected int $invernada;
    protected Batch $torada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cria = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $this->recria = (int) Activity::updateOrCreate(['code' => 'RECRIA'], ['name' => 'Recría'])->id;
        $this->invernada = (int) Activity::updateOrCreate(['code' => 'INVERNADA'], ['name' => 'Invernada'])->id;
        $this->torada = $this->batch('Torada', $this->cria);
    }

    protected function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }

    protected function batch(string $name, ?int $activityId = null, ?Paddock $paddock = null, int $females = 0): Batch
    {
        $batch = Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $activityId ?? $this->cria]);
        if ($paddock !== null) {
            $this->stay($batch, $paddock);
        }
        for ($i = 1; $i <= $females; $i++) {
            $this->female($batch, sprintf('%s-%02d', strtoupper(substr(md5($name), 0, 4)), $i));
        }

        return $batch;
    }

    protected function paddock(string $name): Paddock
    {
        return Paddock::create(['company_id' => $this->company->id, 'name' => $name, 'kind' => 'PASTURE', 'area_ha' => 80, 'is_active' => true]);
    }

    protected function stay(Batch $batch, Paddock $paddock, int $since = -200): void
    {
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'paddock_id' => $paddock->id, 'entered_on' => $this->day($since), 'source' => 'MANUAL']);
    }

    /** @param array<string, mixed> $attributes */
    protected function female(Batch $batch, string $tag, array $attributes = []): Caravan
    {
        return Caravan::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4] + $attributes);
    }

    /** @return list<int> */
    protected function femaleIds(Batch $batch): array
    {
        return Caravan::where('batch_id', $batch->id)->where('sex', 'H')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    protected function bull(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
        $bull->update(['batch_id' => $this->torada->id]);

        return $bull;
    }

    /**
     * @param list<string> $bulls
     * @param list<array<string, mixed>> $decisions
     * @param array<string, mixed> $extra
     */
    protected function start(Batch $batch, array $bulls = [self::BULL_1], int $day = -30, array $decisions = [], array $extra = []): TestResponse
    {
        return $this->apiAs('POST', "/batches/{$batch->id}/start-service", $extra + [
            'male_caravan_ids' => array_map(fn (string $tag): int => $this->bull($tag)->id, $bulls),
            'planned_start_date' => $this->day($day),
            'service_type' => count($bulls) === 1 ? 'single' : 'multi',
            'place_decisions' => $decisions,
        ]);
    }

    /** @param list<string> $bulls */
    protected function plan(Batch $batch, array $bulls = [self::BULL_2], int $day = 30, array $others = []): int
    {
        return (int) $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => $this->day($day),
            'lots' => [[
                'batch_id' => $batch->id,
                'male_caravan_ids' => array_map(fn (string $tag): int => $this->bull($tag)->id, $bulls),
                'served_batch_ids' => array_map(static fn (Batch $other): int => $other->id, $others),
            ]],
        ])->assertSuccessful()->json('orders.0.id');
    }

    /** @param list<array<string, mixed>> $decisions @param array<string, mixed> $extra */
    protected function move(Batch $batch, ?Paddock $paddock, int $day = -10, array $decisions = [], array $extra = []): TestResponse
    {
        return $this->apiAs('POST', "/batches/{$batch->id}/paddock-move", $extra + ['paddock_id' => $paddock?->id, 'date' => $this->day($day), 'place_decisions' => $decisions]);
    }

    /** @return list<array<string, mixed>> */
    protected function answer(string $group, string $action, array $extra = []): array
    {
        return [['group' => $group, 'action' => $action] + $extra];
    }

    protected function row(int $orderId, Batch $batch): ?ServiceOrderBatch
    {
        return ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $batch->id)->orderByDesc('id')->first();
    }

    protected function femaleRow(int $orderId, int $femaleId): ?ServiceOrderFemale
    {
        return ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $femaleId)->first();
    }

    /** @return array<string, int> entry kind => females */
    protected function femalesByKind(int $orderId): array
    {
        return ServiceOrderFemale::where('service_order_id', $orderId)->get()->countBy('entry_kind')->sortKeys()->all();
    }

    protected function statusOf(int $orderId): string
    {
        return (string) ServiceOrder::whereKey($orderId)->value('status');
    }

    protected function code(int $orderId): string
    {
        return (string) ServiceOrder::whereKey($orderId)->value('code');
    }

    /** @return list<int> */
    protected function bullsOf(int $orderId): array
    {
        return ServiceOrderMale::where('service_order_id', $orderId)->pluck('male_caravan_id')->map(static fn ($id): int => (int) $id)->all();
    }
}
