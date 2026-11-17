<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderFemaleDiagnosis;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/**
 * The tacto of a service order from an AI client: verdicts dictated per caravan through the same
 * rules as the screen, never moving an animal, and the plain closing once nothing is pending.
 */
class AiTactoTest extends McpTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;
    private Batch $empties;
    private string $mcpToken;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = $this->batch('Rodeo Tacto IA', $cria->id);
        $this->bullPaddock = $this->batch('Torada Tacto IA', $cria->id);
        $this->empties = $this->batch('Vacías Tacto IA', $cria->id);
        $this->mcpToken = $this->issueManualConnection()['token'];
    }

    public function test_records_dictated_verdicts_and_returns_the_progress(): void
    {
        [$orderId, $cows] = $this->withdrawnService(3);

        $response = $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true, 'gestation_months' => 2.5],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated();

        $response->assertJsonPath('data.diagnosis_date', $this->day(0));
        $response->assertJsonPath('data.results.0.identification', $cows[0]->identification);
        $response->assertJsonPath('data.results.0.verdict', 'PREGNANT');
        $response->assertJsonPath('data.results.0.previous_verdict', 'UNCHECKED');
        $response->assertJsonPath('data.results.0.outcome', 'RECORDED');
        $response->assertJsonPath('data.results.0.gestation_stage', 'head');
        $response->assertJsonPath('data.results.1.verdict', 'EMPTY');
        $response->assertJsonPath('data.results.1.is_provisional_empty', false);
        $response->assertJsonPath('data.summary.pregnant', 1);
        $response->assertJsonPath('data.summary.empty', 1);
        $response->assertJsonPath('data.pending_if_closed_today', 1);
        $response->assertJsonPath('data.ai_close_blocker', 'Falta el diagnóstico definitivo de 1 vientre.');

        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[0]));
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[1]));

        // One trace per vientre, both under the same request, through the MCP connection.
        $traces = DB::table('ai_client_writes')->where('action', 'tacto.diagnose')->orderBy('id')->get();
        $this->assertCount(2, $traces);
        $this->assertSame('mcp', $traces[0]->channel);
        $this->assertSame($traces[0]->operation_id, $traces[1]->operation_id);
        $this->assertSame(['caravan', (int) $cows[0]->id], [$traces[0]->subject_type, (int) $traces[0]->subject_id]);
        $this->assertStringStartsWith('Preñada el ', $traces[0]->summary);
        $this->assertStringContainsString($this->codeOf($orderId), $traces[0]->summary);
        // An empty is never moved from here: she stays in the service batch.
        $this->assertSame($this->rodeo->id, $cows[1]->fresh()->batch_id);
    }

    public function test_a_retried_call_records_nothing_twice(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);
        $verdicts = [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]];

        $this->dictate($orderId, $verdicts)->assertCreated();
        $this->dictate($orderId, $verdicts)
            ->assertCreated()
            ->assertJsonPath('data.results.0.outcome', 'ALREADY_RECORDED');

        $this->assertSame(1, ServiceOrderFemaleDiagnosis::where('service_order_id', $orderId)->count());
        // The repeat recorded nothing, so it leaves no trace either.
        $this->assertSame(1, DB::table('ai_client_writes')->where('action', 'tacto.diagnose')->count());
    }

    public function test_a_correction_the_same_day_replaces_the_verdict(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);

        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => false]])->assertCreated();
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])
            ->assertCreated()
            ->assertJsonPath('data.results.0.previous_verdict', 'EMPTY')
            ->assertJsonPath('data.results.0.outcome', 'RECORDED');

        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_a_caravan_outside_the_order_rejects_the_whole_call(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);
        $stranger = $this->cow('AJENA-01');

        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $stranger->id, 'is_pregnant' => true],
        ])->assertStatus(422)->assertJsonPath('message', "AJENA-01 no es un vientre de la orden {$this->codeOf($orderId)}.");
        $this->assertSame(0, DB::table('ai_client_writes')->count());

        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_an_empty_destination_is_not_accepted_from_an_ai_client(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);

        $this->dictate($orderId, [[
            'caravan_id' => $cows[0]->id, 'is_pregnant' => false, 'empty_destination_batch_id' => $this->bullPaddock->id,
        ]])->assertCreated();

        $this->assertSame($this->rodeo->id, $cows[0]->fresh()->batch_id);
    }

    public function test_closes_once_nothing_is_pending_and_a_retry_is_recognised(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2);

        $pending = $this->closeByAi($orderId)->assertStatus(422);
        $this->assertStringContainsString('falta el diagnóstico de 2 vientres', (string) $pending->json('message'));
        $this->assertStringContainsString($cows[0]->identification, (string) $pending->json('message'));

        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated()->assertJsonPath('data.ai_close_blocker', null);

        $this->closeByAi($orderId)
            ->assertCreated()
            ->assertJsonPath('data.status', 'SUCCESS')
            ->assertJsonPath('already_closed', false);
        $this->assertEqualsWithDelta(50.0, (float) ServiceOrder::find($orderId)->final_pregnancy_rate, 0.01);
        // Nothing said about the empties: they stay in the service batch.
        $this->assertSame($this->rodeo->id, $cows[1]->fresh()->batch_id);

        $this->closeByAi($orderId)->assertOk()->assertJsonPath('already_closed', true);
        $close = DB::table('ai_client_writes')->where('action', 'service_order.close')->get();
        $this->assertCount(1, $close);
        $this->assertSame(['service_order', $orderId, $this->codeOf($orderId)], [$close[0]->subject_type, (int) $close[0]->subject_id, $close[0]->subject_label]);
    }

    public function test_the_preview_names_what_is_pending_and_what_must_be_decided(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(3);
        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated();

        $preview = $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/closing-preview")->assertOk();

        $preview->assertJsonPath('data.needs_bull_decision', true);
        $preview->assertJsonPath('data.bulls_in_batch.0.identification', $bull->identification);
        $preview->assertJsonPath('data.bull_actions', ['MOVE_NOW', 'SCHEDULE', 'STAY']);
        $preview->assertJsonPath('data.pending.0.identification', $cows[2]->identification);
        $preview->assertJsonPath('data.blocker', 'Falta el diagnóstico definitivo de 1 vientre.');
        $preview->assertJsonPath('data.empties_in_service_batch.0.identification', $cows[1]->identification);
        $this->assertCount(2, $preview->json('data.non_pregnant_in_service_batch'));
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_bulls_still_in_need_a_decision(): void
    {
        [$orderId, $cows] = $this->runningService(1);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])
            ->assertCreated()
            ->assertJsonPath('data.ai_close_blocker', null);

        $this->closeByAi($orderId)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Los toros siguen en el lote: indicá si se trasladan ahora, si se programa su traslado o si permanecen.');
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_bulls_move_now_and_the_empties_leave_with_a_declared_not_diagnosed(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(3);
        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated();

        $this->closeByAi($orderId, [
            'not_diagnosed' => [['female_caravan_id' => $cows[2]->id, 'reason' => 'NOT_GATHERED']],
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->bullPaddock->id,
            'empties_target_batch_id' => $this->empties->id,
        ])->assertCreated()->assertJsonPath('data.status', 'SUCCESS')->assertJsonPath('moved_female_count', 1);

        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame($this->empties->id, $cows[1]->fresh()->batch_id);
        // Without diagnosis is not an empty: she stays where she was.
        $this->assertSame($this->rodeo->id, $cows[2]->fresh()->batch_id);
        $this->assertSame('NOT_DIAGNOSED', $this->verdictOf($orderId, $cows[2]));
    }

    public function test_bulls_stay_and_the_non_pregnant_go_on_in_a_continuation_order(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(2);
        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated();

        $this->closeByAi($orderId, ['bull_action' => 'STAY'])
            ->assertStatus(422)
            ->assertJsonPath('message', '1 vientre(s) no preñado(s) quedarían con los toros: sacalos del lote o seguí el servicio en una orden de continuación.');

        $closed = $this->closeByAi($orderId, ['bull_action' => 'STAY', 'remaining_females_action' => 'CONTINUE_SERVICE'])->assertCreated();

        $this->assertNotNull($closed->json('continuation_order.code'));
        $this->assertSame($this->rodeo->id, $bull->fresh()->batch_id);
        $this->assertSame($this->rodeo->id, $cows[1]->fresh()->batch_id);
    }

    public function test_scheduled_bulls_issue_a_transfer_order_and_the_non_pregnant_leave(): void
    {
        [$orderId, $cows] = $this->runningService(2);
        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated();

        $closed = $this->closeByAi($orderId, [
            'bull_action' => 'SCHEDULE',
            'bull_destination_batch_id' => $this->bullPaddock->id,
            'scheduled_movement_date' => $this->day(0),
            'remaining_females_action' => 'MOVE_OUT',
            'remaining_females_target_batch_id' => $this->empties->id,
        ])->assertCreated();

        $this->assertNotNull($closed->json('transfer_order.code'));
        $this->assertSame($this->empties->id, $cows[1]->fresh()->batch_id);
    }

    public function test_decisions_that_make_no_sense_are_refused_before_closing(): void
    {
        [$orderId, $cows] = $this->runningService(1);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => false]])->assertCreated();

        $this->closeByAi($orderId, ['bull_action' => 'MOVE_NOW', 'bull_destination_batch_id' => $this->rodeo->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'El lote de destino de los toros no puede ser el lote de servicio.');
        $this->closeByAi($orderId, ['bull_action' => 'MOVE_NOW'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Indicá el lote al que van los toros.');
        $this->closeByAi($orderId, [
            'bull_action' => 'STAY', 'remaining_females_action' => 'MOVE_OUT',
            'remaining_females_target_batch_id' => $this->empties->id, 'empties_target_batch_id' => $this->empties->id,
        ])->assertStatus(422);

        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_an_order_without_bulls_takes_no_bull_decision(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        $this->closeByAi($orderId, ['bull_action' => 'STAY'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La orden no tiene toros en el lote: no hay nada que decidir sobre ellos.');
    }

    public function test_the_ai_connection_cannot_use_the_screen_routes_of_the_tacto(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);

        $this->callWith($this->mcpToken, 'POST', "/caravans/{$cows[0]->id}/gestation-diagnosis", [
            'service_order_id' => $orderId, 'is_pregnant' => true, 'diagnosis_date' => $this->day(0),
        ])->assertForbidden();
        $this->callWith($this->mcpToken, 'POST', "/service-orders/{$orderId}/close-diagnosis", ['closing_date' => $this->day(0)])
            ->assertForbidden();
    }

    public function test_the_diagnosis_read_names_the_order_and_whether_ai_can_close_it(): void
    {
        [$orderId] = $this->withdrawnService(1);

        $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/diagnosis")
            ->assertOk()
            ->assertJsonPath('code', $this->codeOf($orderId))
            ->assertJsonPath('batch_name', 'Rodeo Tacto IA')
            ->assertJsonPath('ai_close_blocker', 'Falta el diagnóstico definitivo de 1 vientre.');
    }

    /** @param list<array<string, mixed>> $diagnoses */
    private function dictate(int $orderId, array $diagnoses): TestResponse
    {
        return $this->callWith($this->mcpToken, 'POST', "/service-orders/{$orderId}/ai-diagnoses", ['diagnoses' => $diagnoses]);
    }

    /** @param array<string, mixed> $decisions */
    private function closeByAi(int $orderId, array $decisions = []): TestResponse
    {
        return $this->callWith($this->mcpToken, 'POST', "/service-orders/{$orderId}/ai-close", $decisions);
    }

    /** @return array{0: int, 1: list<Caravan>, 2: Caravan} */
    private function runningService(int $cows): array
    {
        $females = [];
        for ($i = 1; $i <= $cows; $i++) {
            $females[] = $this->cow(sprintf('TIA-%s-%02d', substr(uniqid(), -5), $i));
        }

        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', 'ANTHONY-TORO-TEST-004')
            ->firstOrFail();
        $bull->update(['batch_id' => $this->bullPaddock->id]);

        $response = $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => [$bull->id],
            'planned_start_date' => $this->day(-60),
            'service_type' => 'single',
            'is_controlled_service' => false,
        ])->assertStatus(201);

        return [(int) $response->json('id'), $females, $bull->fresh()];
    }

    /** @return array{0: int, 1: list<Caravan>} */
    private function withdrawnService(int $cows): array
    {
        [$orderId, $females] = $this->runningService($cows);

        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", [
            'withdrawal_date' => $this->day(-50),
            'default_destination_batch_id' => $this->bullPaddock->id,
        ])->assertStatus(200);

        return [$orderId, $females];
    }

    private function cow(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
        ]);
    }

    private function verdictOf(int $orderId, Caravan $cow): string
    {
        return (string) ServiceOrderFemale::where('service_order_id', $orderId)
            ->where('female_caravan_id', $cow->id)
            ->value('reproductive_status');
    }

    private function codeOf(int $orderId): string
    {
        return (string) ServiceOrder::find($orderId)->code;
    }

    private function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'is_active' => true,
            'activity_id' => $activityId,
        ]);
    }
}
