<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\BirthOrder;
use App\Models\Caravan;
use App\Models\CaravanLineage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Calvings dictated to an AI client: the mother by her tag as said, checked before anything is
 * written, then registered through the same path as "Registrar partos".
 */
class AiBirthsTest extends BirthOrderTestCase
{
    public function test_checking_tells_what_registering_would_do_and_writes_nothing(): void
    {
        $base = random_int(1000, 9000) * 10;
        $a = $this->pregnantFemale("ZP-{$base}1");
        $b = $this->pregnantFemale("ZP-{$base}2", $this->breedingB, dueInDays: 120);
        $orders = BirthOrder::count();

        $response = $this->send(['dry_run' => true, 'births' => [
            ['caravan' => "{$base}1", 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_weight' => 32, 'calf_breed' => 'Angus'],
            ['caravan' => "ZP-{$base}2", 'outcome' => 'STILLBORN'],
        ]])->assertOk();

        $response->assertJsonPath('data.recorded', false);
        $response->assertJsonPath('data.problems', []);
        // The number alone found her: shown, so the user confirms the full tag.
        $response->assertJsonPath('data.results.0.match', 'NUMBER');
        $response->assertJsonPath('data.results.0.identification', $a->identification);
        $response->assertJsonPath('data.totals.live', 1);
        $response->assertJsonPath('data.totals.stillborn', 1);
        $response->assertJsonPath('data.totals.untagged_calves', 1);
        $codes = collect($response->json('data.warnings'))->pluck('code')->all();
        // 120 days early, and a calf born without its tag: warned before the yes.
        $this->assertContains('DATE_FAR_FROM_DUE', $codes);
        $this->assertContains('CALF_UNTAGGED', $codes);
        $this->assertSame($b->identification, collect($response->json('data.warnings'))->firstWhere('code', 'DATE_FAR_FROM_DUE')['identification']);

        // How the mother of the calf born dead would be left, read before the rollback.
        $response->assertJsonPath('data.results.1.state', 'Recién parida sin cría');
        $response->assertJsonPath('data.results.1.milk_until', now()->addDays(20)->toDateString());
        $response->assertJsonPath('data.results.0.state', null);

        // Nothing changed and nothing was traced.
        $this->assertSame($orders, BirthOrder::count());
        $this->assertNotNull($this->currentGestation($a));
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_registering_takes_full_tags_and_goes_through_registrar_partos(): void
    {
        $a = $this->pregnantFemale('ZB-AI1');
        $bull = $this->bull('TR-AI1');

        $response = $this->send(['births' => [
            ['caravan' => 'ZB-AI1', 'outcome' => 'LIVE', 'calf_sex' => 'M', 'calf_weight' => 34, 'calf_breed' => 'Angus', 'calf_tag' => 'ZB-AI1C', 'father' => 'TR-AI1'],
        ]])->assertCreated();

        $response->assertJsonPath('data.recorded', true);
        $response->assertJsonPath('data.orders.0.created', true);
        $response->assertJsonPath('data.orders.0.status', 'EXECUTED');

        $calf = Caravan::where('identification', 'ZB-AI1C')->firstOrFail();
        $this->assertSame('M', $calf->sex->value ?? $calf->sex);
        $this->assertSame($this->breedingA->id, (int) $calf->batch_id);
        $this->assertSame((int) DB::table('breeds')->where('name', 'Angus')->value('id'), (int) $calf->breed_id);
        $this->assertSame($bull->id, (int) CaravanLineage::where('caravan_id', $calf->id)->value('father_id'));
        $this->assertNull($this->currentGestation($a));

        $trace = DB::table('ai_client_writes')->where('action', 'birth.register')->first();
        $this->assertNotNull($trace);
        $this->assertSame(['caravan', $a->id], [$trace->subject_type, (int) $trace->subject_id]);
        $this->assertStringStartsWith('Parió macho de 34 kg el ', $trace->summary);
    }

    public function test_a_calf_that_died_at_foot_leaves_its_mother_with_milk(): void
    {
        $this->pregnantFemale('ZB-AIM');

        $response = $this->send(['births' => [
            ['caravan' => 'ZB-AIM', 'outcome' => 'PERINATAL_DEATH', 'calf_sex' => 'M'],
        ]])->assertCreated();

        $response->assertJsonPath('data.results.0.state', 'Recién parida sin cría');
        $response->assertJsonPath('data.results.0.milk_until', now()->addDays(20)->toDateString());
    }

    public function test_a_tag_said_by_its_number_is_refused_when_registering(): void
    {
        $base = random_int(1000, 9000) * 10;
        $a = $this->pregnantFemale("ZQ-{$base}1");

        $this->send(['births' => [['caravan' => "{$base}1", 'outcome' => 'LIVE', 'calf_sex' => 'H']]])
            ->assertStatus(422)
            ->assertJsonPath('data.problems.0.kind', 'NUMBER_TO_CONFIRM')
            ->assertJsonPath('data.problems.0.options.0.identification', $a->identification);

        $this->assertNotNull($this->currentGestation($a));
    }

    public function test_doubts_come_back_with_the_tag_the_user_said(): void
    {
        $base = random_int(1000, 9000) * 10;
        $this->pregnantFemale("ZR-{$base}1");
        $this->pregnantFemale("ZR-{$base}2");
        $c = $this->pregnantFemale("ZR-{$base}3");

        $response = $this->send(['dry_run' => true, 'births' => [
            ['caravan' => substr((string) $base, 0, -1), 'outcome' => 'LIVE', 'calf_sex' => 'H'],
            ['caravan' => 'NADIE-0001', 'outcome' => 'LIVE', 'calf_sex' => 'H'],
            ['caravan' => $c->identification, 'outcome' => 'LIVE'],
            ['caravan' => $c->identification, 'outcome' => 'STILLBORN'],
        ]])->assertOk();

        $kinds = collect($response->json('data.problems'))->pluck('kind')->all();
        $this->assertSame('AMBIGUOUS', $kinds[0]);
        $this->assertSame('NOT_FOUND', $kinds[1]);
        $this->assertSame('DUPLICATE', $kinds[2]);
        // The sheet's rule (a live calf needs its sex) is told by the tag as said.
        $this->assertContains('CALF_SEX_MISSING', $kinds);
        $this->assertSame($c->identification, collect($response->json('data.problems'))->firstWhere('kind', 'CALF_SEX_MISSING')['said']);
    }

    public function test_a_breed_or_sire_out_of_the_records_is_a_doubt(): void
    {
        $a = $this->pregnantFemale('ZS-AI1');

        $response = $this->send(['dry_run' => true, 'births' => [
            ['caravan' => 'ZS-AI1', 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_breed' => 'Raza Inventada'],
        ]])->assertOk();
        $this->assertSame('BREED_UNKNOWN', $response->json('data.problems.0.kind'));

        $this->send(['dry_run' => true, 'births' => [
            ['caravan' => 'ZS-AI1', 'outcome' => 'LIVE', 'calf_sex' => 'H', 'father' => 'NO-EXISTE'],
        ]])->assertOk()->assertJsonPath('data.problems.0.kind', 'FATHER_NOT_FOUND');

        $this->assertNotNull($this->currentGestation($a));
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): TestResponse
    {
        return $this->apiAs('POST', '/birth-orders/ai-births', $body);
    }
}
