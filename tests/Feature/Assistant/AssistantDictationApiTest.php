<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Models\Company;
use App\Models\Paddock;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/** Dictation: who may open it, which names it knows and what it answers when the provider is down. */
class AssistantDictationApiTest extends VeterinaryTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ai_agent.url' => 'http://ai-agent.test']);
        $this->token = $this->user->createToken('drawer')->plainTextToken;
    }

    private function dictate(string $path, array $body = [], ?int $companyId = null, bool $signedIn = true)
    {
        $headers = ['X-Company-ID' => (string) ($companyId ?? $this->company->id), 'Accept' => 'application/json'];
        if ($signedIn) {
            $headers['Authorization'] = "Bearer {$this->token}";
        }

        return $this->withHeaders($headers)->post("http://{$this->host}/api/assistant/dictation/{$path}", $body);
    }

    private function fakeSession(): void
    {
        Http::fake(['ai-agent.test/api/v1/transcriptions/live-session' => Http::response([
            'client_secret' => 'ek_test',
            'expires_at' => 1797980707,
            'url' => 'wss://stt.test',
            'sample_rate' => 24000,
            'provider' => 'openai',
            'model' => 'live-test',
        ])]);
    }

    public function test_only_a_signed_in_member_of_the_company_may_dictate(): void
    {
        Http::fake();
        $foreign = Company::create(['name' => 'Estancia Vecina', 'cuit' => '30-71888888-8']);

        $this->dictate('session', signedIn: false)->assertStatus(401);
        $this->dictate('session', companyId: $foreign->id)->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_the_session_knows_the_paddocks_of_the_active_company_only(): void
    {
        $this->fakeSession();
        $foreign = Company::create(['name' => 'Estancia Vecina', 'cuit' => '30-71888888-8']);
        Paddock::create(['company_id' => $this->company->id, 'name' => 'Bajo Grande', 'kind' => 'PASTURE']);
        Paddock::create(['company_id' => $foreign->id, 'name' => 'Potrero Ajeno', 'kind' => 'PASTURE']);

        $this->dictate('session')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => [
                'client_secret' => 'ek_test',
                'expires_at' => 1797980707,
                'url' => 'wss://stt.test',
                'sample_rate' => 24000,
            ]]);

        Http::assertSent(fn (Request $request): bool => in_array('Bajo Grande', $request['vocabulary'], true)
            && in_array($this->company->name, $request['vocabulary'], true)
            && !in_array('Potrero Ajeno', $request['vocabulary'], true));
    }

    public function test_the_provider_being_down_is_a_502(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'secret detail'], 502)]);

        $this->dictate('session')->assertStatus(502)->assertDontSee('secret detail');
    }

    public function test_the_backup_recording_comes_back_as_text(): void
    {
        Http::fake(['ai-agent.test/api/v1/transcriptions' => Http::response(['text' => ' Mové Recría a Oeste '])]);

        $audio = UploadedFile::fake()->createWithContent('dictation.webm', 'fake-audio');
        $this->dictate('transcription', ['audio' => $audio])
            ->assertOk()
            ->assertExactJson(['data' => ['text' => 'Mové Recría a Oeste']]);

        $this->dictate('transcription')->assertStatus(422)->assertJsonValidationErrors('audio');
    }
}
