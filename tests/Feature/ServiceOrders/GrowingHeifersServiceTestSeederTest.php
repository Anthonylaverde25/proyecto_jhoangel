<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\BirthOrder;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use Database\Seeders\GrowingHeifersServiceResetSeeder;
use Database\Seeders\GrowingHeifersServiceTestSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/** The scenario of the manual test: it leaves what the guide says, and running it again touches nothing. */
class GrowingHeifersServiceTestSeederTest extends VeterinaryTestCase
{
    public function test_it_leaves_the_services_of_the_guide_and_never_touches_what_exists(): void
    {
        $this->seed(GrowingHeifersServiceTestSeeder::class);

        $orders = ServiceOrder::orderBy('id')->get();
        $this->assertSame(['APPROVED', 'PLANNED', 'APPROVED', 'BULLS_WITHDRAWN', 'BULLS_WITHDRAWN', 'BULLS_WITHDRAWN', 'BULLS_WITHDRAWN', 'BULLS_WITHDRAWN'], $orders->pluck('status')->map(static fn ($s): string => $s instanceof \BackedEnum ? (string) $s->value : (string) $s)->all());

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

        // Two forages added while testing: the one without the mark is the user's.
        foreach (['Pasto de prueba (TEST)', 'Pasto del campo'] as $name) {
            DB::table('forages')->insert(['company_id' => $moved->company_id, 'name' => $name, 'life_cycle' => 'ANNUAL', 'family' => 'GRASS', 'is_active' => true]);
        }

        // Starting over: everything made again, the moved batch back in its paddock.
        $this->seed(GrowingHeifersServiceResetSeeder::class);
        $this->assertSame($before, [Batch::count(), ServiceOrder::count()]);
        $this->assertNotSame($moved->id, Batch::where('name', 'Vaquillonas 1 (TEST)')->sole()->id);
        $this->assertSame(['Pasto del campo'], DB::table('forages')->whereNull('code')->pluck('name')->all());
    }

    public function test_the_batches_ready_to_close_ask_how_they_pass_and_starting_over_takes_the_new_batch(): void
    {
        $this->seed(GrowingHeifersServiceTestSeeder::class);

        $asked = [];
        foreach ([6, 7, 8, 9] as $n) {
            $batch = Batch::where('name', "Vaquillonas {$n} (TEST)")->sole();
            $orderId = (int) ServiceOrderBatch::where('batch_id', $batch->id)->value('service_order_id');
            $preview = $this->apiAs('GET', "/service-orders/{$orderId}/closing-preview")->assertOk()->json('data');
            $question = $preview['breeding_questions'][0];
            $asked[$n] = [count($question['females']), count($preview['empties_in_service_batch']), $question['suggested'], $question['whole_batch_problem'] !== null, $question['females'][0]['asks_replacement']];
        }
        $this->assertSame([6 => [6, 0, 'WHOLE_BATCH', false, false], 7 => [4, 2, null, false, false], 8 => [6, 0, 'WHOLE_BATCH', false, true], 9 => [4, 0, null, true, false]], $asked);

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->toDateString(), 'round_date' => now()->toDateString(),
            'breeding_steps' => [['batch_id' => $batch->id, 'answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición']],
        ])->assertSuccessful();
        $count = ServiceOrder::count();

        // One calved since, her calf tagged with a number of its own: it goes with the scenario.
        $tag = $question['females'][0]['identification'];
        $this->apiAs('POST', '/birth-orders/ai-births', ['births' => [
            ['caravan' => $tag, 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_tag' => 'AR-555', 'birth_date' => now()->toDateString()],
        ]])->assertSuccessful();
        $this->assertSame(1, Caravan::where('identification', 'AR-555')->count());

        $this->seed(GrowingHeifersServiceResetSeeder::class);
        $this->assertSame([$count, 0], [ServiceOrder::count(), Batch::where('name', 'Primera parición')->count()]);
        $this->assertSame([0, 0], [Caravan::where('identification', 'AR-555')->count(), BirthOrder::count()]);
        $this->assertNotSame($batch->id, Batch::where('name', 'Vaquillonas 9 (TEST)')->sole()->id);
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
