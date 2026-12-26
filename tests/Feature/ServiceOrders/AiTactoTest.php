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
        $response->assertJsonPath('data.orders.0.summary.pregnant', 1);
        $response->assertJsonPath('data.orders.0.summary.empty', 1);
        $response->assertJsonPath('data.orders.0.pending_if_closed_today', 1);
        $response->assertJsonPath('data.orders.0.ai_close_blocker', 'Falta el diagnóstico definitivo de 1 vientre.');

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
        ])->assertStatus(422)
            ->assertJsonPath('message', "No se registró ningún tacto: «AJENA-01» no es un vientre de la orden {$this->codeOf($orderId)}.")
            ->assertJsonPath('data.recorded', false)
            ->assertJsonPath('data.problems.0.kind', 'NOT_FOUND');
        $this->assertSame(0, DB::table('ai_client_writes')->count());

        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_after_the_bulls_left_an_empty_stays_unless_the_user_says_where_she_goes(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2);

        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => false],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false, 'empty_destination_batch_id' => $this->empties->id],
        ])->assertCreated()->assertJsonPath('data.results.0.leaves', false);

        $this->assertSame($this->rodeo->id, $cows[0]->fresh()->batch_id);
        $this->assertSame($this->empties->id, $cows[1]->fresh()->batch_id);
    }

    public function test_checking_tells_what_recording_would_do_and_writes_nothing(): void
    {
        [$orderId, $cows] = $this->withdrawnService(3, numbered: true);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();
        $traces = DB::table('ai_client_writes')->count();

        $response = $this->send(['dry_run' => true, 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => false],
            ['caravan' => $this->numberOf($cows[1]), 'is_pregnant' => true, 'gestation_months' => 2],
            ['caravan' => $cows[2]->identification, 'is_pregnant' => true, 'gestation_months' => 9],
        ]])->assertOk();

        $response->assertJsonPath('data.dry_run', true);
        $response->assertJsonPath('data.recorded', false);
        $response->assertJsonPath('data.problems', []);
        // Same day, another verdict: it would replace the one recorded this morning.
        $response->assertJsonPath('data.results.0.effect', 'REPLACES');
        $response->assertJsonPath('data.results.0.previous_verdict', 'PREGNANT');
        // The number alone found her: shown as found by number, so the user confirms the tag.
        $response->assertJsonPath('data.results.1.match', 'NUMBER');
        $response->assertJsonPath('data.results.1.identification', $cows[1]->identification);
        $response->assertJsonPath('data.results.1.effect', 'NEW');
        $response->assertJsonPath('data.results.1.order_code', $this->codeOf($orderId));
        // Nine months put the conception before the service: warned while checking.
        $this->assertNotEmpty($response->json('data.results.2.conception_warning'));
        $response->assertJsonPath('data.orders.0.dictated', 3);
        $response->assertJsonPath('data.orders.0.pregnant', 2);
        $response->assertJsonPath('data.orders.0.summary.pregnant', 2);

        // Nothing changed and nothing was traced.
        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[0]));
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[1]));
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[2]));
        $this->assertSame(1, ServiceOrderFemaleDiagnosis::where('service_order_id', $orderId)->count());
        $this->assertSame(0, DB::table('service_order_incidents')->where('service_order_id', $orderId)->count());
        $this->assertSame($traces, DB::table('ai_client_writes')->count());
    }

    public function test_recording_takes_only_full_tags_the_user_confirmed(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2, numbered: true);

        $this->send(['service_order_id' => $orderId, 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => true],
            ['caravan' => $this->numberOf($cows[1]), 'is_pregnant' => false],
        ]])->assertStatus(422)
            ->assertJsonPath('data.problems.0.kind', 'NUMBER_TO_CONFIRM')
            ->assertJsonPath('data.problems.0.options.0.identification', $cows[1]->identification)
            ->assertJsonPath('data.results', []);

        // All or nothing: the full tag of the first one was not recorded either.
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_without_an_order_the_tag_tells_it(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1, numbered: true);

        $this->send(['diagnoses' => [['caravan' => $cows[0]->identification, 'is_pregnant' => true]]])
            ->assertCreated()
            ->assertJsonPath('data.recorded', true)
            ->assertJsonPath('data.results.0.order_code', $this->codeOf($orderId))
            ->assertJsonPath('data.orders.0.batch_name', 'Rodeo Tacto IA');

        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_a_tag_in_doubt_is_asked_with_its_options(): void
    {
        [$orderId, $cows] = $this->withdrawnService(3, numbered: true);
        $prefix = substr($this->numberOf($cows[0]), 0, -1);

        $response = $this->send(['service_order_id' => $orderId, 'dry_run' => true, 'diagnoses' => [
            ['caravan' => $prefix, 'is_pregnant' => true],
            ['caravan' => 'NADIE-0001', 'is_pregnant' => false],
            ['caravan' => $cows[2]->identification, 'is_pregnant' => true],
            ['caravan' => $cows[2]->identification, 'is_pregnant' => false],
        ]])->assertOk();

        $response->assertJsonPath('data.problems.0.kind', 'AMBIGUOUS');
        $this->assertCount(3, $response->json('data.problems.0.options'));
        $response->assertJsonPath('data.problems.1.kind', 'NOT_FOUND');
        $response->assertJsonPath('data.problems.2.kind', 'DUPLICATE');
        // The rows without doubt are still checked, so the user sees everything at once.
        $response->assertJsonPath('data.results.0.identification', $cows[2]->identification);
    }

    public function test_the_rest_pregnant_covers_every_vientre_still_unchecked(): void
    {
        [$orderId, $cows] = $this->withdrawnService(4, numbered: true);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => false]])->assertCreated();

        // "La 2 vacía, el resto preñadas": checked first, the order told by the tag.
        $body = ['rest_pregnant' => true, 'diagnoses' => [['caravan' => $cows[1]->identification, 'is_pregnant' => false]]];
        $this->send(['dry_run' => true] + $body)->assertOk()
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.orders.0.dictated', 3)
            ->assertJsonPath('data.orders.0.rest', 2)
            ->assertJsonPath('data.orders.0.pregnant', 2)
            ->assertJsonPath('data.results.1.match', 'REST');
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[2]));

        $this->send($body)->assertCreated()->assertJsonPath('data.orders.0.summary.unchecked', 0);

        // The empty recorded before is not swept in: only the vientres still sin tactar.
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[0]));
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[1]));
        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[2]));
        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[3]));
    }

    public function test_the_rest_pregnant_alone_asks_the_batch_when_several_tactos_are_open(): void
    {
        // Another open tacto on another batch: "el resto" alone could be of either.
        $rodeo = $this->rodeo;
        $this->rodeo = $this->batch('Rodeo Tacto IA 2', (int) $rodeo->activity_id);
        $this->withdrawnService(1, bullTag: 'ANTHONY-TORO-TEST-005');
        $this->rodeo = $rodeo;
        [$orderId, $cows] = $this->withdrawnService(3);

        $this->send(['dry_run' => true, 'rest_pregnant' => true])->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'REST_NEEDS_ORDER')
            ->assertJsonPath('data.results', []);

        $this->send(['service_order_id' => $orderId, 'rest_pregnant' => true])->assertCreated()
            ->assertJsonPath('data.orders.0.code', $this->codeOf($orderId))
            ->assertJsonPath('data.orders.0.rest', 3);

        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[2]));
    }

    public function test_months_a_tacto_cannot_tell_are_asked_back_not_rounded(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2);
        $body = ['service_order_id' => $orderId, 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => true, 'gestation_months' => 0.3],
            ['caravan' => $cows[1]->identification, 'is_pregnant' => true, 'gestation_months' => 3],
        ]];

        $this->send(['dry_run' => true] + $body)->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'MONTHS_OUT_OF_RANGE')
            ->assertJsonPath('data.problems.0.said', $cows[0]->identification)
            ->assertJsonPath('data.results.0.identification', $cows[1]->identification);

        $this->send($body)->assertStatus(422)->assertJsonPath('data.problems.0.kind', 'MONTHS_OUT_OF_RANGE');
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[1]));
    }

    public function test_a_dictation_needs_a_vientre_or_the_rest(): void
    {
        $this->send(['diagnoses' => []])->assertStatus(422)->assertJsonValidationErrors('diagnoses');
    }

    public function test_a_rule_refused_while_checking_is_a_problem_of_that_row(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2, numbered: true);

        $this->send(['service_order_id' => $orderId, 'dry_run' => true, 'diagnosis_date' => $this->day(-90), 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => true],
        ]])->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'REJECTED')
            ->assertJsonPath('data.problems.0.said', $cows[0]->identification);
    }

    public function test_with_the_bulls_in_an_empty_is_recorded_only_if_she_leaves(): void
    {
        [$orderId, $cows] = $this->runningService(2, numbered: true);

        // Checking: an empty staying with the bulls is a doubt of its own kind.
        $this->send(['dry_run' => true, 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => false],
        ]])->assertOk()
            ->assertJsonPath('data.problems.0.kind', 'EMPTY_NEEDS_EXIT')
            ->assertJsonPath('data.results', []);

        // Leaving to a batch the user named: final, moved, her service over.
        $response = $this->send(['diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => false, 'empty_destination_batch_id' => $this->empties->id],
            ['caravan' => $cows[1]->identification, 'is_pregnant' => true],
        ]])->assertCreated();

        $response->assertJsonPath('data.results.0.leaves', true);
        $response->assertJsonPath('data.results.0.is_provisional_empty', false);
        $response->assertJsonPath('data.results.0.current_batch_name', 'Vacías Tacto IA');
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[0]));
        $this->assertSame($this->empties->id, $cows[0]->fresh()->batch_id);
        $this->assertNotNull(ServiceOrderFemale::where('service_order_id', $orderId)
            ->where('female_caravan_id', $cows[0]->id)->value('exposed_until'));
    }

    public function test_the_screen_follows_the_same_rule_but_the_closing_decides_by_itself(): void
    {
        [$orderId, $cows] = $this->runningService(1);

        $this->apiAs('POST', "/caravans/{$cows[0]->id}/gestation-diagnosis", [
            'service_order_id' => $orderId, 'is_pregnant' => false, 'diagnosis_date' => $this->day(0),
        ])->assertStatus(422);
        $this->assertSame('UNCHECKED', $this->verdictOf($orderId, $cows[0]));

        // Closing in service with the bulls staying: the empty goes with the closing decisions.
        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => $this->day(0),
            'diagnoses' => [['caravan_id' => $cows[0]->id, 'is_pregnant' => false]],
            'bull_action' => 'STAY',
            'remaining_females_action' => 'MOVE_OUT',
            'remaining_females_target_batch_id' => $this->empties->id,
        ])->assertSuccessful();
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_an_empty_scanned_too_early_is_suggested_for_a_recheck(): void
    {
        // Bulls out at day -50: an empty is trusted from day -5 (45 days later).
        [$orderId, $cows] = $this->withdrawnService(3, numbered: true);

        $checked = $this->send(['service_order_id' => $orderId, 'dry_run' => true, 'diagnosis_date' => $this->day(-10), 'diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => false],
        ]])->assertOk();
        $checked->assertJsonPath('data.results.0.is_empty_to_confirm', true);
        $checked->assertJsonPath('data.results.0.empty_confirm_from', $this->day(-5));

        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => false]]); // today: trusted
        $this->send(['service_order_id' => $orderId, 'diagnosis_date' => $this->day(-10), 'diagnoses' => [
            ['caravan' => $cows[1]->identification, 'is_pregnant' => false],
        ]])->assertCreated();

        // Final and in the rate, but suggested for a re-check; the closing is not held.
        $detail = $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/diagnosis")->assertOk();
        $detail->assertJsonPath('summary.empty', 2);
        $detail->assertJsonPath('summary.empty_to_confirm', 1);
        $detail->assertJsonPath('summary.empty_to_confirm_ready', 1);
        $this->assertSame([$cows[1]->id], $detail->json('summary.empty_to_confirm_female_ids'));

        $this->callWith($this->mcpToken, 'GET', '/service-orders/empties-to-confirm')->assertOk()
            ->assertJsonPath('data.0.identification', $cows[1]->identification)
            ->assertJsonPath('data.0.code', $this->codeOf($orderId))
            ->assertJsonPath('data.0.confirm_from', $this->day(-5))
            ->assertJsonPath('data.0.ready', true);

        $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/closing-preview")->assertOk()
            ->assertJsonPath('data.empties_to_confirm.0.identification', $cows[1]->identification);

        // Scanned empty again once it can be trusted: confirmed.
        $this->dictate($orderId, [['caravan_id' => $cows[1]->id, 'is_pregnant' => false]])->assertCreated();
        $this->callWith($this->mcpToken, 'GET', '/service-orders/empties-to-confirm')->assertOk()->assertJsonPath('data', []);
    }

    public function test_an_empty_that_leaves_the_bulls_is_to_confirm_45_days_later(): void
    {
        [$orderId, $cows] = $this->runningService(1, numbered: true);

        $this->send(['diagnoses' => [
            ['caravan' => $cows[0]->identification, 'is_pregnant' => false, 'empty_destination_batch_id' => $this->empties->id],
        ]])->assertCreated()
            ->assertJsonPath('data.results.0.is_empty_to_confirm', true)
            ->assertJsonPath('data.results.0.empty_confirm_from', $this->day(45));

        $this->callWith($this->mcpToken, 'GET', '/service-orders/empties-to-confirm')->assertOk()
            ->assertJsonPath('data.0.ready', false);
    }

    public function test_withdrawing_the_bulls_suggests_their_origin_and_writes_nothing_while_checking(): void
    {
        [$orderId, , $bull] = $this->runningService(1);

        // The bull alone tells the order; he came from the bull paddock, so he goes back there.
        $this->withdraw(['bull' => $bull->identification, 'dry_run' => true])->assertOk()
            ->assertJsonPath('data.recorded', false)
            ->assertJsonPath('data.code', $this->codeOf($orderId))
            ->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.bulls.0.identification', $bull->identification)
            ->assertJsonPath('data.bulls.0.source', 'ORIGIN')
            ->assertJsonPath('data.bulls.0.destination_batch_name', 'Torada Tacto IA')
            ->assertJsonPath('data.suggested_diagnosis_date', $this->day(45));

        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame(0, DB::table('ai_client_writes')->where('action', 'service_order.bulls_withdraw')->count());
    }

    public function test_withdrawing_the_bulls_to_a_batch_said_keeps_the_order_open_for_the_tacto(): void
    {
        [$orderId, , $bull] = $this->runningService(1);

        $this->withdraw(['service_order_id' => $orderId, 'destination_batch_id' => $this->empties->id])->assertCreated()
            ->assertJsonPath('data.recorded', true)
            ->assertJsonPath('data.bulls.0.source', 'FOR_ALL');

        $this->assertSame('BULLS_WITHDRAWN', ServiceOrder::find($orderId)->status);
        $this->assertSame($this->empties->id, $bull->fresh()->batch_id);
        $this->assertSame(1, DB::table('ai_client_writes')->where('action', 'service_order.bulls_withdraw')->count());

        // A second call finds nothing to withdraw.
        $this->withdraw(['service_order_id' => $orderId])->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'ya se retiraron'));
    }

    public function test_a_bull_cannot_stay_in_the_service_batch(): void
    {
        [$orderId, , $bull] = $this->runningService(1);

        $this->withdraw(['service_order_id' => $orderId, 'bull_destinations' => [
            ['bull' => $bull->identification, 'destination_batch_id' => $this->rodeo->id],
        ]])->assertStatus(422)->assertJsonPath('data.problems.0.kind', 'NEEDS_DESTINATION');

        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_closes_once_nothing_is_pending_and_a_retry_is_recognised(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2);

        $pending = $this->closeByAi($orderId)->assertStatus(422);
        $this->assertStringContainsString('Faltan pendientes', (string) $pending->json('message'));
        $this->assertStringContainsString($cows[0]->identification, (string) $pending->json('message'));
        $this->assertSame([$cows[0]->identification, $cows[1]->identification], $pending->json('data.pending_unnamed'));

        $this->dictate($orderId, [
            ['caravan_id' => $cows[0]->id, 'is_pregnant' => true],
            ['caravan_id' => $cows[1]->id, 'is_pregnant' => false],
        ])->assertCreated()->assertJsonPath('data.orders.0.ai_close_blocker', null);

        $this->closeByAi($orderId)
            ->assertCreated()
            ->assertJsonPath('data.closed', true)
            ->assertJsonPath('data.already_closed', false)
            ->assertJsonPath('data.after.final_rate', 50);
        $this->assertEqualsWithDelta(50.0, (float) ServiceOrder::find($orderId)->final_pregnancy_rate, 0.01);
        // Nothing said about the empties: they stay in the service batch.
        $this->assertSame($this->rodeo->id, $cows[1]->fresh()->batch_id);

        $this->closeByAi($orderId)->assertOk()->assertJsonPath('data.already_closed', true);
        $close = DB::table('ai_client_writes')->where('action', 'service_order.close')->get();
        $this->assertCount(1, $close);
        $this->assertSame(['service_order', $orderId, $this->codeOf($orderId)], [$close[0]->subject_type, (int) $close[0]->subject_id, $close[0]->subject_label]);
    }

    public function test_an_ai_closing_before_the_last_tacto_is_told_from_the_preview_on(): void
    {
        [$orderId, $cows] = $this->withdrawnService(1);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();
        $before = $this->day(-3);
        $told = 'no puede ser anterior al último tacto';

        $preview = $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/closing-preview?closing_date={$before}")->assertOk();
        $this->assertStringContainsString($told, (string) $preview->json('data.blocker'));

        $refused = $this->closeByAi($orderId, ['closing_date' => $before])->assertStatus(422);
        $this->assertStringContainsString($told, (string) $refused->json('data.problems.0.message'));
        $this->assertSame('BULLS_WITHDRAWN', ServiceOrder::findOrFail($orderId)->status);
    }

    public function test_the_preview_names_what_is_pending_and_what_must_be_decided(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(3);
        // With the bulls in, only the pregnant are dictated: the rest are stated at the closing.
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        $preview = $this->callWith($this->mcpToken, 'GET', "/service-orders/{$orderId}/closing-preview")->assertOk();

        $preview->assertJsonPath('data.needs_bull_decision', true);
        $preview->assertJsonPath('data.bulls_in_batch.0.identification', $bull->identification);
        $preview->assertJsonPath('data.bull_actions', ['MOVE_NOW', 'SCHEDULE', 'STAY']);
        $preview->assertJsonPath('data.pending.0.identification', $cows[1]->identification);
        $preview->assertJsonPath('data.blocker', 'Falta el diagnóstico definitivo de 2 vientres.');
        $preview->assertJsonPath('data.empties_in_service_batch', []);
        $this->assertCount(2, $preview->json('data.non_pregnant_in_service_batch'));
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_bulls_still_in_need_a_decision(): void
    {
        [$orderId, $cows] = $this->runningService(1);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])
            ->assertCreated()
            ->assertJsonPath('data.orders.0.ai_close_blocker', null);

        $this->closeByAi($orderId)
            ->assertStatus(422)
            ->assertJsonPath('data.missing', ['BULLS'])
            ->assertJsonPath('message', 'No se cerró la orden: Los toros siguen en el lote: falta decidir qué pasa con ellos.');
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_bulls_move_now_and_the_empties_leave_with_a_declared_not_diagnosed(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(3);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        $this->closeByAi($orderId, [
            'empties' => [$cows[1]->id],
            'not_diagnosed' => [['female_caravan_id' => $cows[2]->id, 'reason' => 'NOT_GATHERED']],
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->bullPaddock->id,
            'empties_target_batch_id' => $this->empties->id,
        ])->assertCreated()->assertJsonPath('data.closed', true)->assertJsonPath('data.moved_female_count', 1);

        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame('EMPTY', $this->verdictOf($orderId, $cows[1]));
        $this->assertSame($this->empties->id, $cows[1]->fresh()->batch_id);
        // Without diagnosis is not an empty: she stays where she was.
        $this->assertSame($this->rodeo->id, $cows[2]->fresh()->batch_id);
        $this->assertSame('NOT_DIAGNOSED', $this->verdictOf($orderId, $cows[2]));
    }

    public function test_bulls_stay_and_the_non_pregnant_go_on_in_a_continuation_order(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(2);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        $this->closeByAi($orderId, ['bull_action' => 'STAY', 'empties' => [$cows[1]->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', '1 vientre(s) no preñado(s) quedarían con los toros: sacalos del lote o seguí el servicio en una orden de continuación.');

        $closed = $this->closeByAi($orderId, [
            'bull_action' => 'STAY', 'empties' => [$cows[1]->id], 'remaining_females_action' => 'CONTINUE_SERVICE',
        ])->assertCreated();

        $this->assertNotNull($closed->json('data.continuation_order'));
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
        $this->assertSame($this->rodeo->id, $cows[1]->fresh()->batch_id);
    }

    public function test_scheduled_bulls_issue_a_transfer_order_and_the_non_pregnant_leave(): void
    {
        [$orderId, $cows] = $this->runningService(2);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        $closed = $this->closeByAi($orderId, [
            'empties' => [$cows[1]->id],
            'bull_action' => 'SCHEDULE',
            'bull_destination_batch_id' => Batch::create(['company_id' => $this->company->id, 'name' => 'Toros Venta IA', 'is_active' => true, 'activity_id' => $this->rodeo->activity_id])->id,
            'scheduled_movement_date' => $this->day(0),
            'remaining_females_action' => 'MOVE_OUT',
            'remaining_females_target_batch_id' => $this->empties->id,
        ])->assertCreated();

        $this->assertNotNull($closed->json('data.transfer_order'));
        $this->assertSame($this->empties->id, $cows[1]->fresh()->batch_id);
    }

    public function test_decisions_that_make_no_sense_are_refused_before_closing(): void
    {
        [$orderId] = $this->runningService(1);

        $refused = $this->closeByAi($orderId, ['bull_action' => 'MOVE_NOW', 'bull_destination_batch_id' => $this->rodeo->id])
            ->assertStatus(422);
        // Told together with what is still pending.
        $this->assertStringContainsString('El lote de destino de los toros no puede ser un lote del servicio.', (string) $refused->json('message'));
        $this->assertStringContainsString('Faltan pendientes', (string) $refused->json('message'));
        $this->closeByAi($orderId, [
            'bull_action' => 'STAY', 'remaining_females_action' => 'MOVE_OUT',
            'remaining_females_target_batch_id' => $this->empties->id, 'empties_target_batch_id' => $this->empties->id,
        ])->assertStatus(422);

        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
    }

    public function test_the_closing_is_checked_first_with_tags_said_by_their_number(): void
    {
        [$orderId, $cows, $bull] = $this->runningService(3, numbered: true);
        $this->dictate($orderId, [['caravan_id' => $cows[0]->id, 'is_pregnant' => true]])->assertCreated();

        // Only one pending named, and nothing said about the bull: the check tells what is missing.
        $checked = $this->closeByAi($orderId, ['dry_run' => true, 'empties' => [$this->numberOf($cows[1])]])->assertOk();
        $checked->assertJsonPath('data.closed', false);
        $checked->assertJsonPath('data.resolved.0.identification', $cows[1]->identification);
        $checked->assertJsonPath('data.pending_unnamed', [$cows[2]->identification]);
        $checked->assertJsonPath('data.missing', ['PENDING', 'BULLS']);
        // The bull would go back to the batch he came from.
        $checked->assertJsonPath('data.bulls.0.identification', $bull->identification);
        $checked->assertJsonPath('data.bulls.0.source', 'ORIGIN');
        $checked->assertJsonPath('data.bulls.0.destination_batch_name', 'Torada Tacto IA');

        // Everything said: the check runs the closing and rolls it back.
        $ready = $this->closeByAi($orderId, ['dry_run' => true, 'bull_action' => 'MOVE_NOW',
            'empties' => [$this->numberOf($cows[1])],
            'not_diagnosed' => [['caravan' => $this->numberOf($cows[2]), 'reason' => 'NOT_FOUND']],
        ])->assertOk();
        $ready->assertJsonPath('data.ready', true);
        $ready->assertJsonPath('data.after.pregnant', 1);
        $ready->assertJsonPath('data.after.empty', 1);
        $ready->assertJsonPath('data.after.not_diagnosed', 1);
        $this->assertSame('APPROVED', ServiceOrder::find($orderId)->status);
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);

        // Recording takes the full tags only; with them it closes and the bull goes back to his origin.
        $this->closeByAi($orderId, ['bull_action' => 'MOVE_NOW', 'empties' => [$this->numberOf($cows[1])],
            'not_diagnosed' => [['caravan' => $cows[2]->identification, 'reason' => 'NOT_FOUND']],
        ])->assertStatus(422);
        $this->closeByAi($orderId, ['bull_action' => 'MOVE_NOW', 'empties' => [$cows[1]->identification],
            'not_diagnosed' => [['caravan' => $cows[2]->identification, 'reason' => 'NOT_FOUND']],
        ])->assertCreated()->assertJsonPath('data.closed', true);
        $this->assertSame('SUCCESS', ServiceOrder::find($orderId)->status);
        $this->assertSame($this->bullPaddock->id, $bull->fresh()->batch_id);
    }

    public function test_pregnant_vientres_said_at_the_closing_are_recorded_with_it(): void
    {
        [$orderId, $cows] = $this->withdrawnService(2, numbered: true);

        $this->closeByAi($orderId, ['dry_run' => true, 'pregnant' => [$this->numberOf($cows[0])], 'empties' => [$this->numberOf($cows[1])]])
            ->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.after.pregnant', 1);
        $this->closeByAi($orderId, ['pregnant' => [$cows[0]->identification], 'empties' => [$cows[1]->identification]])
            ->assertCreated()->assertJsonPath('data.after.final_rate', 50);
        $this->assertSame('PREGNANT', $this->verdictOf($orderId, $cows[0]));
    }

    public function test_the_rest_not_found_covers_every_pending_vientre_not_named(): void
    {
        [$orderId, $cows] = $this->withdrawnService(3, numbered: true);

        $this->closeByAi($orderId, ['dry_run' => true, 'empties' => [$this->numberOf($cows[0])], 'rest_not_diagnosed_reason' => 'NOT_FOUND'])
            ->assertOk()
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.pending_unnamed', [])
            ->assertJsonPath('data.after.not_diagnosed', 2)
            ->assertJsonPath('data.resolved.1.said', 'resto');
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
        // The tests name each vientre by id; the AI client sends the full tag the user confirmed.
        $byTag = array_map(function (array $row): array {
            $row['caravan'] = (string) Caravan::find($row['caravan_id'])->identification;
            unset($row['caravan_id']);

            return $row;
        }, $diagnoses);

        return $this->send(['service_order_id' => $orderId, 'diagnoses' => $byTag]);
    }

    /** @param array<string, mixed> $body */
    private function withdraw(array $body): TestResponse
    {
        return $this->callWith($this->mcpToken, 'POST', '/service-orders/ai-withdraw-bulls', $body);
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): TestResponse
    {
        return $this->callWith($this->mcpToken, 'POST', '/service-orders/ai-diagnoses', $body);
    }

    /** @param array<string, mixed> $decisions vientres by id (tests) or tag (as an AI client sends them) */
    private function closeByAi(int $orderId, array $decisions = []): TestResponse
    {
        $tag = static fn ($value): string => is_int($value) ? (string) Caravan::find($value)->identification : (string) $value;
        if (isset($decisions['empties'])) {
            $decisions['empties'] = array_map($tag, $decisions['empties']);
        }
        if (isset($decisions['not_diagnosed'])) {
            $decisions['not_diagnosed'] = array_map(static function (array $row) use ($tag): array {
                if (isset($row['female_caravan_id'])) {
                    $row['caravan'] = $tag((int) $row['female_caravan_id']);
                    unset($row['female_caravan_id']);
                }

                return $row;
            }, $decisions['not_diagnosed']);
        }

        return $this->callWith($this->mcpToken, 'POST', "/service-orders/{$orderId}/ai-close", $decisions);
    }

    /** @return array{0: int, 1: list<Caravan>, 2: Caravan} */
    private function runningService(int $cows, bool $numbered = false, string $bullTag = 'ANTHONY-TORO-TEST-004'): array
    {
        // Numbered: tags like ZQ-48731, whose number alone identifies them (as dictated at the chute).
        $base = random_int(1000, 9000) * 10;
        $females = [];
        for ($i = 1; $i <= $cows; $i++) {
            $females[] = $this->cow($numbered ? sprintf('ZQ-%d', $base + $i) : sprintf('TIA-%s-%02d', substr(uniqid(), -5), $i));
        }

        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $bullTag)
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
    private function withdrawnService(int $cows, bool $numbered = false, string $bullTag = 'ANTHONY-TORO-TEST-004'): array
    {
        [$orderId, $females] = $this->runningService($cows, $numbered, $bullTag);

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

    /** What an operator says at the chute: the number, without the prefix. */
    private function numberOf(Caravan $cow): string
    {
        return substr((string) $cow->identification, 3);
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
