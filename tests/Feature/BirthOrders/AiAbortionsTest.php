<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Abortions dictated to an AI client: the female by her tag as said, checked first; a vaquillona's
 * "pasa a vaca" is asked until the user says it, never assumed.
 */
class AiAbortionsTest extends BirthOrderTestCase
{
    public function test_a_heifer_needs_the_users_decision_and_checking_writes_nothing(): void
    {
        $base = random_int(1000, 9000) * 10;
        $heifer = $this->pregnantFemale("ZA-{$base}1", dueInDays: 150);

        $this->send(['dry_run' => true, 'abortions' => [['caravan' => "{$base}1"]]])
            ->assertOk()
            ->assertJsonPath('data.results.0.identification', $heifer->identification)
            ->assertJsonPath('data.results.0.is_heifer', true)
            ->assertJsonPath('data.problems.0.kind', 'BECOMES_COW_MISSING');

        $this->send(['dry_run' => true, 'abortions' => [['caravan' => "{$base}1", 'becomes_cow' => true]]])
            ->assertOk()
            ->assertJsonPath('data.problems', []);

        $this->assertNotNull($this->currentGestation($heifer));
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_the_months_are_asked_only_when_her_due_date_does_not_tell_them_and_never_block(): void
    {
        $known = $this->pregnantFemale('ZA-MK', dueInDays: 40, category: 'VACA');
        $unknown = $this->pregnantFemale('ZA-MU', category: 'VACA');
        \App\Models\CaravanGestation::where('caravan_id', $unknown->id)->update(['estimated_due_date' => null, 'gestation_months' => null, 'gestation_stage' => null]);

        $check = $this->send(['dry_run' => true, 'abortions' => [['caravan' => 'ZA-MK'], ['caravan' => 'ZA-MU']]])->assertOk();
        $check->assertJsonCount(1, 'data.problems');
        $check->assertJsonPath('data.problems.0.kind', 'MONTHS_UNKNOWN');
        $check->assertJsonPath('data.results.0.state', 'Recién parida sin cría');

        // The user does not know: recorded anyway, and not taken as a late abortion.
        $this->send(['abortions' => [['caravan' => 'ZA-MK'], ['caravan' => 'ZA-MU']]])
            ->assertCreated()
            ->assertJsonPath('data.results.1.state', 'Vacía · cría perdida');

        $this->assertNull($this->currentGestation($known));
    }

    public function test_registering_a_heifer_that_becomes_a_cow_is_traced(): void
    {
        $heifer = $this->pregnantFemale('ZA-AI1', dueInDays: 150);

        $this->send(['abortions' => [['caravan' => 'ZA-AI1', 'becomes_cow' => true, 'notes' => 'Feto de 4 meses']]])
            ->assertCreated()
            ->assertJsonPath('data.recorded', true);

        $this->assertNull($this->currentGestation($heifer));
        $this->assertSame($this->categoryId('VACA'), (int) $heifer->fresh()->category_id);
        $trace = DB::table('ai_client_writes')->where('action', 'abortion.record')->first();
        $this->assertSame(['caravan', $heifer->id], [$trace->subject_type, (int) $trace->subject_id]);
        $this->assertStringEndsWith('· pasa a vaca', $trace->summary);
    }

    public function test_a_cow_needs_no_decision_and_cannot_become_a_cow(): void
    {
        $cow = $this->pregnantFemale('ZA-COW', dueInDays: 150, category: 'VACA');

        $this->send(['dry_run' => true, 'abortions' => [['caravan' => 'ZA-COW', 'becomes_cow' => true]]])
            ->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'REJECTED');

        $this->send(['abortions' => [['caravan' => 'ZA-COW']]])->assertCreated();
        $this->assertNull($this->currentGestation($cow));

        $this->send(['abortions' => [['caravan' => 'NADIE-1', 'becomes_cow' => false]]])
            ->assertStatus(422)->assertJsonPath('data.problems.0.kind', 'NOT_FOUND');
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): TestResponse
    {
        return $this->apiAs('POST', '/caravans/ai-abortions', $body);
    }
}
