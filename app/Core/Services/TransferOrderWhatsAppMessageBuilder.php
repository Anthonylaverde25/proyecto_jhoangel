<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\TransferOrderDestinationEntity;
use App\Core\Entities\TransferOrderEntity;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm transfer order for a staff member.
 */
final class TransferOrderWhatsAppMessageBuilder
{
    public function build(TransferOrderEntity $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de traslado *{$order->getCode()}*:",
            '',
        ];

        $source = $order->getSourceBatchName() ?? 'Lote origen';
        $destActivity = $order->getDestinationActivityName() ?? 'Otra actividad';
        $lines[] = "• *Movimiento:* {$source} → {$destActivity}";
        $lines[] = '• *Fecha:* ' . self::formatDate($order->getMovementDate());

        $pending = $order->pendingCount();
        $planned = $order->getPlannedHeadCount();
        $moved = $order->movedCount();
        $headSummary = $moved > 0
            ? "{$pending} pendientes (de {$planned} planificadas, {$moved} ya movidas)"
            : "{$planned} " . ($planned === 1 ? 'animal' : 'animales');
        $lines[] = "• *Hacienda:* {$headSummary}";

        $destinationLabels = array_values(array_filter(array_map(
            static fn (TransferOrderDestinationEntity $d): ?string => $d->getResolvedBatchName() ?? $d->getTargetBatchName() ?? $d->getNewBatchName() ?? $d->getLabel(),
            $order->getDestinations()
        )));
        if ($destinationLabels !== []) {
            $lines[] = '• *Lotes destino:* ' . implode(', ', array_unique($destinationLabels));
        }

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
