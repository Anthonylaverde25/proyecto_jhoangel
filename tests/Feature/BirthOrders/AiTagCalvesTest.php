<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Caravan;
use App\Models\CaravanLineage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * "Caravanear crías" from an AI client: each untagged calf told by its mother's tag as said,
 * checked before the tag is put through the screen's rules.
 */
class AiTagCalvesTest extends BirthOrderTestCase
{
    public function test_checking_tells_which_calf_gets_the_tag_and_writes_nothing(): void
    {
        $base = random_int(1000, 9000) * 10;
        $calf = $this->untaggedCalf("ZT-{$base}1", 'H');
        $this->untaggedCalf("ZT-{$base}2", 'M');

        $this->send(['dry_run' => true, 'items' => [['mother' => "{$base}1", 'tag' => "ZT-{$base}9"]]])
            ->assertOk()
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.results.0.match', 'NUMBER')
            ->assertJsonPath('data.results.0.calf_id', $calf->id)
            ->assertJsonPath('data.results.0.calf_label', "Cría de ZT-{$base}1 ♀")
            // After this load one calf would still wait in the batch.
            ->assertJsonPath('data.remaining.0.untagged_calves', 1);

        $this->assertNull($calf->fresh()->identification);
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_tagging_takes_the_full_mother_tag_and_is_traced(): void
    {
        $calf = $this->untaggedCalf('ZT-AI1', 'M');

        $this->send(['items' => [['mother' => 'ZT-AI1', 'tag' => 'ZT-AI1C']]])
            ->assertCreated()
            ->assertJsonPath('data.recorded', true)
            ->assertJsonPath('data.remaining.0.untagged_calves', 0);

        $this->assertSame('ZT-AI1C', $calf->fresh()->identification);
        $trace = DB::table('ai_client_writes')->where('action', 'calf.tag')->first();
        $this->assertSame(['caravan', $calf->id], [$trace->subject_type, (int) $trace->subject_id]);
        $this->assertStringStartsWith('Caravaneada ZT-AI1C · Cría de ZT-AI1 ♂', $trace->summary);
    }

    public function test_twins_need_the_sex_and_a_tag_in_use_is_a_doubt(): void
    {
        $male = $this->untaggedCalf('ZT-TW1', 'M');
        $female = Caravan::create([
            'company_id' => $this->company->id, 'batch_id' => $this->breedingA->id, 'identification' => null, 'sex' => 'H',
            'category_id' => $this->categoryId('TERNERO'),
        ]);
        $lineage = CaravanLineage::where('caravan_id', $male->id)->firstOrFail();
        CaravanLineage::create(['caravan_id' => $female->id, 'mother_id' => $lineage->mother_id, 'gestation_id' => $lineage->gestation_id, 'birth_date' => $lineage->birth_date]);
        $this->pregnantFemale('ZT-USED');

        $this->send(['dry_run' => true, 'items' => [['mother' => 'ZT-TW1', 'tag' => 'ZT-TWX']]])
            ->assertOk()->assertJsonPath('data.problems.0.kind', 'WHICH_CALF');

        $this->send(['dry_run' => true, 'items' => [['mother' => 'ZT-TW1', 'tag' => 'ZT-USED', 'sex' => 'H']]])
            ->assertOk()
            ->assertJsonPath('data.results.0.calf_id', $female->id)
            ->assertJsonPath('data.problems.0.kind', 'REJECTED');

        $this->send(['items' => [['mother' => 'NADIE-1', 'tag' => 'ZT-NEW']]])
            ->assertStatus(422)->assertJsonPath('data.problems.0.kind', 'NOT_FOUND');
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): TestResponse
    {
        return $this->apiAs('POST', '/caravans/ai-tag-calves', $body);
    }

    private function untaggedCalf(string $motherTag, string $sex): Caravan
    {
        $mother = $this->pregnantFemale($motherTag);

        $response = $this->apiAs('POST', '/birth-orders/register', [
            'animals' => [['caravan_id' => $mother->id, 'outcome' => 'LIVE', 'calf_sex' => $sex, 'birth_date' => now()->toDateString()]],
        ])->assertStatus(201);

        return Caravan::findOrFail(collect($response->json('order.animals'))->firstWhere('caravan_id', $mother->id)['calf_caravan_id']);
    }
}
