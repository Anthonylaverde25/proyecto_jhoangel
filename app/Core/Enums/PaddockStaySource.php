<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Where a batch's entry into a paddock was recorded from (not why it moved). Measures how fresh the
 * paddock data is: if almost every stay comes from the service start, nobody rotates on screen.
 */
enum PaddockStaySource: string
{
    case MANUAL = 'MANUAL';
    case PADDOCK_ROTATION = 'PADDOCK_ROTATION';
    case BATCH_CREATED = 'BATCH_CREATED';
    case BATCH_REFILLED = 'BATCH_REFILLED';
    case AI = 'AI';
    case QUARANTINE = 'QUARANTINE';
    case SERVICE_START = 'SERVICE_START';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Cambio de potrero',
            self::PADDOCK_ROTATION => 'Rotación del potrero',
            self::BATCH_CREATED => 'Alta del lote',
            self::BATCH_REFILLED => 'Ingreso de animales',
            self::AI => 'Asistente de IA',
            self::QUARANTINE => 'Cuarentena',
            self::SERVICE_START => 'Inicio de servicio',
        };
    }
}
