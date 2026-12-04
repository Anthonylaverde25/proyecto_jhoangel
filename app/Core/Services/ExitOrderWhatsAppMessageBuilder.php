<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\ExitOrderEntity;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm exit order for a staff member.
 */
final class ExitOrderWhatsAppMessageBuilder
{
    public function build(ExitOrderEntity $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de egreso *{$order->getCode()}*:",
            '',
        ];

        $buyer = $order->getBuyerName();
        if ($buyer !== null && trim($buyer) !== '') {
            $lines[] = "• *Comprador:* {$buyer}";
        }

        $lines[] = '• *Fecha de egreso:* ' . self::formatDate($order->getExitDate());

        $pending = $order->pendingCount();
        $planned = $order->getPlannedHeadCount();
        $exited = $order->exitedCount();
        $headSummary = $exited > 0
            ? "{$pending} pendientes (de {$planned} planificadas, {$exited} ya cargadas)"
            : "{$planned} " . ($planned === 1 ? 'animal' : 'animales');
        $lines[] = "• *Hacienda:* {$headSummary}";

        if ($order->getObservations() !== null && trim($order->getObservations()) !== '') {
            $lines[] = '• *Observaciones:* ' . trim($order->getObservations());
        }

        $lines[] = '';
        $lines[] = 'Cualquier novedad avisame.';

        return implode("\n", $lines);
    }

    private static function formatDate(string $date): string
    {
        $parts = explode('-', substr($date, 0, 10));

        return count($parts) === 3 ? "{$parts[2]}/{$parts[1]}/{$parts[0]}" : $date;
    }
}
