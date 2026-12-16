<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum CategoryChangeSource: string
{
    case CASTRATION = 'CASTRATION';
    case GESTATION = 'GESTATION';
    // Changed by hand from the web system: no document behind it.
    case MANUAL = 'MANUAL';
    // Changed by an AI client (assistant or MCP) on behalf of the user, after their confirmation.
    case AI = 'AI';
    // Changed by a transfer between activities (registered, executed at the chute or from a sheet).
    case TRANSFER_ORDER = 'TRANSFER_ORDER';
    // Changed when the calf was weaned (an order executed, registered or scanned).
    case WEANING = 'WEANING';
    // Changed by a plain batch movement (closing a service, an empty at the chute, a quick
    // transfer): source_id is the caravan movement.
    case MOVEMENT = 'MOVEMENT';
    // Heifers that became replacement when they went into service: source_id is the order.
    case SERVICE_ORDER = 'SERVICE_ORDER';

    public function label(): string
    {
        return match ($this) {
            self::CASTRATION => 'Castración',
            self::GESTATION => 'Gestación',
            self::MANUAL => 'Manual',
            self::AI => 'Asistente de IA',
            self::TRANSFER_ORDER => 'Orden de transferencia',
            self::WEANING => 'Destete',
            self::MOVEMENT => 'Movimiento de lote',
            self::SERVICE_ORDER => 'Orden de servicio',
        };
    }
}

