<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BirthOrderEntity;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm birth order for a staff member.
 */
final class BirthOrderWhatsAppMessageBuilder
{
    public function build(BirthOrderEntity $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de parición *{$order->getCode()}*:",
            '',
        ];

        $period = self::formatPeriod($order->getPeriodStart(), $order->getPeriodEnd());
        if ($period !== null) {
            $lines[] = "• *Período:* {$period}";
        }

        $batchNames = array_values(array_unique(array_filter(
            $order->sourceBatches(),
            static fn (?string $name): bool => $name !== null && trim($name) !== ''
        )));
        if ($batchNames !== []) {
            $lines[] = '• *Lotes:* ' . implode(', ', $batchNames);
        }

        $pending = $order->pendingCount();
        $planned = $order->getPlannedHeadCount();
        $resolved = $order->resolvedCount();
        $overdue = $order->overdueCount();

        $headSummary = $resolved > 0
            ? "{$pending} pendientes (de {$planned} planificados, {$resolved} ya resueltos)"
            : "{$planned} " . ($planned === 1 ? 'vientre' : 'vientres');

        if ($overdue > 0) {
            $headSummary .= ' · ' . $overdue . ($overdue === 1 ? ' vencido' : ' vencidos');
        }

        $lines[] = "• *Vientres:* {$headSummary}";

        if ($order->getObservations() !== null && trim($order->getObservations()) !== '') {
            $lines[] = '• *Observaciones:* ' . trim($order->getObservations());
        }

        $lines[] = '';
        $lines[] = 'Cualquier novedad avisame.';

        return implode("\n", $lines);
    }

    private static function formatPeriod(?string $start, ?string $end): ?string
    {
        if ($start !== null && $end !== null) {
            return self::formatDate($start) . ' al ' . self::formatDate($end);
        }

        if ($start !== null) {
            return 'Desde ' . self::formatDate($start);
        }

        if ($end !== null) {
            return 'Hasta ' . self::formatDate($end);
        }

        return null;
    }

    private static function formatDate(string $date): string
    {
        $parts = explode('-', substr($date, 0, 10));

        return count($parts) === 3 ? "{$parts[2]}/{$parts[1]}/{$parts[0]}" : $date;
    }
}
