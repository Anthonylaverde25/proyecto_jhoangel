<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use Illuminate\Support\Facades\DB;

/** The paddock moves of the AI channels: a review that writes nothing, then the journaled write. */
class PaddockAiTest extends PaddockTestCase
{
    public function test_the_review_writes_nothing_and_leaves_no_trace(): void
    {
        $norte = $this->paddock('Potrero Norte');
        $batch = $this->batch('Vientres 1');

        $this->api('POST', "/batches/{$batch->id}/ai-paddock-move", ['paddock_id' => $norte->id, 'date' => now()->toDateString(), 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('moves.0.to.name', 'Potrero Norte');

        $this->assertSame(0, DB::table('batch_paddock_stays')->where('batch_id', $batch->id)->count());
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_a_confirmed_move_is_an_ai_stay_traced_with_its_channel(): void
    {
        $norte = $this->paddock('Potrero Norte');
        $batch = $this->batch('Vientres 1');
        $yesterday = now()->subDay()->toDateString();

        $this->api('POST', "/batches/{$batch->id}/ai-paddock-move", ['paddock_id' => $norte->id, 'date' => $yesterday])->assertCreated();

        $stay = DB::table('batch_paddock_stays')->where('batch_id', $batch->id)->sole();
        $this->assertSame(['AI', $yesterday], [$stay->source, substr((string) $stay->entered_on, 0, 10)]);
        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['assistant', 'paddock.move', 'batch', 'Vientres 1'], [$trace->channel, $trace->action, $trace->subject_type, $trace->subject_label]);
        $this->assertStringStartsWith('sin potrero → Potrero Norte el ', $trace->summary);
    }

    public function test_a_refused_move_leaves_no_trace(): void
    {
        $batch = $this->batch('Vientres 1');

        $this->api('POST', "/batches/{$batch->id}/ai-paddock-move", ['paddock_id' => $this->paddock('Norte')->id, 'date' => now()->addDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['date']);
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_a_rotation_traces_one_line_per_batch(): void
    {
        $sur = $this->paddock('Sur');
        $este = $this->paddock('Este');
        $a = $this->batch('Vientres 1');
        $b = $this->batch('Vientres 2');
        foreach ([$a, $b] as $batch) {
            $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();
        }

        $this->api('POST', "/paddocks/{$sur->id}/ai-rotate", ['to_paddock_id' => $este->id, 'date' => now()->toDateString(), 'dry_run' => true])
            ->assertOk()->assertJsonCount(2, 'moves');
        $this->assertSame(0, DB::table('ai_client_writes')->count());

        $this->api('POST', "/paddocks/{$sur->id}/ai-rotate", ['to_paddock_id' => $este->id, 'date' => now()->toDateString()])->assertCreated();

        $traces = DB::table('ai_client_writes')->orderBy('subject_label')->get();
        $this->assertSame(['Vientres 1', 'Vientres 2'], $traces->pluck('subject_label')->all());
        $this->assertSame(['paddock.rotate'], $traces->pluck('action')->unique()->values()->all());
        $this->assertSame(2, DB::table('batch_paddock_stays')->where('paddock_id', $este->id)->where('source', 'AI')->whereNull('left_on')->count());
    }
}
