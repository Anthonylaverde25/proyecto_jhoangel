<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Models\Batch;
use App\Models\ServiceOrder;
use Illuminate\Database\QueryException;

/**
 * Etapa 2.1: the batches a service order serves, where its bulls are, and their guards.
 */
class ServiceOrderPlaceSchemaTest extends PaddockTestCase
{
    private function places(): IServiceOrderPlaceRepository
    {
        return app(IServiceOrderPlaceRepository::class);
    }

    private function order(): ServiceOrder
    {
        return ServiceOrder::create([
            'company_id' => $this->company->id,
            'code' => 'SO-TEST-' . uniqid(),
            'status' => ServiceOrderStatus::APPROVED->value,
            'planned_start_date' => '2026-12-15',
            'planned_end_date' => '2027-03-15',
            'actual_start_date' => '2026-12-15',
            'requested_by_user_id' => $this->companyOwner->id,
        ]);
    }

    public function test_an_order_serves_two_batches_from_one_place(): void
    {
        $cows = $this->batch('Vientres 1');
        $heifers = $this->batch('Vientres 2');
        $south = $this->paddock('Potrero Sur');
        $order = $this->order();

        $this->places()->serveBatch($order->id, $this->company->id, $cows->id, '2026-12-15');
        $this->places()->serveBatch($order->id, $this->company->id, $heifers->id, '2026-12-15');
        $this->places()->openLocation($order->id, $this->company->id, $south->id, '2026-12-15', PaddockStaySource::SERVICE_START, null);

        $this->assertSame(['Vientres 1', 'Vientres 2'], array_map(fn ($b) => $b->batchName, $this->places()->runningBatchesOf($order->id, $this->company->id)));
        $this->assertSame($order->id, $this->places()->runningOrderServing($heifers->id, $this->company->id));
        $this->assertSame('Potrero Sur', $this->places()->currentLocationOf($order->id, $this->company->id)->placeLabel());
        $this->assertSame($order->id, $this->places()->orderInPaddock($south->id, $this->company->id));
    }

    public function test_a_batch_is_served_by_one_running_order_at_a_time(): void
    {
        $cows = $this->batch('Vientres 1');
        $this->places()->serveBatch($this->order()->id, $this->company->id, $cows->id, '2026-12-15');

        $this->expectException(QueryException::class);
        $this->places()->serveBatch($this->order()->id, $this->company->id, $cows->id, '2026-12-16');
    }

    public function test_planned_and_finished_rows_do_not_count_against_the_batch_guard(): void
    {
        $cows = $this->batch('Vientres 1');
        $first = $this->order();
        $row = $this->places()->serveBatch($first->id, $this->company->id, $cows->id, '2026-12-15');
        $this->places()->stopServing($row, $this->company->id, '2026-12-20', ServiceExposureExitReason::LEFT_PADDOCK);
        $second = $this->order();
        $this->places()->serveBatch($second->id, $this->company->id, $cows->id, null);
        $this->places()->serveBatch($second->id, $this->company->id, $cows->id, '2026-12-21');

        $this->assertSame($second->id, $this->places()->runningOrderServing($cows->id, $this->company->id));
        $this->assertSame(ServiceExposureExitReason::LEFT_PADDOCK, $this->places()->batchesOf($first->id, $this->company->id)[0]->exitReason);
    }

    public function test_an_order_has_one_current_place(): void
    {
        $order = $this->order();
        $this->places()->openLocation($order->id, $this->company->id, $this->paddock('Potrero Sur')->id, '2026-12-15', PaddockStaySource::SERVICE_START, null);

        $this->expectException(QueryException::class);
        $this->places()->openLocation($order->id, $this->company->id, $this->paddock('Potrero Norte')->id, '2026-12-16', PaddockStaySource::MANUAL, null);
    }

    public function test_two_running_services_may_share_a_paddock(): void
    {
        $south = $this->paddock('Potrero Sur');
        $first = $this->order();
        $second = $this->order();
        $this->places()->openLocation($first->id, $this->company->id, $south->id, '2026-12-15', PaddockStaySource::SERVICE_START, null);
        $this->places()->openLocation($second->id, $this->company->id, $south->id, '2026-12-15', PaddockStaySource::SERVICE_START, null);

        $this->assertSame([$first->id, $second->id], $this->places()->ordersInPaddock($south->id, $this->company->id));
    }

    public function test_unregistered_places_never_collide_and_a_closed_place_frees_the_paddock(): void
    {
        $south = $this->paddock('Potrero Sur');
        $this->places()->openLocation($this->order()->id, $this->company->id, null, '2026-12-15', PaddockStaySource::SERVICE_START, null);
        $unregistered = $this->order();
        $this->places()->openLocation($unregistered->id, $this->company->id, null, '2026-12-15', PaddockStaySource::SERVICE_START, null);
        $first = $this->order();
        $location = $this->places()->openLocation($first->id, $this->company->id, $south->id, '2026-12-15', PaddockStaySource::SERVICE_START, null);
        $this->places()->closeLocation($location, $this->company->id, '2026-12-20');
        $next = $this->order();
        $this->places()->openLocation($next->id, $this->company->id, $south->id, '2026-12-20', PaddockStaySource::MANUAL, null);

        $this->assertSame($next->id, $this->places()->orderInPaddock($south->id, $this->company->id));
        $this->assertSame('Lugar sin registrar', $this->places()->locationsOf($unregistered->id, $this->company->id)[0]->placeLabel());
    }
}
