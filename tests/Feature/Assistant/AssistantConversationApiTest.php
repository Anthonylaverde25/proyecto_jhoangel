<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Application\Services\Assistant\AssistantBlockSummarizer;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * End-to-end tests for persisted multi-conversation web assistant endpoints.
 */
class AssistantConversationApiTest extends VeterinaryTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ai_agent.url' => 'http://ai-agent.test']);
        $this->token = $this->user->createToken('web-assistant')->plainTextToken;
    }

    /** @return array<string, string> */
    private function authHeaders(?int $companyId = null, ?string $token = null): array
    {
        $this->app['auth']->forgetGuards();

        $headers = [];
        $resolvedCompany = $companyId ?? $this->company->id;
        if ($resolvedCompany > 0) {
            $headers['X-Company-ID'] = (string) $resolvedCompany;
        }
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . ($token ?? $this->token);
        }

        return $headers;
    }

    private function conversationsUrl(string $path): string
    {
        return "http://{$this->host}/api/assistant/conversations{$path}";
    }

    public function test_crud_lifecycle_and_validation(): void
    {
        // Create with default title
        $created = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), [])
            ->assertStatus(201)
            ->assertJsonPath('data.title', 'Nueva conversación')
            ->assertJsonPath('data.last_message_at', null)
            ->assertJsonPath('data.archived_at', null);

        $uuid = (string) $created->json('data.id');
        $this->assertNotSame('', $uuid);

        // Show returns messages array (initially empty)
        $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertOk()
            ->assertJsonPath('data.id', $uuid)
            ->assertJsonPath('data.messages', []);

        // PATCH without fields fails with 422
        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), [])
            ->assertStatus(422);

        // PATCH with whitespace-only title fails with 422
        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['title' => '   '])
            ->assertStatus(422);

        // Rename succeeds
        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['title' => 'Tacto Primavera 2026'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Tacto Primavera 2026')
            ->assertJsonPath('data.archived_at', null);

        // Archive and unarchive
        $archived = $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['archived' => true])
            ->assertOk();
        $this->assertNotNull($archived->json('data.archived_at'));

        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['archived' => false])
            ->assertOk()
            ->assertJsonPath('data.archived_at', null);

        // Delete cascades cleanly and returns 204
        $this->withHeaders($this->authHeaders())
            ->deleteJson($this->conversationsUrl("/{$uuid}"))
            ->assertNoContent();

        $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertStatus(404)
            ->assertExactJson(['message' => 'La conversación no existe.']);
    }

    public function test_list_supports_search_archive_filtering_limit_and_recency_ordering(): void
    {
        $first = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Stock de Vacunas'])
            ->assertStatus(201)
            ->json('data.id');

        $second = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Ventas de Novillos'])
            ->assertStatus(201)
            ->json('data.id');

        $archivedId = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Stock Histórico'])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$archivedId}"), ['archived' => true])
            ->assertOk();

        // Bump first conversation's last_message_at so it sorts ahead of second
        AssistantConversation::query()
            ->where('uuid', $first)
            ->update(['last_message_at' => now()->addMinute()]);

        // Default list excludes archived and sorts by COALESCE(last_message_at, created_at) DESC
        $activeList = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl(''))
            ->assertOk()
            ->json('data');

        $this->assertSame([$first, $second], array_column($activeList, 'id'));

        // Case-insensitive search
        $searchList = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl('?search=vacunas'))
            ->assertOk()
            ->json('data');

        $this->assertSame([$first], array_column($searchList, 'id'));

        // Archived filter accepts both 1 and true
        $archivedList = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl('?archived=true'))
            ->assertOk()
            ->json('data');

        $this->assertSame([$archivedId], array_column($archivedList, 'id'));

        // Limit respected
        $limited = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl('?limit=1'))
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $limited);
        $this->assertSame($first, $limited[0]['id']);
    }

    public function test_send_message_auto_titles_persists_blocks_and_forwards_conversation_id(): void
    {
        $answer = [
            'blocks' => [
                ['type' => 'text', 'markdown' => 'Resumen del rodeo activo.'],
                [
                    'type' => 'kpis',
                    'title' => 'Totales',
                    'items' => [
                        ['label' => 'Cabezas', 'value' => 240, 'unit' => 'cab'],
                    ],
                ],
                [
                    'type' => 'table',
                    'title' => 'Por lote',
                    'columns' => [
                        ['key' => 'batch', 'label' => 'Lote'],
                        ['key' => 'count', 'label' => 'Cabezas'],
                    ],
                    'rows' => [['batch' => 'Lote Norte', 'count' => 120]],
                    'total_rows' => 2,
                ],
            ],
            'tools_used' => ['resumen_rodeo'],
            'grounded' => true,
            'model' => 'gpt-5-mini',
        ];
        Http::fake(['ai-agent.test/api/v1/assistant/chat' => Http::response($answer)]);

        $uuid = (string) $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), [])
            ->assertStatus(201)
            ->json('data.id');

        $longPrompt = "  ¿Cuál es el estado   actual de todos los lotes de cría e invernada en la estancia principal con detalle por categoría y peso promedio del último trimestre?  ";

        $response = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => $longPrompt])
            ->assertOk();

        $title = (string) $response->json('data.conversation.title');
        $this->assertStringEndsWith('…', $title);
        $this->assertLessThanOrEqual(81, mb_strlen($title, 'UTF-8'));
        $this->assertStringNotContainsString('  ', $title);
        $this->assertNotNull($response->json('data.conversation.last_message_at'));

        $response->assertJsonPath('data.user_message.role', 'user')
            ->assertJsonPath('data.assistant_message.role', 'assistant')
            ->assertJsonPath('data.assistant_message.grounded', true)
            ->assertJsonPath('data.assistant_message.model', 'gpt-5-mini')
            ->assertJsonPath('data.assistant_message.tools_used', ['resumen_rodeo'])
            ->assertJsonPath('data.assistant_message.blocks.0.markdown', 'Resumen del rodeo activo.');

        $assistantContent = (string) $response->json('data.assistant_message.content');
        $this->assertStringContainsString('Resumen del rodeo activo.', $assistantContent);
        $this->assertStringContainsString('Cabezas: 240 cab', $assistantContent);
        $this->assertStringContainsString('Tabla Por lote (2 filas)', $assistantContent);

        Http::assertSent(function (Request $request) use ($uuid): bool {
            return $request['conversation_id'] === $uuid
                && $request['context']['token'] === $this->token
                && $request['context']['tenant_host'] === $this->host
                && $request['context']['company_id'] === $this->company->id
                && count($request['messages']) === 1
                && $request['messages'][0]['role'] === 'user';
        });

        // Second message does NOT overwrite auto-generated title
        $secondResponse = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => 'Segunda consulta corta'])
            ->assertOk();

        $this->assertSame($title, $secondResponse->json('data.conversation.title'));

        // Show returns all 4 messages in chronological order
        $shown = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertOk();

        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($shown->json('data.messages'), 'role'));
    }

    public function test_history_replay_is_capped_at_20_messages_and_excludes_error_rows(): void
    {
        $uuid = (string) $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Hilo Largo'])
            ->assertStatus(201)
            ->json('data.id');

        $conversationModel = AssistantConversation::query()->where('uuid', $uuid)->firstOrFail();

        // Seed 24 alternating user/assistant messages plus 2 error messages
        for ($i = 1; $i <= 12; $i++) {
            AssistantMessage::query()->create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'assistant_conversation_id' => $conversationModel->id,
                'role' => 'user',
                'content' => "Pregunta #{$i}",
            ]);
            AssistantMessage::query()->create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'assistant_conversation_id' => $conversationModel->id,
                'role' => 'assistant',
                'content' => "Respuesta #{$i}",
                'blocks' => [['type' => 'text', 'markdown' => "Respuesta #{$i}"]],
                'tools_used' => [],
                'grounded' => false,
            ]);
        }

        AssistantMessage::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'assistant_conversation_id' => $conversationModel->id,
            'role' => 'error',
            'content' => 'Fallo temporal de red',
        ]);

        Http::fake(['ai-agent.test/api/v1/assistant/chat' => Http::response([
            'blocks' => [],
            'tools_used' => [],
            'grounded' => false,
            'model' => 'gpt-test',
        ])]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => 'Pregunta #13'])
            ->assertOk();

        // Fallback summary when blocks is empty
        $this->assertSame(AssistantBlockSummarizer::FALLBACK, $response->json('data.assistant_message.content'));

        Http::assertSent(function (Request $request): bool {
            $messages = $request['messages'];
            if (!is_array($messages) || count($messages) !== 20) {
                return false;
            }

            foreach ($messages as $m) {
                if (!in_array($m['role'], ['user', 'assistant'], true)) {
                    return false;
                }
            }

            // Oldest kept is Respuesta #3 (19 prior + Pregunta #13 = 20), newest is Pregunta #13
            return $messages[0]['content'] === 'Respuesta #3'
                && $messages[19]['role'] === 'user'
                && $messages[19]['content'] === 'Pregunta #13';
        });
    }

    public function test_persists_error_message_and_returns_502_when_ai_agent_fails(): void
    {
        Http::fake([
            'ai-agent.test/api/v1/assistant/chat' => Http::response(['detail' => 'El proveedor falló.'], 502),
        ]);

        $uuid = (string) $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), [])
            ->assertStatus(201)
            ->json('data.id');

        $response = $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => '¿Cuántos toros hay?'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'El proveedor falló.')
            ->assertJsonPath('data.conversation.title', '¿Cuántos toros hay?')
            ->assertJsonPath('data.user_message.role', 'user')
            ->assertJsonPath('data.error_message.role', 'error')
            ->assertJsonPath('data.error_message.content', 'El proveedor falló.');

        $this->assertNotNull($response->json('data.conversation.last_message_at'));

        // Persisted in DB and returned on show
        $shown = $this->withHeaders($this->authHeaders())
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertOk();

        $this->assertSame(['user', 'error'], array_column($shown->json('data.messages'), 'role'));
    }

    public function test_rejects_sending_message_to_archived_conversation_with_422(): void
    {
        Http::fake();

        $uuid = (string) $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Archivada'])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders())
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['archived' => true])
            ->assertOk();

        $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => '¿Seguís ahí?'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La conversación está archivada.');

        Http::assertNothingSent();
        $this->assertSame(0, AssistantMessage::query()->count());
    }

    public function test_strict_isolation_across_users_and_companies(): void
    {
        Http::fake();

        $uuid = (string) $this->withHeaders($this->authHeaders())
            ->postJson($this->conversationsUrl(''), ['title' => 'Privada de Usuario A'])
            ->assertStatus(201)
            ->json('data.id');

        // Another user belonging to the SAME company
        $otherUser = User::create([
            'name' => 'Otro Operador',
            'email' => 'operador@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($otherUser, $this->company->id);
        $otherToken = $otherUser->createToken('other-user')->plainTextToken;

        $this->withHeaders($this->authHeaders($this->company->id, $otherToken))
            ->getJson($this->conversationsUrl(''))
            ->assertOk()
            ->assertExactJson(['data' => []]);

        $this->withHeaders($this->authHeaders($this->company->id, $otherToken))
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertStatus(404)
            ->assertExactJson(['message' => 'La conversación no existe.']);

        $this->withHeaders($this->authHeaders($this->company->id, $otherToken))
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['title' => 'Secuestrada'])
            ->assertStatus(404);

        $this->withHeaders($this->authHeaders($this->company->id, $otherToken))
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => 'Intruso'])
            ->assertStatus(404);

        $this->withHeaders($this->authHeaders($this->company->id, $otherToken))
            ->deleteJson($this->conversationsUrl("/{$uuid}"))
            ->assertStatus(404);

        // SAME user in ANOTHER company they also belong to
        $otherCompany = Company::create([
            'name' => 'Estancia Sur',
            'cuit' => '30-71777777-7',
        ]);
        $this->linkUserToCompany($this->user, $otherCompany->id);

        $this->withHeaders($this->authHeaders($otherCompany->id))
            ->getJson($this->conversationsUrl(''))
            ->assertOk()
            ->assertExactJson(['data' => []]);

        $this->withHeaders($this->authHeaders($otherCompany->id))
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertStatus(404)
            ->assertExactJson(['message' => 'La conversación no existe.']);

        $this->withHeaders($this->authHeaders($otherCompany->id))
            ->patchJson($this->conversationsUrl("/{$uuid}"), ['archived' => true])
            ->assertStatus(404);

        $this->withHeaders($this->authHeaders($otherCompany->id))
            ->postJson($this->conversationsUrl("/{$uuid}/messages"), ['message' => 'Cruce de empresa'])
            ->assertStatus(404);

        $this->withHeaders($this->authHeaders($otherCompany->id))
            ->deleteJson($this->conversationsUrl("/{$uuid}"))
            ->assertStatus(404);

        // Original owner still sees their untouched conversation
        $this->withHeaders($this->authHeaders($this->company->id))
            ->getJson($this->conversationsUrl("/{$uuid}"))
            ->assertOk()
            ->assertJsonPath('data.title', 'Privada de Usuario A')
            ->assertJsonPath('data.archived_at', null);

        Http::assertNothingSent();
    }
}
