<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceReminders;

use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Enums\ServiceReminderStatus;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderReminderRepository;
use App\Core\Services\ServiceReminderReply;

/**
 * The answer to a service location reminder (P27), from its WhatsApp buttons. «Sí» records the
 * confirmation; «Hubo cambios» records it and asks what changed: the next message goes to the
 * assistant, which moves, rotates or withdraws with its own confirmation and the real date. Either
 * answer closes an open «Lugar del servicio sin confirmar». A late answer still counts.
 */
final class AnswerServiceLocationReminderUseCase
{
    public function __construct(
        private readonly IServiceOrderReminderRepository $reminders,
        private readonly IServiceOrderIncidentRepository $incidents,
    ) {
    }

    /**
     * @return array{company_id: int, reply: string}|null null when the reminder is not this user's
     */
    public function __invoke(int $reminderId, string $answer, int $userId): ?array
    {
        $reminder = $this->reminders->find($reminderId);
        if ($reminder === null || $reminder['recipient_user_id'] !== $userId) {
            return null;
        }
        $code = $reminder['code'];
        if ($reminder['status']->isAnswered()) {
            return ['company_id' => $reminder['company_id'], 'reply' => "Ya tengo tu respuesta sobre {$code}. Si cambió algo, contámelo y lo registramos."];
        }

        $changes = $answer === ServiceReminderReply::CHANGES;
        $this->reminders->answer($reminderId, $changes ? ServiceReminderStatus::CHANGES : ServiceReminderStatus::CONFIRMED);
        $incidentId = $this->incidents->openForOrder($reminder['service_order_id'], ServiceOrderIncidentType::LOCATION_UNCONFIRMED);
        if ($incidentId !== null) {
            $this->incidents->resolve($incidentId, $changes ? 'Respondió por WhatsApp: hubo cambios.' : 'Confirmado por WhatsApp.', $userId);
        }

        return [
            'company_id' => $reminder['company_id'],
            'reply' => $changes
                ? "Contame qué cambió en {$code} y desde cuándo (por ejemplo: «los pasamos al Potrero Norte ayer» o «sacamos los toros el lunes») y lo registramos."
                : "Listo, quedó confirmado que {$code} sigue igual. Gracias.",
        ];
    }
}
