<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceReminders;

use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Enums\ServiceReminderStatus;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderReminderRepository;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Core\Services\ServiceReminderReply;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/**
 * P27, run once a day per tenant: every running natural service whose last reminder (or its start)
 * is N days old asks its responsible person by WhatsApp whether the batches and the bulls are still
 * together where the system says. A reminder not answered within ANSWER_DAYS counts as unanswered;
 * two in a row leave a novedad on the order, «SO-x sin confirmar desde el …».
 *
 * Without the WhatsApp channel enabled the job runs in log mode: the reminder is recorded, nothing is
 * sent. The message body is never logged.
 */
final class SendServiceLocationRemindersUseCase
{
    public const ANSWER_DAYS = 2;
    public const UNANSWERED_IN_A_ROW = 2;
    private const WINDOW_HOURS = 24;

    public function __construct(
        private readonly IServiceOrderReminderRepository $reminders,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly IWhatsAppGateway $whatsapp,
        private readonly IWhatsAppConversationRepository $conversations,
    ) {
    }

    /** @return array{sent: int, unconfirmed: int} */
    public function __invoke(?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $sent = 0;
        $unconfirmed = 0;

        foreach ($this->reminders->runningNaturalServices() as $service) {
            $this->reminders->closeUnanswered($service['order_id'], $today->modify('-' . self::ANSWER_DAYS . ' days')->format('Y-m-d'));

            $anchor = max($service['last_sent_on'] ?? '', $service['started_on'] ?? '');
            if ($anchor !== '' && $this->daysBetween($anchor, $today) >= $service['reminder_days']) {
                $this->send($service, $today);
                $sent++;
            }

            // Checked after sending: a reminder nobody can receive counts as unanswered at once.
            if ($this->raiseWhenUnconfirmed($service)) {
                $unconfirmed++;
            }
        }

        return ['sent' => $sent, 'unconfirmed' => $unconfirmed];
    }

    /**
     * @param array{order_id: int, company_id: int, code: string, employee_id: ?int, started_on: ?string, place: ?string, batches: list<string>, bulls: list<string>} $service
     */
    private function send(array $service, DateTimeImmutable $today): void
    {
        $recipient = $service['employee_id'] !== null ? $this->reminders->recipientOf($service['company_id'], $service['employee_id']) : null;
        $day = $today->format('Y-m-d');
        if ($recipient === null) {
            $this->reminders->record($service['company_id'], $service['order_id'], null, $day, 'NONE', ServiceReminderStatus::NO_RECIPIENT, null);

            return;
        }

        $live = (bool) config('whatsapp.enabled', false);
        $id = $this->reminders->record($service['company_id'], $service['order_id'], $recipient['user_id'], $day, $live ? 'WHATSAPP' : 'LOG', ServiceReminderStatus::SENT, null);
        [$place, $batches, $bulls] = $this->parts($service);
        $body = "{$service['code']}: ¿siguen juntos en {$place} {$batches} y los toros {$bulls}?";

        if (!$live) {
            Log::info('[ServiceLocationReminder] log mode: reminder recorded, not sent', ['order_id' => $service['order_id'], 'reminder_id' => $id]);
            $this->conversations->recordOutbound($recipient['conversation_id'], $service['company_id'], 'button', $body, null);

            return;
        }

        $yes = ServiceReminderReply::payload($id, ServiceReminderReply::YES);
        $changes = ServiceReminderReply::payload($id, ServiceReminderReply::CHANGES);
        $wamid = $this->insideWindow($recipient['last_inbound_at'], $today)
            ? $this->whatsapp->sendButtons($recipient['wa_id'], $body, [$yes => 'Sí', $changes => 'Hubo cambios'])
            : $this->whatsapp->sendTemplate(
                $recipient['wa_id'],
                (string) config('whatsapp.templates.service_location_reminder', 'service_location_reminder'),
                (string) config('whatsapp.templates.language', 'es_AR'),
                [$service['code'], $place, $batches, $bulls],
                [$yes, $changes],
            );
        if ($wamid !== null) {
            $this->reminders->attachWamid($id, $wamid);
        }
        $this->conversations->recordOutbound($recipient['conversation_id'], $service['company_id'], 'button', $body, $wamid);
    }

    /** @param array{order_id: int, company_id: int, code: string, started_on: ?string} $service */
    private function raiseWhenUnconfirmed(array $service): bool
    {
        $latest = $this->reminders->latestStatuses($service['order_id'], self::UNANSWERED_IN_A_ROW);
        $unanswered = array_filter($latest, static fn (ServiceReminderStatus $s): bool => $s === ServiceReminderStatus::UNANSWERED || $s === ServiceReminderStatus::NO_RECIPIENT);
        if (count($unanswered) < self::UNANSWERED_IN_A_ROW
            || $this->incidents->openForOrder($service['order_id'], ServiceOrderIncidentType::LOCATION_UNCONFIRMED) !== null) {
            return false;
        }

        $since = $this->reminders->lastAnsweredOn($service['order_id']) ?? $service['started_on'];
        $sinceLabel = $since !== null ? ' desde el ' . date('d/m/Y', (int) strtotime($since)) : '';
        $nobody = count(array_filter($unanswered, static fn (ServiceReminderStatus $s): bool => $s === ServiceReminderStatus::NO_RECIPIENT));
        $this->incidents->raise(
            $service['company_id'],
            $service['order_id'],
            null,
            ServiceOrderIncidentType::LOCATION_UNCONFIRMED,
            "{$service['code']} sin confirmar{$sinceLabel}: " . $this->why($nobody, count($unanswered)) . ' Revisá dónde están los lotes y los toros.',
            ['since' => $since, 'without_recipient' => $nobody],
            null
        );

        return true;
    }

    /**
     * What the reminders found, said as it happened (M4): nobody to ask is not someone who did not answer.
     */
    private function why(int $withoutRecipient, int $total): string
    {
        if ($withoutRecipient === $total) {
            return 'la orden no tiene un responsable con WhatsApp a quién preguntar. Asigná uno en la orden.';
        }
        if ($withoutRecipient === 0) {
            return 'dos recordatorios por WhatsApp sin respuesta.';
        }

        return 'un recordatorio por WhatsApp quedó sin respuesta y el otro no tuvo responsable a quién mandarlo.';
    }

    /**
     * @param array{place: ?string, batches: list<string>, bulls: list<string>} $service
     * @return array{0: string, 1: string, 2: string}
     */
    private function parts(array $service): array
    {
        return [
            $service['place'] !== null ? "el {$service['place']}" : 'el lugar de siempre',
            $service['batches'] !== [] ? implode(' + ', $service['batches']) : 'los vientres',
            $service['bulls'] !== [] ? implode(', ', $service['bulls']) : 'de la orden',
        ];
    }

    private function insideWindow(?string $lastInboundAt, DateTimeImmutable $today): bool
    {
        return $lastInboundAt !== null && strtotime($lastInboundAt) >= time() - self::WINDOW_HOURS * 3600
            && $today->format('Y-m-d') === date('Y-m-d');
    }

    private function daysBetween(string $from, DateTimeImmutable $to): int
    {
        return (int) (new DateTimeImmutable(substr($from, 0, 10)))->diff($to)->format('%r%a');
    }
}
