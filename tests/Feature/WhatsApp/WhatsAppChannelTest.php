<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Application\UseCases\WhatsApp\ProcessWhatsAppMessageUseCase;
use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\AudioTranscriptionException;
use App\Core\Interfaces\ICaravanTagReaderGateway;
use App\Core\Interfaces\ITranscriptionGateway;
use App\Core\ValueObjects\CaravanTagRead;
use App\Core\Interfaces\IWhatsAppAssistantGateway;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use App\Core\ValueObjects\WhatsAppMessageRecord;
use App\Models\Company;
use App\Models\McpConnection;
use App\Models\WhatsAppCompanyConnection;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mcp\McpTestCase;

final class WhatsAppChannelTest extends McpTestCase
{
    private const SECRET = 'test-whatsapp-app-secret';
    private const VERIFY_TOKEN = 'test-whatsapp-verify-token';
    private const ADMIN_WA_ID = '5491122334455';

    /** @var list<array<string, mixed>> */
    private array $sentMessages = [];

    /** @var list<array<string, mixed>> */
    private array $assistantCalls = [];

    /** @var list<array<string, mixed>> */
    private array $transcriptionCalls = [];

    private ?\Closure $assistantResponder = null;

    private ?\Closure $transcriptionResponder = null;

    /** @var list<array<string, mixed>> */
    private array $tagReadCalls = [];

    private ?\Closure $tagReadResponder = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company->update(['name' => 'Estancia El Ombú S.A.']);

        // Start each test with only the primary company linked to the user.
        DB::table('company_user')
            ->where('user_id', $this->user->id)
            ->where('company_id', '!=', $this->company->id)
            ->delete();

        config([
            'whatsapp.enabled' => true,
            'whatsapp.app_secret' => self::SECRET,
            'whatsapp.verify_token' => self::VERIFY_TOKEN,
            'whatsapp.phone_number_id' => '1488728480984948',
            'whatsapp.access_token' => 'test-graph-token',
            'whatsapp.admin.wa_id' => self::ADMIN_WA_ID,
            'whatsapp.admin.send_to' => null,
            'whatsapp.admin.tenant' => (string) $this->tenant->getTenantKey(),
            'whatsapp.admin.user_email' => $this->user->email,
            'whatsapp.app_base_url' => 'http://localhost:3000',
            'whatsapp.conversation.idle_hours' => 6,
            'whatsapp.conversation.pending_minutes' => 30,
            'whatsapp.conversation.history_messages' => 20,
        ]);

        $this->bindFakes();
    }

    public function test_verifies_webhook_with_valid_token_and_rejects_invalid_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=' . self::VERIFY_TOKEN . '&hub.challenge=987654')
            ->assertOk()
            ->assertSeeText('987654');

        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong-token&hub.challenge=987654')
            ->assertForbidden();
    }

    public function test_rejects_invalid_signature_with_401_without_persisting_anything(): void
    {
        $payload = $this->textWebhookPayload('wamid.invalid.1', '¿Cuántos animales hay?');

        $this->call(
            'POST',
            '/webhooks/whatsapp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef'],
            json_encode($payload, JSON_THROW_ON_ERROR)
        )->assertUnauthorized();

        $this->assertSame(0, WhatsAppMessage::query()->count());
        $this->assertSame([], $this->sentMessages);
    }

    public function test_notifies_unauthorized_number_at_most_once_every_24_hours(): void
    {
        $stranger = '5491199998888';

        $this->postSignedWebhook($this->textWebhookPayload('wamid.stranger.1', 'Hola', $stranger))
            ->assertOk();
        $this->postSignedWebhook($this->textWebhookPayload('wamid.stranger.2', '¿Hay alguien?', $stranger))
            ->assertOk();

        $this->assertCount(1, $this->sentMessages);
        $this->assertSame($stranger, $this->sentMessages[0]['to']);
        $this->assertSame('Este número no está habilitado.', $this->sentMessages[0]['body']);
        $this->assertSame(0, WhatsAppMessage::query()->count());
    }

    public function test_ignores_duplicate_wamid_on_meta_retry(): void
    {
        $payload = $this->textWebhookPayload('wamid.dup.1', '¿Cuántas cabezas hay?');

        $this->postSignedWebhook($payload)->assertOk();
        $this->postSignedWebhook($payload)->assertOk();

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame(
            1,
            WhatsAppMessage::query()->where('direction', WhatsAppMessageRecord::DIRECTION_IN)->count()
        );
    }

    public function test_single_company_user_runs_immediately_without_asking_company_list(): void
    {
        $this->postSignedWebhook($this->textWebhookPayload('wamid.single.1', '¿Cuántos lotes activos tengo?'))
            ->assertOk();

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame($this->company->id, $this->assistantCalls[0]['company_id']);
        $this->assertCount(1, $this->sentMessages);
        $this->assertSame('text', $this->sentMessages[0]['type']);
        $this->assertStringStartsWith('🏢 *Estancia El Ombú S.A.*', $this->sentMessages[0]['body']);
    }

    public function test_new_conversation_without_named_company_asks_list_and_processes_pending_message_on_choice(): void
    {
        $secondCompany = Company::create(['name' => 'La Tranquera S.R.L.', 'cuit' => '30-71888888-9']);
        $this->linkUserToCompany($this->user, $secondCompany->id);

        $this->postSignedWebhook($this->textWebhookPayload('wamid.multi.1', '¿Cuántas vacías dio el último tacto?'))
            ->assertOk();

        // Must send the interactive list and keep the message pending without calling ai-agent yet.
        $this->assertCount(0, $this->assistantCalls);
        $this->assertCount(1, $this->sentMessages);
        $this->assertSame('list', $this->sentMessages[0]['type']);
        $this->assertArrayHasKey('company:' . $this->company->id, $this->sentMessages[0]['rows']);
        $this->assertArrayHasKey('company:' . $secondCompany->id, $this->sentMessages[0]['rows']);

        $pending = WhatsAppMessage::query()->where('wamid', 'wamid.multi.1')->firstOrFail();
        $this->assertSame(WhatsAppMessageRecord::STATUS_PENDING_COMPANY, $pending->status);

        // Now the operator taps "La Tranquera S.R.L." in the list.
        $this->postSignedWebhook($this->listReplyWebhookPayload(
            'wamid.multi.2',
            'company:' . $secondCompany->id,
            'La Tranquera S.R.L.'
        ))->assertOk();

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame($secondCompany->id, $this->assistantCalls[0]['company_id']);
        $this->assertSame(
            '¿Cuántas vacías dio el último tacto?',
            $this->assistantCalls[0]['messages'][0]['content']
        );

        $this->assertCount(2, $this->sentMessages);
        $this->assertStringStartsWith('🏢 *La Tranquera S.R.L.*', $this->sentMessages[1]['body']);
        $this->assertSame(WhatsAppMessageRecord::STATUS_ANSWERED, $pending->fresh()->status);
    }

    public function test_expired_pending_message_older_than_30_minutes_is_not_executed_when_company_is_chosen(): void
    {
        $secondCompany = Company::create(['name' => 'La Tranquera S.R.L.', 'cuit' => '30-71888888-9']);
        $this->linkUserToCompany($this->user, $secondCompany->id);

        $this->postSignedWebhook($this->textWebhookPayload('wamid.stale.1', 'Registrá 10 rollos en Recría'))
            ->assertOk();

        $pending = WhatsAppMessage::query()->where('wamid', 'wamid.stale.1')->firstOrFail();
        WhatsAppMessage::query()->whereKey($pending->id)->update([
            'created_at' => Carbon::now()->subMinutes(35),
        ]);

        $this->postSignedWebhook($this->listReplyWebhookPayload(
            'wamid.stale.2',
            'company:' . $secondCompany->id,
            'La Tranquera S.R.L.'
        ))->assertOk();

        $this->assertCount(0, $this->assistantCalls);
        $this->assertCount(2, $this->sentMessages);
        $this->assertStringContainsString('Elegiste *La Tranquera S.R.L.*. ¿Qué necesitás?', $this->sentMessages[1]['body']);
    }

    public function test_recognizes_named_company_announces_switch_and_disambiguates_multiple_mentions(): void
    {
        $tranquera = Company::create(['name' => 'La Tranquera S.R.L.', 'cuit' => '30-71888888-9']);
        $sanPedro = Company::create(['name' => 'San Pedro Agropecuaria', 'cuit' => '30-71777777-9']);
        $this->linkUserToCompany($this->user, $tranquera->id);
        $this->linkUserToCompany($this->user, $sanPedro->id);

        // 1. New conversation naming "El Ombú": activates without asking.
        $this->postSignedWebhook($this->textWebhookPayload('wamid.name.1', '¿Cuántos animales hay en el ombu?'))
            ->assertOk();

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame($this->company->id, $this->assistantCalls[0]['company_id']);
        $this->assertStringStartsWith("🏢 *Estancia El Ombú S.A.*\n", $this->sentMessages[0]['body']);

        // 2. Same conversation naming "La Tranquera": switches and announces the switch.
        $this->postSignedWebhook($this->textWebhookPayload('wamid.name.2', '¿Y cuántos novillos quedan en la tranquera?'))
            ->assertOk();

        $this->assertCount(2, $this->assistantCalls);
        $this->assertSame($tranquera->id, $this->assistantCalls[1]['company_id']);
        $this->assertStringStartsWith("🏢 Cambié a *La Tranquera S.R.L.*\n", $this->sentMessages[1]['body']);

        // 3. Naming two companies in one message: sends candidate list with only those two.
        $this->postSignedWebhook($this->textWebhookPayload(
            'wamid.name.3',
            'Compará las ventas de la tranquera con las de san pedro'
        ))->assertOk();

        $this->assertCount(2, $this->assistantCalls);
        $this->assertSame('list', $this->sentMessages[2]['type']);
        $this->assertSame(
            ['company:' . $tranquera->id, 'company:' . $sanPedro->id],
            array_keys($this->sentMessages[2]['rows'])
        );
    }

    public function test_idle_conversation_after_6_hours_asks_for_company_again(): void
    {
        $tranquera = Company::create(['name' => 'La Tranquera S.R.L.', 'cuit' => '30-71888888-9']);
        $this->linkUserToCompany($this->user, $tranquera->id);

        $this->postSignedWebhook($this->textWebhookPayload('wamid.idle.1', 'Estado del rodeo en el ombu'))
            ->assertOk();
        $this->assertCount(1, $this->assistantCalls);

        // Move the previous inbound back 7 hours so the 6h window expires.
        WhatsAppMessage::query()
            ->where('wamid', 'wamid.idle.1')
            ->update(['created_at' => Carbon::now()->subHours(7)]);

        $this->postSignedWebhook($this->textWebhookPayload('wamid.idle.2', '¿Cuántos terneros nacieron hoy?'))
            ->assertOk();

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame('list', $this->sentMessages[1]['type']);
    }

    public function test_mints_scoped_token_per_turn_revokes_it_on_completion_and_hides_whatsapp_connection_from_list(): void
    {
        $tokenDuringTurn = null;
        $tokenIdDuringTurn = null;

        $this->assistantResponder = function (string $token, string $tenantHost, int $companyId) use (&$tokenDuringTurn, &$tokenIdDuringTurn): array {
            $tokenDuringTurn = $token;
            [$idPart] = explode('|', $token, 2);
            $tokenIdDuringTurn = (int) $idPart;

            // Inside the turn, the connection points to the active Sanctum token.
            $conn = McpConnection::query()->where('source', McpConnection::SOURCE_WHATSAPP)->firstOrFail();
            $this->assertSame($companyId, (int) $conn->company_id);
            $this->assertSame($tokenIdDuringTurn, (int) $conn->personal_access_token_id);
            $this->assertTrue(DB::table('personal_access_tokens')->where('id', $tokenIdDuringTurn)->exists());

            return [
                'text' => 'Hay 84 cabezas en Recría.',
                'confirmation' => '¿Registro 318 kg a la caravana 4521 hoy?',
                'tools_used' => ['pedir_confirmacion'],
                'grounded' => true,
            ];
        };

        $this->postSignedWebhook($this->textWebhookPayload('wamid.tok.1', 'Pesé la 4521 con 318 kg'))
            ->assertOk();

        $this->assertNotNull($tokenIdDuringTurn);
        // After the turn completes, the Sanctum token is revoked and the connection cleared.
        $this->assertFalse(DB::table('personal_access_tokens')->where('id', $tokenIdDuringTurn)->exists());
        $conn = McpConnection::query()->where('source', McpConnection::SOURCE_WHATSAPP)->firstOrFail();
        $this->assertNull($conn->personal_access_token_id);
        $this->assertSame(1, WhatsAppCompanyConnection::query()->count());

        // Confirmation is delivered as interactive reply buttons naming the company.
        $this->assertSame('buttons', $this->sentMessages[0]['type']);
        $this->assertStringStartsWith('🏢 *Estancia El Ombú S.A.*', $this->sentMessages[0]['body']);
        $this->assertSame(['confirm' => 'Confirmar', 'cancel' => 'Cancelar'], $this->sentMessages[0]['buttons']);

        // Listing MCP connections from /settings must exclude source = 'whatsapp'.
        $this->callWith($this->sessionToken, 'GET', '/mcp/connections')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_marks_message_failed_and_sends_fallback_notice_when_ai_agent_is_down(): void
    {
        $this->assistantResponder = static function (): array {
            throw AssistantUnavailableException::unreachable();
        };

        $this->postSignedWebhook($this->textWebhookPayload('wamid.down.1', '¿Cuántos animales hay?'))
            ->assertOk();

        $msg = WhatsAppMessage::query()->where('wamid', 'wamid.down.1')->firstOrFail();
        $this->assertSame(WhatsAppMessageRecord::STATUS_FAILED, $msg->status);

        $this->assertCount(1, $this->sentMessages);
        $this->assertSame(
            'El asistente no está disponible ahora. Lo que necesites cargar se puede hacer desde el sistema.',
            $this->sentMessages[0]['body']
        );

        // Even when ai-agent fails, no turn token is left behind.
        $conn = McpConnection::query()->where('source', McpConnection::SOURCE_WHATSAPP)->firstOrFail();
        $this->assertNull($conn->personal_access_token_id);
    }

    public function test_voice_note_downloads_audio_transcribes_with_vocabulary_recognizes_company_and_includes_transcription_in_reply(): void
    {
        $tranquera = Company::create(['name' => 'La Tranquera S.R.L.', 'cuit' => '30-71888888-9']);
        $this->linkUserToCompany($this->user, $tranquera->id);

        $this->transcriptionResponder = static fn (): array => [
            'text' => 'En La Tranquera pesé la caravana 4521 con 318 kilos',
            'duration_seconds' => 8,
            'provider' => 'openai',
            'model' => 'whisper-1',
        ];

        $this->postSignedWebhook($this->audioWebhookPayload('wamid.audio.1', '1505327408168628'))
            ->assertOk();

        $this->assertCount(1, $this->transcriptionCalls);
        $this->assertSame('audio/ogg; codecs=opus', $this->transcriptionCalls[0]['mime_type']);
        $this->assertContains('Estancia El Ombú S.A.', $this->transcriptionCalls[0]['vocabulary']);
        $this->assertContains('La Tranquera S.R.L.', $this->transcriptionCalls[0]['vocabulary']);

        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame($tranquera->id, $this->assistantCalls[0]['company_id']);
        $this->assertSame(
            'En La Tranquera pesé la caravana 4521 con 318 kilos',
            $this->assistantCalls[0]['messages'][0]['content']
        );

        $msg = WhatsAppMessage::query()->where('wamid', 'wamid.audio.1')->firstOrFail();
        $this->assertSame('En La Tranquera pesé la caravana 4521 con 318 kilos', $msg->body);
        $this->assertSame(8, (int) $msg->audio_seconds);
        $this->assertSame(WhatsAppMessageRecord::STATUS_ANSWERED, $msg->status);

        $this->assertCount(1, $this->sentMessages);
        $this->assertStringContainsString('🏢 *La Tranquera S.R.L.*', $this->sentMessages[0]['body']);
        $this->assertStringContainsString(
            '🎙️ _Entendí: «En La Tranquera pesé la caravana 4521 con 318 kilos»_',
            $this->sentMessages[0]['body']
        );
    }

    public function test_voice_note_exceeding_two_minutes_replies_with_limit_notice_without_calling_assistant(): void
    {
        $this->transcriptionResponder = static function (): array {
            throw AudioTranscriptionException::tooLarge();
        };

        $this->postSignedWebhook($this->audioWebhookPayload('wamid.audio.long', '999888777'))
            ->assertOk();

        $this->assertCount(0, $this->assistantCalls);
        $this->assertCount(1, $this->sentMessages);
        $this->assertSame(
            'Las notas de voz pueden durar hasta 2 minutos (16 MB máximo).',
            $this->sentMessages[0]['body']
        );
    }

    public function test_ear_tag_photo_reads_the_number_and_hands_it_with_the_caption_to_the_assistant(): void
    {
        $this->tagReadResponder = static fn (): CaravanTagRead => new CaravanTagRead(true, 'RX-1087', ['RX-1081'], 0.8);

        $this->postSignedWebhook($this->imageWebhookPayload('wamid.image.1', 'img-7788', 'pesa 320'))
            ->assertOk();

        $this->assertCount(1, $this->tagReadCalls);
        $this->assertSame('image/jpeg', $this->tagReadCalls[0]['mime_type']);

        $expected = "[Foto de caravana] Número leído: RX-1087. Otras lecturas posibles: RX-1081.\nTexto de la foto: pesa 320";
        $this->assertCount(1, $this->assistantCalls);
        $this->assertSame($expected, $this->assistantCalls[0]['messages'][0]['content']);

        $msg = WhatsAppMessage::query()->where('wamid', 'wamid.image.1')->firstOrFail();
        $this->assertSame('image', $msg->kind);
        $this->assertSame($expected, $msg->body);
        $this->assertSame(WhatsAppMessageRecord::STATUS_ANSWERED, $msg->status);

        $this->assertCount(1, $this->sentMessages);
        $this->assertStringContainsString('📷 _Leí la caravana RX-1087_', $this->sentMessages[0]['body']);
    }

    public function test_ear_tag_photo_alone_asks_for_the_caravan_card(): void
    {
        $this->tagReadResponder = static fn (): CaravanTagRead => new CaravanTagRead(true, 'RX-1144', [], 0.95);

        $this->postSignedWebhook($this->imageWebhookPayload('wamid.image.4', 'img-4'))
            ->assertOk();

        $this->assertSame(
            "[Foto de caravana] Número leído: RX-1144.\nPedido: la ficha de esta caravana.",
            $this->assistantCalls[0]['messages'][0]['content']
        );
    }

    public function test_a_header_copied_by_the_model_is_not_shown_twice(): void
    {
        $this->assistantResponder = static fn (): array => [
            'text' => "🏢 *Estancia El Ombú S.A.*\n📷 _Leí la caravana RX1144_\nRX-1144 es un novillito.",
            'confirmation' => null,
            'tools_used' => ['ficha_caravana'],
            'grounded' => true,
        ];
        $this->tagReadResponder = static fn (): CaravanTagRead => new CaravanTagRead(true, 'RX1144', [], 0.95);

        $this->postSignedWebhook($this->imageWebhookPayload('wamid.image.5', 'img-5'))
            ->assertOk();

        $this->assertSame(
            "🏢 *Estancia El Ombú S.A.*\n📷 _Leí la caravana RX1144_\nRX-1144 es un novillito.",
            $this->sentMessages[0]['body']
        );
    }

    public function test_photo_without_a_readable_ear_tag_asks_for_another_without_calling_assistant(): void
    {
        $this->tagReadResponder = static fn (): CaravanTagRead => new CaravanTagRead(false, null);

        $this->postSignedWebhook($this->imageWebhookPayload('wamid.image.2', 'img-1'))
            ->assertOk();

        $this->assertCount(0, $this->assistantCalls);
        $this->assertCount(1, $this->sentMessages);
        $this->assertSame(ProcessWhatsAppMessageUseCase::IMAGE_UNREADABLE_NOTICE, $this->sentMessages[0]['body']);
    }

    public function test_photo_when_the_reader_is_down_asks_to_type_the_number(): void
    {
        $this->tagReadResponder = static function (): CaravanTagRead {
            throw AssistantUnavailableException::unreachable();
        };

        $this->postSignedWebhook($this->imageWebhookPayload('wamid.image.3', 'img-2'))
            ->assertOk();

        $this->assertCount(0, $this->assistantCalls);
        $this->assertCount(1, $this->sentMessages);
        $this->assertSame(ProcessWhatsAppMessageUseCase::IMAGE_UNAVAILABLE_NOTICE, $this->sentMessages[0]['body']);
        $this->assertSame(
            WhatsAppMessageRecord::STATUS_ANSWERED,
            WhatsAppMessage::query()->where('wamid', 'wamid.image.3')->value('status')
        );
    }

    private function bindFakes(): void
    {
        $fakeWhatsapp = new class($this->sentMessages) implements IWhatsAppGateway {
            /** @var list<array<string, mixed>> */
            private array $sent;

            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent)
            {
                $this->sent = &$sent;
            }

            public function sendText(string $to, string $body): ?string
            {
                $wamid = 'wamid.out.' . (count($this->sent) + 1);
                $this->sent[] = ['type' => 'text', 'to' => $to, 'body' => $body, 'wamid' => $wamid];

                return $wamid;
            }

            public function sendButtons(string $to, string $body, array $buttons): ?string
            {
                $wamid = 'wamid.out.' . (count($this->sent) + 1);
                $this->sent[] = [
                    'type' => 'buttons',
                    'to' => $to,
                    'body' => $body,
                    'buttons' => $buttons,
                    'wamid' => $wamid,
                ];

                return $wamid;
            }

            public function sendList(string $to, string $body, string $buttonLabel, array $rows): ?string
            {
                $wamid = 'wamid.out.' . (count($this->sent) + 1);
                $this->sent[] = [
                    'type' => 'list',
                    'to' => $to,
                    'body' => $body,
                    'button_label' => $buttonLabel,
                    'rows' => $rows,
                    'wamid' => $wamid,
                ];

                return $wamid;
            }

            public function sendTemplate(string $to, string $name, string $language, array $bodyParameters, array $quickReplyPayloads): ?string
            {
                $wamid = 'wamid.out.' . (count($this->sent) + 1);
                $this->sent[] = ['type' => 'template', 'to' => $to, 'name' => $name, 'parameters' => $bodyParameters, 'payloads' => $quickReplyPayloads, 'wamid' => $wamid];

                return $wamid;
            }

            public function markReadAndTyping(string $wamid): void
            {
            }

            public function downloadMedia(string $mediaId): ?array
            {
                if (str_starts_with($mediaId, 'img-')) {
                    return ['bytes' => "JPEG-fake-{$mediaId}", 'mime_type' => 'image/jpeg', 'file_size' => 2048];
                }

                return [
                    'bytes' => "OggS-fake-opus-{$mediaId}",
                    'mime_type' => 'audio/ogg; codecs=opus',
                    'file_size' => 1024,
                ];
            }
        };

        $fakeAssistant = new class($this->assistantCalls, $this->assistantResponder) implements IWhatsAppAssistantGateway {
            /** @var list<array<string, mixed>> */
            private array $calls;

            private ?\Closure $responder;

            /** @param list<array<string, mixed>> $calls */
            public function __construct(array &$calls, ?\Closure &$responder)
            {
                $this->calls = &$calls;
                $this->responder = &$responder;
            }

            public function turn(
                string $token,
                string $tenantHost,
                int $companyId,
                string $companyName,
                array $messages,
                string $appBaseUrl,
                ?array $confirmedAction = null
            ): array {
                $this->calls[] = [
                    'token' => $token,
                    'tenant_host' => $tenantHost,
                    'company_id' => $companyId,
                    'company_name' => $companyName,
                    'messages' => $messages,
                    'app_base_url' => $appBaseUrl,
                    'confirmed_action' => $confirmedAction,
                ];

                if ($this->responder !== null) {
                    return ($this->responder)($token, $tenantHost, $companyId, $companyName, $messages, $appBaseUrl);
                }

                return [
                    'text' => "Respuesta fundada para {$companyName}.",
                    'confirmation' => null,
                    'tools_used' => ['resumen_hacienda'],
                    'grounded' => true,
                ];
            }
        };

        $fakeTranscription = new class($this->transcriptionCalls, $this->transcriptionResponder) implements ITranscriptionGateway {
            /** @var list<array<string, mixed>> */
            private array $calls;

            private ?\Closure $responder;

            /** @param list<array<string, mixed>> $calls */
            public function __construct(array &$calls, ?\Closure &$responder)
            {
                $this->calls = &$calls;
                $this->responder = &$responder;
            }

            public function transcribe(string $audioBytes, string $mimeType, array $vocabulary = []): array
            {
                $this->calls[] = [
                    'bytes' => $audioBytes,
                    'mime_type' => $mimeType,
                    'vocabulary' => $vocabulary,
                ];

                if ($this->responder !== null) {
                    return ($this->responder)($audioBytes, $mimeType, $vocabulary);
                }

                return [
                    'text' => 'Transcripción de prueba.',
                    'duration_seconds' => 5,
                    'provider' => 'openai',
                    'model' => 'whisper-1',
                ];
            }
        };

        $this->app->instance(IWhatsAppGateway::class, $fakeWhatsapp);
        $this->app->instance(IWhatsAppAssistantGateway::class, $fakeAssistant);
        $this->app->instance(ITranscriptionGateway::class, $fakeTranscription);

        $fakeTagReader = new class($this->tagReadCalls, $this->tagReadResponder) implements ICaravanTagReaderGateway {
            /** @var list<array<string, mixed>> */
            private array $calls;

            private ?\Closure $responder;

            /** @param list<array<string, mixed>> $calls */
            public function __construct(array &$calls, ?\Closure &$responder)
            {
                $this->calls = &$calls;
                $this->responder = &$responder;
            }

            public function read(string $imageBytes, string $mimeType): CaravanTagRead
            {
                $this->calls[] = ['bytes' => $imageBytes, 'mime_type' => $mimeType];

                return $this->responder !== null
                    ? ($this->responder)($imageBytes, $mimeType)
                    : new CaravanTagRead(true, '1001', [], 0.9);
            }
        };
        $this->app->instance(ICaravanTagReaderGateway::class, $fakeTagReader);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postSignedWebhook(array $payload): TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256=' . hash_hmac('sha256', $raw, self::SECRET);

        $response = $this->call(
            'POST',
            '/webhooks/whatsapp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig],
            $raw
        );

        if (!tenancy()->initialized) {
            tenancy()->initialize($this->tenant);
        }

        return $response;
    }

    public function test_confirmar_sends_back_exactly_the_write_the_buttons_stood_for(): void
    {
        $action = ['tool' => 'registrar_aborto', 'arguments' => ['modo' => 'registrar', 'abortos' => [['caravana' => '1056']]]];
        $this->assistantResponder = static fn (): array => [
            'text' => '',
            'confirmation' => 'Voy a registrar el aborto de RX-1056.',
            'pending_action' => $action,
            'tools_used' => ['registrar_aborto', 'pedir_confirmacion'],
            'grounded' => true,
        ];
        $this->postSignedWebhook($this->textWebhookPayload('wamid.pa.1', 'la 1056 abortó'))->assertOk();
        $this->assertSame($action, WhatsAppMessage::query()->where('direction', 'out')->latest('id')->value('pending_action'));

        $this->assistantResponder = null;
        $this->postSignedWebhook($this->buttonReplyWebhookPayload('wamid.pa.2', 'confirm', 'Confirmar'))->assertOk();

        // The stored write went back as is, and it is consumed: nothing pending remains.
        $this->assertSame($action, end($this->assistantCalls)['confirmed_action']);
        $this->assertSame(0, WhatsAppMessage::query()->whereNotNull('pending_action')->count());
    }

    public function test_any_other_answer_drops_the_pending_write(): void
    {
        $this->assistantResponder = static fn (): array => [
            'text' => '',
            'confirmation' => 'Voy a registrar el aborto de RX-1056.',
            'pending_action' => ['tool' => 'registrar_aborto', 'arguments' => ['modo' => 'registrar']],
            'tools_used' => ['pedir_confirmacion'],
            'grounded' => true,
        ];
        $this->postSignedWebhook($this->textWebhookPayload('wamid.pb.1', 'la 1056 abortó'))->assertOk();

        $this->assistantResponder = null;
        $this->postSignedWebhook($this->textWebhookPayload('wamid.pb.2', 'esperá, la 1056 no'))->assertOk();
        $this->assertNull(end($this->assistantCalls)['confirmed_action']);

        // A late tap on the old button finds nothing to run.
        $this->postSignedWebhook($this->buttonReplyWebhookPayload('wamid.pb.3', 'confirm', 'Confirmar'))->assertOk();
        $this->assertNull(end($this->assistantCalls)['confirmed_action']);
    }

    public function test_a_choice_goes_out_as_one_button_per_option_and_the_tap_comes_back_as_its_title(): void
    {
        $this->assistantResponder = static fn (): array => [
            'text' => '',
            'confirmation' => null,
            'choice' => ['question' => 'Otro lote en Potrero Sur — Recría. ¿Qué hacemos con Recría?', 'options' => ['Mover de potrero', 'Dejar con toros']],
            'tools_used' => ['rotar_potrero'],
            'grounded' => true,
        ];
        $this->postSignedWebhook($this->textWebhookPayload('wamid.ch.1', 'rotá el norte al sur'))->assertOk();

        $sent = end($this->sentMessages);
        $this->assertSame('buttons', $sent['type']);
        $this->assertStringContainsString('¿Qué hacemos con Recría?', $sent['body']);
        $this->assertSame(['choice_1' => 'Mover de potrero', 'choice_2' => 'Dejar con toros'], $sent['buttons']);

        // The tap is an answer, not a confirmation: it reaches the assistant as the user's words.
        $this->assistantResponder = null;
        $this->postSignedWebhook($this->buttonReplyWebhookPayload('wamid.ch.2', 'choice_1', 'Mover de potrero'))->assertOk();
        $call = end($this->assistantCalls);
        $this->assertNull($call['confirmed_action']);
        $this->assertSame('Mover de potrero', end($call['messages'])['content']);
    }

    public function test_a_plain_yes_right_after_the_buttons_confirms_too(): void
    {
        $action = ['actions' => [['tool' => 'registrar_aborto', 'arguments' => ['modo' => 'registrar']]]];
        $this->assistantResponder = static fn (): array => [
            'text' => '',
            'confirmation' => 'Voy a registrar el aborto de RX-1056.',
            'pending_action' => $action,
            'tools_used' => ['pedir_confirmacion'],
            'grounded' => true,
        ];
        $this->postSignedWebhook($this->textWebhookPayload('wamid.pc.1', 'la 1056 abortó'))->assertOk();

        $this->assistantResponder = null;
        $this->postSignedWebhook($this->textWebhookPayload('wamid.pc.2', 'Sí, dale'))->assertOk();
        $this->assertSame($action, end($this->assistantCalls)['confirmed_action']);
    }

    /**
     * @return array<string, mixed>
     */
    private function buttonReplyWebhookPayload(string $wamid, string $id, string $title): array
    {
        $payload = $this->textWebhookPayload($wamid, $title);
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => self::ADMIN_WA_ID,
            'id' => $wamid,
            'timestamp' => (string) time(),
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]],
        ];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function textWebhookPayload(string $wamid, string $body, string $from = self::ADMIN_WA_ID): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '1688608572814788',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'contacts' => [
                                    ['wa_id' => $from, 'profile' => ['name' => 'Admin Campo']],
                                ],
                                'messages' => [
                                    [
                                        'from' => $from,
                                        'id' => $wamid,
                                        'timestamp' => (string) time(),
                                        'type' => 'text',
                                        'text' => ['body' => $body],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listReplyWebhookPayload(string $wamid, string $rowId, string $title): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '1688608572814788',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'contacts' => [
                                    ['wa_id' => self::ADMIN_WA_ID, 'profile' => ['name' => 'Admin Campo']],
                                ],
                                'messages' => [
                                    [
                                        'from' => self::ADMIN_WA_ID,
                                        'id' => $wamid,
                                        'timestamp' => (string) time(),
                                        'type' => 'interactive',
                                        'interactive' => [
                                            'type' => 'list_reply',
                                            'list_reply' => [
                                                'id' => $rowId,
                                                'title' => $title,
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function imageWebhookPayload(string $wamid, string $mediaId, ?string $caption = null): array
    {
        $image = ['id' => $mediaId, 'mime_type' => 'image/jpeg'];
        if ($caption !== null) {
            $image['caption'] = $caption;
        }

        $payload = $this->audioWebhookPayload($wamid, $mediaId);
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => self::ADMIN_WA_ID,
            'id' => $wamid,
            'timestamp' => (string) time(),
            'type' => 'image',
            'image' => $image,
        ];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function audioWebhookPayload(string $wamid, string $mediaId, string $from = self::ADMIN_WA_ID): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '1688608572814788',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'contacts' => [
                                    ['wa_id' => $from, 'profile' => ['name' => 'Admin Campo']],
                                ],
                                'messages' => [
                                    [
                                        'from' => $from,
                                        'id' => $wamid,
                                        'timestamp' => (string) time(),
                                        'type' => 'audio',
                                        'audio' => [
                                            'id' => $mediaId,
                                            'mime_type' => 'audio/ogg; codecs=opus',
                                            'voice' => true,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
