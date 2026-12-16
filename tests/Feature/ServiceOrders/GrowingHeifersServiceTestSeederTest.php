<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderFemale;
use Database\Seeders\GrowingHeifersServiceResetSeeder;
use Database\Seeders\GrowingHeifersServiceTestSeeder;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/** The scenario of the manual test: it leaves what the guide says, and running it again touches nothing. */
class GrowingHeifersServiceTestSeederTest extends VeterinaryTestCase
{
    public function test_it_leaves_the_services_of_the_guide_and_never_touches_what_exists(): void
    {
        $this->seed(GrowingHeifersServiceTestSeeder::class);

        $orders = ServiceOrder::orderBy('id')->get();
        $this->assertSame(['APPROVED', 'PLANNED', 'APPROVED', 'BULLS_WITHDRAWN'], $orders->pluck('status')->map(static fn ($s): string => $s instanceof \BackedEnum ? (string) $s->value : (string) $s)->all());

        // «Vaquillonas 4» in two orders: left with the bulls of the first, chosen in her own.
        $ids = Batch::where('name', 'Vaquillonas 4 (TEST)')->sole()->caravans()->pluck('id')->all();
        foreach ([[$orders[2]->id, 'UNPLANNED'], [$orders[3]->id, 'CHOSEN']] as [$orderId, $kind]) {
            $this->assertSame([$kind], ServiceOrderFemale::where('service_order_id', $orderId)->whereIn('female_caravan_id', $ids)->distinct()->pluck('entry_kind')->map(static fn ($k): string => $k instanceof \BackedEnum ? (string) $k->value : (string) $k)->all());
        }

        // Operated by the user: the batch moves and the seeder runs again.
        $moved = Batch::where('name', 'Vaquillonas 1 (TEST)')->sole();
        BatchPaddockStay::where('batch_id', $moved->id)->update(['left_on' => now()->toDateString()]);
        $before = [Batch::count(), ServiceOrder::count()];
        $this->seed(GrowingHeifersServiceTestSeeder::class);

        $this->assertSame($before, [Batch::count(), ServiceOrder::count()]);
        $this->assertSame(0, BatchPaddockStay::where('batch_id', $moved->id)->whereNull('left_on')->count());

        // Starting over: everything made again, the moved batch back in its paddock.
        $this->seed(GrowingHeifersServiceResetSeeder::class);
        $this->assertSame($before, [Batch::count(), ServiceOrder::count()]);
        $this->assertNotSame($moved->id, Batch::where('name', 'Vaquillonas 1 (TEST)')->sole()->id);
    }

    public function test_starting_over_stops_when_a_batch_of_the_user_is_in_its_paddocks(): void
    {
        $this->seed(GrowingHeifersServiceTestSeeder::class);
        $own = Batch::create(['company_id' => $this->company->id, 'name' => 'Mis vacas', 'is_active' => true]);
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $own->id, 'paddock_id' => Paddock::where('name', 'Norte (TEST)')->value('id'), 'entered_on' => now()->toDateString(), 'source' => 'MANUAL']);
        $moved = Batch::where('name', 'Vaquillonas 1 (TEST)')->sole()->id;

        $this->seed(GrowingHeifersServiceResetSeeder::class);

        $this->assertSame($moved, Batch::where('name', 'Vaquillonas 1 (TEST)')->sole()->id);
    }
}
