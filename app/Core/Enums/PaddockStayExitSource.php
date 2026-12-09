<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * How a stay was closed. BATCH_EMPTIED is closed by the system (P7) and reopened by itself when the
 * exit that emptied the batch is voided.
 */
enum PaddockStayExitSource: string
{
    case MOVED = 'MOVED';
    case BATCH_EMPTIED = 'BATCH_EMPTIED';
    case MANUAL = 'MANUAL';

    public function label(): string
    {
        return match ($this) {
            self::MOVED => 'Pasó a otro potrero',
            self::BATCH_EMPTIED => 'El lote quedó vacío',
            self::MANUAL => 'Se sacó del potrero',
        };
    }
}
