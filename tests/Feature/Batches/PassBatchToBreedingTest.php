<?php

declare(strict_types=1);

namespace Tests\Feature\Batches;

use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ServiceOrders\ServiceFieldTestCase;

/** The notice «preñadas en un lote de Recría», «Pasar a Cría» from the batch and the three states. */
class PassBatchToBreedingTest extends ServiceFieldTestCase
{
    private Batch $heifers;
    /** @var list<int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $heifer = (int) AnimalCategory::updateOrCreate(['code' => 'VAQUILLONA'], ['name' => 'Vaquillona', 'sex' => 'H', 'is_active' => true, 'is_reproductive' => true])->id;
        $this->heifers = $this->batch('Vaquillonas compradas', $this->recria, $this->paddock('Este'), 4);
        $this->ids = $this->femaleIds($this->heifers);
        Caravan::whereIn('id', $this->ids)->update(['category_id' => $heifer, 'batch_assigned_at' => $this->day(-20)]);
    }

    public function test_the_notice_counts_the_pregnant_and_goes_away_when_they_pass(): void
    {
        $this->assertSame([], $this->alerts());
        $this->pregnant($this->ids[0], $this->ids[1], $this->ids[2]);

        $alert = $this->alerts()[0];
        $this->assertSame(['BREEDING_PENDING', 'warning', '3 preñadas en un lote de Recría'], [$alert['type'], $alert['severity'], $alert['message']]);
        $this->assertSame(['kind' => 'breeding_step', 'id' => $this->heifers->id, 'code' => null], $alert['link']);

        $this->pass(['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición', 'caravan_ids' => [$this->ids[0], $this->ids[1]], 'rest' => 'FOR_SALE', 'to_replacement' => true])
            ->assertStatus(201)
            ->assertJsonPath('data.message', '2 pasaron de Vaquillonas compradas a Primera parición, en Cría. 1 preñada queda en Vaquillonas compradas para venta.');

        // The one for sale is only told, and can still be passed.
        $this->assertSame([['KEPT_FOR_SALE', '1 preñada para venta', null]], array_map(static fn (array $a): array => [$a['type'], $a['message'], $a['link']], $this->alerts()));
        $question = $this->question();
        $this->assertSame([[$this->ids[2], true]], array_map(static fn (array $f): array => [$f['caravan_id'], $f['for_sale']], $question['females']));
        $this->assertSame([['batch_id' => $this->heifers->id, 'batch_name' => 'Vaquillonas compradas', 'pregnant' => 0, 'calved' => 0, 'for_sale' => 1]], $this->apiAs('GET', '/batches/breeding-pending')->assertOk()->json('data'));
        $target = Batch::where('name', 'Primera parición')->sole();
        $this->pass(['answer' => 'EXISTING_BATCH', 'target_batch_id' => $target->id, 'to_replacement' => false])->assertStatus(201);
        $this->assertSame([], $this->alerts());
        $this->assertNull($this->question());
    }

    public function test_the_ones_of_an_open_service_wait_for_its_closing(): void
    {
        $orderId = (int) $this->start($this->heifers, day: -15, decisions: $this->answer("heifers:{$this->heifers->id}", 'DECIDE_LATER'))->assertSuccessful()->json('id');
        $this->pregnant($this->ids[0]);
        CaravanGestation::where('caravan_id', $this->ids[0])->update(['service_order_id' => $orderId]);

        $this->assertNotContains('BREEDING_PENDING', array_column($this->alerts(), 'type'));
        $this->assertNull($this->question());
    }

    public function test_the_ones_that_calved_there_pass_with_their_calf(): void
    {
        $calf = $this->female($this->heifers, 'CRIA-1', ['category_id' => AnimalCategory::where('code', 'TERNERO')->value('id')]);
        CaravanLineage::create(['caravan_id' => $calf->id, 'mother_id' => $this->ids[0], 'birth_date' => $this->day(-5), 'is_nursing' => true]);
        $this->pregnant($this->ids[1]);

        $this->assertSame('1 preñada y 1 parida con cría al pie en un lote de Recría', $this->alerts()[0]['message']);
        $answer = ['answer' => 'NEW_BATCH', 'new_batch_name' => 'Paridas', 'to_replacement' => true];

        $this->pass(['date' => $this->day(-6)] + $answer)->assertStatus(422)->assertJsonValidationErrors("breeding_steps.{$this->heifers->id}.date");
        $this->pass(['date' => $this->day(-4)] + $answer)->assertStatus(201);
        $this->assertSame([$this->ids[0], $this->ids[1], $calf->id], $this->femaleIds(Batch::where('name', 'Paridas')->sole()));
    }

    public function test_a_calf_without_tag_passes_with_her_and_goes_back_with_her(): void
    {
        $calf = Caravan::create(['company_id' => $this->company->id, 'batch_id' => $this->heifers->id, 'identification' => null, 'sex' => 'H', 'teeth' => 0]);
        CaravanLineage::create(['caravan_id' => $calf->id, 'mother_id' => $this->ids[0], 'birth_date' => $this->day(-5), 'is_nursing' => true]);
        $this->pregnant($this->ids[1]);

        $step = $this->pass(['date' => $this->day(-4), 'answer' => 'NEW_BATCH', 'new_batch_name' => 'Paridas', 'to_replacement' => true])
            ->assertStatus(201)
            ->assertJsonPath('data.message', '2 pasaron de Vaquillonas compradas a Paridas, en Cría. 1 cría sigue sin caravana.')
            ->json('data');
        $target = Batch::where('name', 'Paridas')->sole();
        $this->assertSame($target->id, (int) $calf->fresh()->batch_id);
        $this->assertCount(1, $this->apiAs('GET', "/batches/{$target->id}/untagged-calves")->assertOk()->json('data'));

        $this->apiAs('POST', "/breeding-steps/{$step['step_id']}/void", ['reason' => 'Me equivoqué de lote'])->assertOk();
        $this->assertSame($this->heifers->id, (int) $calf->fresh()->batch_id);
        $this->assertTrue((bool) CaravanLineage::where('caravan_id', $calf->id)->value('is_nursing'));
    }

    public function test_the_day_is_neither_future_nor_before_they_entered(): void
    {
        $this->pregnant($this->ids[0]);
        $answer = ['answer' => 'WHOLE_BATCH', 'to_replacement' => true];

        foreach ([$this->day(1) => 'futura', $this->day(-21) => 'entró al lote'] as $date => $said) {
            $errors = $this->pass(['date' => $date] + $answer)->assertStatus(422)->json('errors');
            $this->assertStringContainsString($said, $errors["breeding_steps.{$this->heifers->id}.date"][0]);
        }
        $this->pass(['date' => $this->day(-20)] + $answer)->assertStatus(201)->assertJsonPath('data.message', 'Vaquillonas compradas pasó a Cría.');
        $this->assertSame($this->cria, (int) $this->heifers->fresh()->activity_id);
        $this->pass($answer)->assertStatus(422);
    }

    public function test_empty_and_without_diagnosis_are_told_apart_until_she_is_served_again(): void
    {
        $orderId = (int) $this->start($this->heifers, day: -15, decisions: $this->answer("heifers:{$this->heifers->id}", 'DECIDE_LATER'))->assertSuccessful()->json('id');
        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => $this->day(-2),
            'diagnoses' => array_map(fn (int $id): array => ['caravan_id' => $id, 'is_pregnant' => $id === $this->ids[0], 'gestation_months' => $id === $this->ids[0] ? 1 : null], array_slice($this->ids, 0, 3)),
            'not_diagnosed' => [['female_caravan_id' => $this->ids[3], 'reason' => 'NOT_FOUND']],
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->torada->id,
            'breeding_steps' => [['batch_id' => $this->heifers->id, 'answer' => 'LATER']],
        ])->assertSuccessful();

        $this->assertSame(['females' => 4, 'pregnant' => 1, 'empty' => 2, 'undiagnosed' => 1, 'overdue' => 0], $this->overview()['reproductive']);
        $rows = array_column($this->listed('EMPTY'), null, 'id');
        $this->assertSame([$this->ids[1], $this->ids[2]], array_keys($rows));
        $this->assertSame($this->day(-2), $rows[$this->ids[1]]['empty_tacto']['date']);
        $this->assertSame([$this->ids[3]], array_column($this->listed('UNDIAGNOSED'), 'id'));
        $this->assertSame([$this->ids[0]], array_column($this->listed('PREGNANT'), 'id'));

        // Served again: the tacto of before no longer says how she is.
        $again = $this->batch('Repaso', $this->cria);
        Caravan::whereKey($this->ids[1])->update(['batch_id' => $again->id]);
        $this->start($again, [self::BULL_2], day: -1, decisions: $this->answer("heifers:{$again->id}", 'DECIDE_LATER'))->assertSuccessful();
        $this->assertSame([$this->ids[2]], array_column($this->listed('EMPTY'), 'id'));
        $this->assertSame('UNDIAGNOSED', $this->apiAs('GET', "/caravans/summary?batch_id={$again->id}&sex=H")->json('data.0.gestation_status'));
    }

    private function pregnant(int ...$ids): void
    {
        foreach ($ids as $id) {
            CaravanGestation::create(['caravan_id' => $id, 'is_current' => true, 'start_date' => $this->day(-120)]);
        }
    }

    public function test_an_ai_client_asks_what_is_missing_checks_and_records_once(): void
    {
        $this->pregnant($this->ids[0], $this->ids[1]);
        $url = "/batches/{$this->heifers->id}/ai-breeding-step";
        $tag = (string) Caravan::find($this->ids[0])->identification;

        $asked = $this->apiAs('POST', $url, ['dry_run' => true])->assertOk()->json('data');
        $this->assertSame([false, 'Decí cómo pasan a Cría las preñadas de Vaquillonas compradas.'], [$asked['ready'], $asked['question']['missing']['answer']]);
        // Said the batch without its name, then a tag that is not one of them: nothing is invented.
        $this->assertArrayHasKey('new_batch_name', $this->apiAs('POST', $url, ['dry_run' => true, 'answer' => 'NEW_BATCH', 'to_replacement' => true])->json('data.question.missing'));
        $said = ['answer' => 'NEW_BATCH', 'new_batch_name' => 'Primera parición', 'caravans' => [$tag], 'rest' => 'LATER', 'to_replacement' => true];
        $this->assertStringContainsString('no es una de las preñadas', $this->apiAs('POST', $url, ['dry_run' => true, 'caravans' => ['NADIE-7']] + $said)->json('data.problems.0.message'));
        $this->apiAs('POST', $url, ['caravans' => ['NADIE-7']] + $said)->assertStatus(422);

        $check = $this->apiAs('POST', $url, ['dry_run' => true] + $said)->assertOk()->json('data');
        $this->assertSame([true, false, 1], [$check['ready'], $check['recorded'], $check['step']['passed']]);
        $this->assertCount(4, $this->femaleIds($this->heifers));
        $this->assertSame(0, DB::table('ai_client_writes')->count());

        $this->apiAs('POST', $url, $said)->assertStatus(201)->assertJsonPath('data.recorded', true);
        $this->assertCount(3, $this->femaleIds($this->heifers));
        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['batch.breeding_step', 'Vaquillonas compradas'], [$trace->action, $trace->subject_label]);
    }

    /** @param array<string, mixed> $answer */
    private function pass(array $answer): TestResponse
    {
        return $this->apiAs('POST', "/batches/{$this->heifers->id}/breeding-step", $answer);
    }

    /** @return array<string, mixed>|null */
    private function question(): ?array
    {
        return $this->apiAs('GET', "/batches/{$this->heifers->id}/breeding-step")->assertOk()->json('data');
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        return $this->apiAs('GET', "/batches/{$this->heifers->id}/overview")->assertOk()->json();
    }

    /** @return list<array<string, mixed>> without the unweighed ones, that are not about this */
    private function alerts(): array
    {
        return array_values(array_filter($this->overview()['alerts'], static fn (array $a): bool => $a['type'] !== 'UNWEIGHED'));
    }

    /** @return list<array<string, mixed>> */
    private function listed(string $status): array
    {
        return $this->apiAs('GET', "/caravans/summary?batch_id={$this->heifers->id}&gestation={$status}")->assertOk()->json('data');
    }
}
