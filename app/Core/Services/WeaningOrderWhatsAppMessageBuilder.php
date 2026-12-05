<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\WeaningOrderDestinationEntity;
use App\Core\Entities\WeaningOrderEntity;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm weaning order for a staff member.
 */
final class WeaningOrderWhatsAppMessageBuilder
{
    public function build(WeaningOrderEntity $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de destete *{$order->getCode()}*:",
            '',
        ];

        $sourceBatches = array_values(array_filter(array_unique($order->sourceBatches())));
        if ($sourceBatches !== []) {
            $lines[] = '• *Origen:* ' . implode(', ', $sourceBatches);
        }

        if ($order->getWeaningType() !== null) {
            $lines[] = "• *Tipo:* {$order->getWeaningType()->label()}";
        }

        $lines[] = '• *Fecha:* ' . self::formatDate($order->getWeaningDate());

        $pending = $order->pendingCount();
        $planned = $order->getPlannedHeadCount();
        $weaned = $order->weanedCount();
        $headSummary = $weaned > 0
            ? "{$pending} pendientes (de {$planned} planificadas, {$weaned} ya destetadas)"
            : "{$planned} " . ($planned === 1 ? 'cría' : 'crías');
        $lines[] = "• *Hacienda:* {$headSummary}";

        $destinationLabels = array_values(array_filter(array_map(
            static fn (WeaningOrderDestinationEntity $d): ?string => $d->staysInPlace()
                ? WeaningOrderDestinationEntity::STAY_LABEL
                : ($d->getResolvedBatchName() ?? $d->getTargetBatchName() ?? $d->getNewBatchName() ?? $d->getLabel()),
            $order->getDestinations()
        )));
        if ($destinationLabels !== []) {
            $lines[] = '• *Destinos:* ' . implode(', ', array_unique($destinationLabels));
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
