<?php

declare(strict_types=1);

namespace Tests\Feature\ExitOrders;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\ServiceOrderStatus;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderMale;
use Illuminate\Support\Facades\DB;

/**
 * Selling animals that take part in a service: a bull working one leaves it with the sale (the
 * last one ends the service), a planned bull leaves the plan, and an order left without females
 * ends its service with its bulls alone. Told before confirming; undone by «Anular venta».
 */
class SellAnimalsInServiceTest extends ExitOrderTestCase
{
    private Batch $torada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->torada = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Torada',
            'activity_id' => $this->breedingA->activity_id,
            'batch_type_id' => $this->breedingA->batch_type_id,
            'is_active' => true,
        ]);
    }

    public function test_a_working_bull_leaves_his_service_with_the_sale_and_comes_back_when_it_is_voided(): void
    {
        [$sold, $stays] = [$this->servingBull('TS-01'), $this->servingBull('TS-02')];
        $order = $this->service('SO-TS-1', [$sold, $stays], [$this->female('VS-01')]);

        $this->forecast([$sold])->assertJsonPath('notices.0.severity', 'warning')
            ->assertJsonPath('notices.0.message', 'TS-01 sirve en SO-TS-1: la venta lo retira del servicio el ' . now()->format('d/m/Y') . '.');

        $exitId = $this->registerExit([$this->line($sold)])->assertSuccessful()->json('id');

        $row = ServiceOrderMale::where('male_caravan_id', $sold->id)->firstOrFail();
        $this->assertSame('SOLD', $row->status);
        $this->assertSame(now()->toDateString(), substr((string) $row->retired_at, 0, 10));
        $this->assertSame('ACTIVE', ServiceOrderMale::where('male_caravan_id', $stays->id)->value('status'));
        $this->assertSame(ServiceOrderStatus::APPROVED->value, $order->fresh()->status);

        $this->apiAs('GET', "/exit-orders/{$exitId}/void-preview")->assertJsonFragment(['TS-01 vuelve a servir en SO-TS-1.']);
        $this->apiAs('POST', "/exit-orders/{$exitId}/void", ['reason' => 'Error'])->assertOk();

        $row->refresh();
        $this->assertSame('ACTIVE', $row->status);
        $this->assertNull($row->retired_at);
        $this->assertSame($this->torada->id, (int) $sold->fresh()->batch_id);
    }

    public function test_selling_the_last_bull_withdraws_the_torada_and_the_order_goes_on_to_the_tacto(): void
    {
        $bull = $this->servingBull('TS-03');
        $female = $this->female('VS-02');
        $order = $this->service('SO-TS-2', [$bull], [$female]);

        $this->forecast([$bull])->assertJsonFragment([
            'message' => 'SO-TS-2 se queda sin toros: la venta retira a TS-03 y el servicio termina el ' . now()->format('d/m/Y') . '. La orden pasa al tacto.',
        ]);

        $exitId = $this->registerExit([$this->line($bull)])->assertSuccessful()->json('id');

        $order->refresh();
        $this->assertSame(ServiceOrderStatus::BULLS_WITHDRAWN->value, $order->status);
        $this->assertSame('SOLD', ServiceOrderMale::where('male_caravan_id', $bull->id)->value('status'));
        $exposure = ServiceOrderFemale::where('female_caravan_id', $female->id)->firstOrFail();
        $this->assertSame('BULLS_WITHDRAWN', $exposure->exit_reason);
        $this->assertSame(now()->toDateString(), substr((string) $exposure->exposed_until, 0, 10));

        // The service is not reopened: the bull goes back to his batch out of it.
        $this->apiAs('GET', "/exit-orders/{$exitId}/void-preview")
            ->assertJsonFragment(['SO-TS-2 terminó su servicio con esta venta y no se reabre: TS-03 vuelve a su lote sin volver al servicio.']);
        $this->apiAs('POST', "/exit-orders/{$exitId}/void", ['reason' => 'Error'])->assertOk();
        $this->assertSame('COMPLETED', ServiceOrderMale::where('male_caravan_id', $bull->id)->value('status'));
        $this->assertSame(ServiceOrderStatus::BULLS_WITHDRAWN->value, $order->fresh()->status);
    }

    public function test_a_planned_bull_leaves_the_plan(): void
    {
        $bull = $this->servingBull('TS-04');
        $this->service('SO-TS-3', [$bull], [], ServiceOrderStatus::PLANNED);

        $this->forecast([$bull])->assertJsonPath('notices.0.severity', 'info')
            ->assertJsonPath('notices.0.message', 'TS-04 estaba planificado para SO-TS-3: sale del plan y la orden queda sin toros.');
        $this->apiAs('GET', '/exit-orders/bulls-in-service')
            ->assertJsonFragment(['caravan_id' => $bull->id, 'order_code' => 'SO-TS-3', 'working' => false]);

        $exitId = $this->registerExit([$this->line($bull)])->assertSuccessful()->json('id');
        $this->assertSame('SOLD', ServiceOrderMale::where('male_caravan_id', $bull->id)->value('status'));

        $this->apiAs('GET', "/exit-orders/{$exitId}/void-preview")->assertJsonFragment(['TS-04 vuelve al plan de SO-TS-3.']);
        $this->apiAs('POST', "/exit-orders/{$exitId}/void", ['reason' => 'Error'])->assertOk();
        $this->assertSame('ACTIVE', ServiceOrderMale::where('male_caravan_id', $bull->id)->value('status'));
    }

    public function test_selling_the_last_females_ends_the_service_with_the_bulls_alone(): void
    {
        $bull = $this->servingBull('TS-05');
        [$first, $second] = [$this->female('VS-03'), $this->female('VS-04')];
        $order = $this->service('SO-TS-4', [$bull], [$first, $second]);
        $this->apiAs('GET', '/exit-orders/bulls-in-service')
            ->assertJsonFragment(['caravan_id' => $bull->id, 'order_code' => 'SO-TS-4', 'working' => true]);

        $this->forecast([$first, $second])
            ->assertJsonFragment(['message' => '2 vientres en servicio con SO-TS-4 se venden sin tacto.'])
            ->assertJsonFragment(['message' => 'SO-TS-4 se queda sin vientres: su servicio termina el ' . now()->format('d/m/Y') . ' y los toros quedan solos en el potrero hasta que los retires.']);

        $exitId = $this->registerExit([$this->line($first), $this->line($second)])->assertSuccessful()->json('id');

        $served = ServiceOrderBatch::where('service_order_id', $order->id)->firstOrFail();
        $this->assertSame('SALE', $served->exit_reason);
        $this->assertNotNull($served->served_until);
        $this->assertSame(ServiceOrderStatus::APPROVED->value, $order->fresh()->status);
        $this->assertTrue(DB::table('service_order_histories')->where('service_order_id', $order->id)
            ->where('action_reason', 'like', 'Servicio terminado el %sus hembras se vendieron%')->exists());

        $this->apiAs('POST', "/exit-orders/{$exitId}/void", ['reason' => 'Error'])->assertOk();
        $served->refresh();
        $this->assertNull($served->served_until);
        $this->assertNull($served->exit_reason);
        $this->assertNull(ServiceOrderFemale::where('female_caravan_id', $first->id)->value('exposed_until'));
    }

    public function test_a_bull_cannot_be_sold_before_he_joined_the_service(): void
    {
        $bull = $this->servingBull('TS-06');
        $this->service('SO-TS-5', [$bull], [$this->female('VS-05')]);

        $this->registerExit([$this->line($bull)], ['exit_date' => now()->subDays(20)->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors): bool => str_contains($errors['lines.0.caravan_id'][0] ?? '', 'entró al servicio SO-TS-5'));
    }

    private function servingBull(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->torada->id,
            'identification' => $tag,
            'sex' => AnimalSex::MALE->value,
            'category_id' => $this->categoryId('TORO'),
        ]);
    }

    private function female(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'identification' => $tag,
            'sex' => AnimalSex::FEMALE->value,
            'category_id' => $this->categoryId('VAQUILLONA'),
        ]);
    }

    /**
     * @param list<Caravan> $bulls
     * @param list<Caravan> $females
     */
    private function service(string $code, array $bulls, array $females, ServiceOrderStatus $status = ServiceOrderStatus::APPROVED): ServiceOrder
    {
        $running = $status === ServiceOrderStatus::APPROVED;
        $start = now()->subDays(10)->toDateString();
        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'code' => $code,
            'status' => $status->value,
            'service_method' => 'NATURAL',
            'planned_start_date' => $start,
            'planned_end_date' => now()->addDays(60)->toDateString(),
            'actual_start_date' => $running ? $start : null,
            'requested_by_user_id' => $this->user->id,
        ]);
        if ($running) {
            ServiceOrderBatch::forOrder($order, (int) $this->breedingA->id);
        }
        foreach ($bulls as $bull) {
            ServiceOrderMale::create([
                'service_order_id' => $order->id,
                'male_caravan_id' => $bull->id,
                'status' => 'ACTIVE',
                'joined_at' => $running ? $start : null,
            ]);
        }
        foreach ($females as $female) {
            ServiceOrderFemale::create([
                'company_id' => $this->company->id,
                'service_order_id' => $order->id,
                'female_caravan_id' => $female->id,
                'reproductive_status' => 'UNCHECKED',
                'exposed_from' => $start,
                'exposed_batch_id' => $this->breedingA->id,
            ]);
        }

        return $order;
    }

    /** @param list<Caravan> $caravans */
    private function forecast(array $caravans): \Illuminate\Testing\TestResponse
    {
        $ids = implode(',', array_map(static fn (Caravan $c): int => (int) $c->id, $caravans));

        return $this->apiAs('GET', "/exit-orders/service-forecast?caravan_ids={$ids}&date=" . now()->toDateString())->assertOk();
    }
}
