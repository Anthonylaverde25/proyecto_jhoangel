<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\TaskEntity;
use App\Core\ValueObjects\TaskProviderRef;
use DateTimeImmutable;

/**
 * Formats a concise, field-ready WhatsApp message describing a company task for a staff member,
 * including the company header, deadline/schedule, urgency, and related providers when present.
 */
final class TaskWhatsAppMessageBuilder
{
    public function build(
        TaskEntity $task,
        string $companyName,
        string $recipientFirstName,
        ?DateTimeImmutable $today = null,
    ): string {
        $headerCompany = trim($companyName) !== '' ? trim($companyName) : 'Nuestra empresa';
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            "*{$headerCompany}* — Nueva tarea asignada",
            '',
            $greeting,
            'Te compartimos el detalle de la siguiente tarea:',
            '',
            '• *Tarea:* ' . trim($task->getDescription()),
            '• *Urgencia:* ' . $task->getUrgency()->label(),
            '• *Plazo:* ' . self::formatSchedule($task->getScheduledFor(), $today ?? new DateTimeImmutable('today')),
        ];

        $providers = $task->getProviders();
        if ($providers !== []) {
            $names = array_map(
                static fn (TaskProviderRef $provider): string => $provider->name,
                $providers
            );
            $lines[] = '• *Proveedores:* ' . implode(', ', $names);
        }

        $lines[] = '';
        $lines[] = 'Cuando la completes o si surge alguna novedad, avisanos.';

        return implode("\n", $lines);
    }

    private static function formatSchedule(?DateTimeImmutable $scheduledFor, DateTimeImmutable $today): string
    {
        if ($scheduledFor === null) {
            return 'Sin fecha límite';
        }

        $formatted = $scheduledFor->format('d/m/Y');
        $scheduledDay = $scheduledFor->format('Y-m-d');
        $todayDay = $today->format('Y-m-d');

        if ($scheduledDay === $todayDay) {
            return "{$formatted} (Hoy)";
        }

        if ($scheduledDay < $todayDay) {
            return "{$formatted} (Vencida)";
        }

        return $formatted;
    }
}
