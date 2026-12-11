<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Application\UseCases\ServiceReminders\SendServiceLocationRemindersUseCase;
use App\Application\UseCases\WhatsApp\ProcessWhatsAppMessageUseCase;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Core\Services\ServiceReminderReply;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrderIncident;
use App\Models\ServiceOrderReminder;
use App\Models\WhatsAppMessage;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Etapa 2.9 (Potreros, P27): every N days the responsible person of a running natural service is
 * asked by WhatsApp whether the batches and the bulls are still where the system says. Who gets it,
 * the answers («Sí» / «Hubo cambios») and two reminders without an answer.
 */
class ServiceLocationRemindersTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';
    private const WA_ID = '5491100000000';

    /** @var list<array<string, mixed>> */
    private array $sent = [];
    private int $orderId;
    private int $conversationId;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $cows = Batch::create(['company_id' => $this->company->id, 'name' => 'Vientres 1', 'is_active' => true, 'activity_id' => $cria]);
        $torada = Batch::create(['company_id' => $this->company->id, 'name' => 'Torada', 'is_active' => true, 'activity_id' => $cria]);
        $south = Paddock::create(['company_id' => $this->company->id, 'name' => 'Potrero Sur', 'kind' => 'PASTURE', 'area_ha' => 80, 'is_active' => true]);
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $cows->id, 'paddock_id' => $south->id, 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);
        foreach (['V-001', 'V-002'] as $tag) {
            Caravan::create(['company_id' => $this->company->id, 'batch_id' => $cows->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
        }
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', 'ANTHONY-TORO-TEST-004')->firstOrFail();
        $bull->update(['batch_id' => $torada->id]);

        $this->orderId = (int) $this->apiAs('POST', "/batches/{$cows->id}/start-service", [
            'male_caravan_ids' => [$bull->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
        DB::table('service_orders')->where('id', $this->orderId)->update(['actual_start_date' => self::START]);
        // The base seeds other running services; only this one is under test.
        DB::table('service_orders')->where('id', '!=', $this->orderId)->where('status', 'APPROVED')->update(['status' => 'SERVICE_ENDED']);

        $this->bindGateway();
    }

    public function test_the_responsible_person_is_asked_when_n_days_have_passed(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);

        $this->assertSame(0, $this->remind('2026-12-19')['sent']);
        $this->assertSame(1, $this->remind('2026-12-20')['sent']);

        $this->assertSame('template', $this->sent[0]['type']);
        $this->assertSame(self::WA_ID, $this->sent[0]['to']);
        $this->assertSame([$this->code(), 'el Potrero Sur', 'Vientres 1', 'ANTHONY-TORO-TEST-004'], $this->sent[0]['parameters']);
        $reminder = ServiceOrderReminder::sole();
        $this->assertSame([ServiceReminderReply::payload($reminder->id, 'yes'), ServiceReminderReply::payload($reminder->id, 'changes')], $this->sent[0]['payloads']);
        $this->assertSame(['WHATSAPP', 'SENT', $this->user->id], [$reminder->channel, $reminder->status, $reminder->recipient_user_id]);

        // The next one counts from this reminder, not from the start of the service.
        $this->assertSame(0, $this->remind('2026-12-21')['sent']);
    }

    public function test_inside_the_24_hour_window_it_asks_with_plain_buttons(): void
    {
        $this->makeResponsible(lastInbound: now()->subHour()->toDateTimeString());
        config(['whatsapp.enabled' => true]);

        $this->remind(now()->toDateString(), started: now()->subDays(15)->toDateString());

        $this->assertSame('buttons', $this->sent[0]['type']);
        $this->assertSame(['Sí', 'Hubo cambios'], array_values($this->sent[0]['buttons']));
    }

    public function test_without_the_channel_it_only_records_the_reminder(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => false]);

        $this->remind('2026-12-20');

        $this->assertSame([], $this->sent);
        $this->assertSame(['LOG', 'SENT'], [ServiceOrderReminder::sole()->channel, ServiceOrderReminder::sole()->status]);
    }

    public function test_a_company_with_reminders_off_is_never_asked(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        $this->apiAs('PUT', '/settings/service-reminder', ['days' => 0])->assertOk()->assertJsonPath('days', 0);

        $this->assertSame(0, $this->remind('2027-01-30')['sent']);
        $this->assertSame(0, ServiceOrderReminder::count());
    }

    public function test_the_setting_is_read_and_validated(): void
    {
        $this->apiAs('GET', '/settings/service-reminder')->assertOk()->assertJsonPath('days', 15);
        $this->apiAs('PUT', '/settings/service-reminder', ['days' => 120])->assertStatus(422)->assertJsonValidationErrors(['days']);
        $this->apiAs('PUT', '/settings/service-reminder', ['days' => 7])->assertOk()->assertJsonPath('days', 7);
    }

    public function test_two_reminders_without_an_answer_leave_a_novedad_on_the_order(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);

        $this->remind('2026-12-20');
        $this->assertSame(0, $this->remind('2026-12-22')['unconfirmed']);
        $this->assertSame('UNANSWERED', ServiceOrderReminder::sole()->status);
        $this->remind('2027-01-04');
        $this->assertSame(1, $this->remind('2027-01-06')['unconfirmed']);

        $incident = ServiceOrderIncident::where('type', 'LOCATION_UNCONFIRMED')->sole();
        $this->assertSame($this->orderId, (int) $incident->service_order_id);
        $this->assertStringStartsWith("{$this->code()} sin confirmar desde el 05/12/2026", $incident->detail);
        $this->assertStringContainsString('dos recordatorios por WhatsApp sin respuesta', $incident->detail);
        // Only one while it is open.
        $this->assertSame(0, $this->remind('2027-01-07')['unconfirmed']);
    }

    public function test_an_order_without_a_responsible_person_counts_as_unanswered(): void
    {
        $this->remind('2026-12-20');
        $this->remind('2027-01-04');

        $this->assertSame(['NO_RECIPIENT', 'NO_RECIPIENT'], ServiceOrderReminder::orderBy('id')->pluck('status')->all());
        $detail = ServiceOrderIncident::where('type', 'LOCATION_UNCONFIRMED')->sole()->detail;
        // M4: nothing was sent, so nobody "did not answer".
        $this->assertStringContainsString('no tiene un responsable con WhatsApp a quién preguntar', $detail);
        $this->assertStringNotContainsString('sin respuesta', $detail);
    }

    public function test_one_reminder_without_recipient_and_one_unanswered_say_both(): void
    {
        $this->remind('2026-12-20');
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);
        $this->remind('2027-01-04');
        $this->remind('2027-01-06');

        $this->assertSame(['NO_RECIPIENT', 'UNANSWERED'], ServiceOrderReminder::orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString(
            'un recordatorio por WhatsApp quedó sin respuesta y el otro no tuvo responsable',
            ServiceOrderIncident::where('type', 'LOCATION_UNCONFIRMED')->sole()->detail,
        );
    }

    public function test_yes_confirms_and_closes_the_novedad(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);
        $this->remind('2026-12-20');
        $this->remind('2027-01-04');
        $this->remind('2027-01-06');
        $reminder = ServiceOrderReminder::orderByDesc('id')->first();

        $this->tap($reminder->id, 'yes', 'Sí');

        $this->assertSame('CONFIRMED', $reminder->fresh()->status);
        $this->assertSame('RESOLVED', ServiceOrderIncident::where('type', 'LOCATION_UNCONFIRMED')->sole()->status);
        $this->assertStringContainsString('quedó confirmado', (string) end($this->sent)['body']);
    }

    public function test_changes_asks_what_changed_in_the_reminders_company(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);
        $this->remind('2026-12-20');
        $reminder = ServiceOrderReminder::sole();

        $this->tap($reminder->id, 'changes', 'Hubo cambios');

        $this->assertSame('CHANGES', $reminder->fresh()->status);
        $this->assertStringContainsString("Contame qué cambió en {$this->code()}", (string) end($this->sent)['body']);
        $this->assertSame($this->company->id, (int) DB::table('whatsapp_conversations')->where('id', $this->conversationId)->value('active_company_id'));
    }

    public function test_a_button_of_someone_elses_reminder_is_not_taken_as_an_answer(): void
    {
        $this->makeResponsible(lastInbound: '2026-11-01 10:00:00');
        config(['whatsapp.enabled' => true]);
        $this->remind('2026-12-20');
        $reminder = ServiceOrderReminder::sole();
        $reminder->update(['recipient_user_id' => null]);

        $answer = app(\App\Application\UseCases\ServiceReminders\AnswerServiceLocationReminderUseCase::class)($reminder->id, 'yes', $this->user->id);

        $this->assertNull($answer);
        $this->assertSame('SENT', $reminder->fresh()->status);
    }

    /** @return array{sent: int, unconfirmed: int} */
    private function remind(string $today, ?string $started = null): array
    {
        if ($started !== null) {
            DB::table('service_orders')->where('id', $this->orderId)->update(['actual_start_date' => $started]);
        }

        return app(SendServiceLocationRemindersUseCase::class)(new DateTimeImmutable($today));
    }

    private function tap(int $reminderId, string $answer, string $title): void
    {
        $message = WhatsAppMessage::create([
            'whatsapp_conversation_id' => $this->conversationId,
            'wamid' => 'wamid.in.' . $reminderId . $answer,
            'direction' => 'in',
            'kind' => 'button',
            'body' => $title,
            'choice_id' => ServiceReminderReply::payload($reminderId, $answer),
            'status' => 'received',
        ]);

        app(ProcessWhatsAppMessageUseCase::class)((int) $message->id);
        $this->assertSame('answered', $message->fresh()->status);
    }

    private function makeResponsible(string $lastInbound): void
    {
        $employeeId = (int) DB::table('employees')->insertGetId([
            'company_id' => $this->company->id, 'first_name' => 'Juan', 'last_name' => 'Pérez', 'phone' => '1100000000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->user->id)->update(['employee_id' => $employeeId]);
        DB::table('service_orders')->where('id', $this->orderId)->update(['employee_id' => $employeeId]);
        $this->conversationId = (int) DB::table('whatsapp_conversations')->insertGetId([
            'wa_id' => self::WA_ID, 'user_id' => $this->user->id, 'last_inbound_at' => $lastInbound,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function code(): string
    {
        return (string) DB::table('service_orders')->where('id', $this->orderId)->value('code');
    }

    private function bindGateway(): void
    {
        $this->app->instance(IWhatsAppGateway::class, new class($this->sent) implements IWhatsAppGateway {
            /** @var list<array<string, mixed>> */
            private array $sent;

            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent)
            {
                $this->sent = &$sent;
            }

            public function sendText(string $to, string $body): ?string
            {
                $this->sent[] = ['type' => 'text', 'to' => $to, 'body' => $body];

                return 'wamid.out.' . count($this->sent);
            }

            public function sendButtons(string $to, string $body, array $buttons): ?string
            {
                $this->sent[] = ['type' => 'buttons', 'to' => $to, 'body' => $body, 'buttons' => $buttons];

                return 'wamid.out.' . count($this->sent);
            }

            public function sendList(string $to, string $body, string $buttonLabel, array $rows): ?string
            {
                return null;
            }

            public function sendTemplate(string $to, string $name, string $language, array $bodyParameters, array $quickReplyPayloads): ?string
            {
                $this->sent[] = ['type' => 'template', 'to' => $to, 'name' => $name, 'parameters' => $bodyParameters, 'payloads' => $quickReplyPayloads];

                return 'wamid.out.' . count($this->sent);
            }

            public function markReadAndTyping(string $wamid): void
            {
            }

            public function downloadMedia(string $mediaId): ?array
            {
                return null;
            }
        });
    }
}
