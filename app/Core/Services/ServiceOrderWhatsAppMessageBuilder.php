<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * Formats a concise, field-ready WhatsApp message describing a service order for a staff member.
 */
final class ServiceOrderWhatsAppMessageBuilder
{
    private const MAX_INLINE_FEMALES = 40;

    /**
     * @param array{
     *   code: string,
     *   status: string,
     *   service_method: string,
     *   service_type: string,
     *   is_controlled_service: bool,
     *   batch_name: string,
     *   farm_name: ?string,
     *   planned_start_date: string,
     *   planned_end_date: ?string,
     *   actual_start_date: ?string,
     *   actual_end_date: ?string,
     *   observations: ?string,
     *   bulls: list<array{id: int, identification: string, breed: ?string, status: string}>,
     *   females: list<array{id: int, identification: string, assigned_male_caravan_id: ?int, exposed_from: ?string, exposed_until: ?string}>
     * } $order
     */
    public function build(array $order, string $recipientFirstName): string
    {
        $greeting = trim($recipientFirstName) !== ''
            ? "Hola {$recipientFirstName}, te comparto los detalles de la orden de servicio *{$order['code']}*:"
            : "Te comparto los detalles de la orden de servicio *{$order['code']}*:";

        $batchLine = $order['farm_name'] !== null && $order['farm_name'] !== ''
            ? "{$order['batch_name']} ({$order['farm_name']})"
            : $order['batch_name'];

        $lines = [
            "*ORDEN DE SERVICIO {$order['code']}*",
            '',
            $greeting,
            '',
            '*Datos generales*',
            "• *Estado:* {$this->statusLabel($order['status'])}",
            "• *Lote:* {$batchLine}",
            "• *Modalidad:* {$this->modalityLabel($order['service_method'], $order['service_type'], $order['is_controlled_service'])}",
            "• *Inicio planificado:* {$order['planned_start_date']}",
        ];

        if ($order['actual_start_date'] !== null && $order['actual_start_date'] !== $order['planned_start_date']) {
            $lines[] = "• *Inicio real:* {$order['actual_start_date']}";
        }
        if ($order['planned_end_date'] !== null) {
            $lines[] = "• *Fin planificado:* {$order['planned_end_date']}";
        }
        if ($order['actual_end_date'] !== null) {
            $lines[] = "• *Fin real:* {$order['actual_end_date']}";
        }

        $isAi = strtoupper($order['service_method']) === 'AI';
        $bulls = $order['bulls'];
        if (!$isAi || $bulls !== []) {
            $lines[] = '';
            $lines[] = $isAi ? '*Toros de repaso*' : '*Reproductores (Toros)*';
            if ($bulls === []) {
                $lines[] = '• _Sin toros asignados_';
            } else {
                foreach ($bulls as $bull) {
                    $detail = "*{$bull['identification']}*";
                    if ($bull['breed'] !== null && $bull['breed'] !== '') {
                        $detail .= " ({$bull['breed']})";
                    }
                    $statusNote = $this->bullStatusNote($bull['status']);
                    if ($statusNote !== null) {
                        $detail .= " — {$statusNote}";
                    }
                    $lines[] = "• {$detail}";
                }
            }
        }

        $females = $order['females'];
        $totalFemales = count($females);
        $exposedFemales = count(array_filter(
            $females,
            static fn (array $female): bool => $female['exposed_from'] !== null && $female['exposed_until'] === null
        ));

        $lines[] = '';
        $lines[] = '*Vientres*';
        $countDetail = ($exposedFemales > 0 && $exposedFemales !== $totalFemales)
            ? "*{$totalFemales}* en la orden ({$exposedFemales} actualmente expuestos)"
            : "*{$totalFemales}*";
        $lines[] = "• *Cantidad:* {$countDetail}";

        if ($totalFemales > 0) {
            $tags = array_map(static fn (array $female): string => $female['identification'], $females);
            $shown = array_slice($tags, 0, self::MAX_INLINE_FEMALES);
            $remaining = $totalFemales - count($shown);
            $suffix = $remaining > 0 ? " … y {$remaining} más" : '';
            $lines[] = '• *Caravanas:* ' . implode(', ', $shown) . $suffix;
        }

        if ($order['is_controlled_service'] && $females !== [] && $bulls !== []) {
            $bullIdentById = [];
            foreach ($bulls as $bull) {
                $bullIdentById[$bull['id']] = $bull['identification'];
            }

            $grouped = [];
            foreach ($females as $female) {
                $maleId = $female['assigned_male_caravan_id'];
                if ($maleId !== null && isset($bullIdentById[$maleId])) {
                    $grouped[$bullIdentById[$maleId]][] = $female['identification'];
                }
            }

            if ($grouped !== []) {
                $lines[] = '';
                $lines[] = '*Distribución (Servicio controlado)*';
                foreach ($grouped as $bullIdent => $cowTags) {
                    $shown = array_slice($cowTags, 0, self::MAX_INLINE_FEMALES);
                    $remaining = count($cowTags) - count($shown);
                    $suffix = $remaining > 0 ? " … y {$remaining} más" : '';
                    $lines[] = "• *Toro {$bullIdent}:* " . implode(', ', $shown) . $suffix;
                }
            }
        }

        $observations = trim((string) ($order['observations'] ?? ''));
        if ($observations !== '') {
            $lines[] = '';
            $lines[] = '*Observaciones*';
            $lines[] = $observations;
        }

        return implode("\n", $lines);
    }

    private function statusLabel(string $status): string
    {
        return match (strtoupper($status)) {
            'PLANNED' => 'Planificada',
            'DRAFT' => 'Borrador',
            'APPROVED' => 'En servicio',
            'BULLS_WITHDRAWN' => 'Torada retirada (pendiente de tacto)',
            'SERVICE_ENDED' => 'Servicio finalizado (pendiente de tacto)',
            'SUCCESS' => 'Completada',
            'REJECTED' => 'Rechazada',
            'CANCELLED' => 'Anulada',
            default => $status,
        };
    }

    private function modalityLabel(string $serviceMethod, string $serviceType, bool $isControlled): string
    {
        if (strtoupper($serviceMethod) === 'AI') {
            return 'Inseminación artificial (IATF)';
        }

        return match (strtolower($serviceType)) {
            'rotation' => 'Monta natural — Rotativo colectivo',
            'multi' => $isControlled
                ? 'Monta natural — Multi-Toro (Servicio controlado)'
                : 'Monta natural — Multi-Toro colectivo',
            default => 'Monta natural — Toro único',
        };
    }

    private function bullStatusNote(string $status): ?string
    {
        return match (strtoupper($status)) {
            'ACTIVE' => null,
            'COMPLETED' => 'retirado',
            'REPLACED' => 'sustituido',
            'RETIRED_INJURED' => 'retirado por lesión',
            'RETIRED_SANITARY' => 'retirado sanitario',
            default => strtolower($status),
        };
    }
}
