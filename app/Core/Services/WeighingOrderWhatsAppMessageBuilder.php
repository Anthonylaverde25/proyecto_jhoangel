<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\WeighingOrderEntity;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm weighing order for a staff member.
 */
final class WeighingOrderWhatsAppMessageBuilder
{
    public function build(WeighingOrderEntity $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de pesaje *{$order->getCode()}*:",
            '',
            "• *Tipo:* {$order->getType()->label()}",
        ];

        if ($order->getBatchName() !== null && trim($order->getBatchName()) !== '') {
            $lines[] = "• *Lote:* {$order->getBatchName()}";
        }

        $dateLine = self::formatDate($order->getWeighingDate());
        if ($order->getWeighingTime() !== null && trim($order->getWeighingTime()) !== '') {
            $dateLine .= " ({$order->getWeighingTime()})";
        }
        $lines[] = "• *Fecha:* {$dateLine}";

        $planned = $order->getPlannedHeadCount();
        $weighed = $order->weighedCount();
        $pending = max(0, $planned - $weighed);
        $headSummary = $weighed > 0
            ? "{$pending} pendientes (de {$planned} planificadas, {$weighed} ya pesadas)"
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
