<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\EntryOrderCategoryEntity;
use App\Core\Entities\EntryOrderDestinationEntity;
use App\Core\Entities\EntryOrderEntity;
use App\Core\ValueObjects\EntryDestinationPlan;

/**
 * Formats a concise, field-ready WhatsApp message describing a firm entry order for a staff member.
 */
final class EntryOrderWhatsAppMessageBuilder
{
    public function build(EntryOrderEntity $order, string $recipientFirstName): string
    {
        $troop = $order->getTroop();
        $greeting = trim($recipientFirstName) !== '' ? "Hola {$recipientFirstName}," : 'Hola,';

        $lines = [
            $greeting,
            "Te paso la orden de ingreso *{$order->getCode()}*:",
            '',
        ];

        $provider = $order->name('provider');
        $farm = $order->name('farm');
        if ($provider !== null && $provider !== '') {
            $origin = $farm !== null && $farm !== '' ? "{$provider} ({$farm})" : $provider;
            $lines[] = "• *Proveedor:* {$origin}";
        }

        $lines[] = '• *Fecha de compra:* ' . self::formatDate($troop->purchaseDate);

        if ($troop->headCount !== null) {
            $categories = array_map(
                static fn (EntryOrderCategoryEntity $c): string => $c->getLabel(),
                array_values($troop->categoriesByPosition())
            );
            $summary = $categories !== [] ? implode(', ', $categories) : "{$troop->headCount} cabezas";
            $lines[] = "• *Tropa:* {$troop->headCount} cab. ({$summary})";
        }

        $destinations = array_map(
            static fn (EntryOrderDestinationEntity $rule): string => EntryDestinationPlan::labelOf($rule, $troop) . ' → ' . ($rule->getBatchName() ?? 'Lote destino'),
            $order->getDestinations()->rules()
        );
        if ($destinations !== []) {
            $lines[] = '• *Destino:* ' . implode('; ', $destinations);
        } elseif ($order->getBatchName() !== null) {
            $lines[] = "• *Lote de tránsito:* {$order->getBatchName()}";
        }

        $pendingLine = self::pendingLine($order);
        if ($pendingLine !== null) {
            $lines[] = "• *Pendiente:* {$pendingLine}";
        }

        if ($troop->observations !== null && trim($troop->observations) !== '') {
            $lines[] = '• *Observaciones:* ' . trim($troop->observations);
        }

        $lines[] = '';
        $lines[] = 'Cualquier novedad avisame.';

        return implode("\n", $lines);
    }

    private static function pendingLine(EntryOrderEntity $order): ?string
    {
        if ($order->inTransitCount() > 0) {
            $inTransit = $order->inTransitCount();

            return "recibir {$inTransit} " . ($inTransit === 1 ? 'cabeza en tránsito' : 'cabezas en tránsito');
        }

        if ($order->uncaravanedCount() > 0) {
            $uncaravaned = $order->uncaravanedCount();

            return "identificar {$uncaravaned} " . ($uncaravaned === 1 ? 'caravana pendiente' : 'caravanas pendientes');
        }

        if ($order->pendingDteCount() > 0) {
            $pendingDte = $order->pendingDteCount();

            return "cargar DTE ({$pendingDte} cab. por declarar)";
        }

        return null;
    }

    private static function formatDate(string $date): string
    {
        $parts = explode('-', substr($date, 0, 10));

        return count($parts) === 3 ? "{$parts[2]}/{$parts[1]}/{$parts[0]}" : $date;
    }
}
