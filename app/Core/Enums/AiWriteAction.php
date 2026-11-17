<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** Every write an AI channel may perform (RestrictMcpTokenScope::ALLOWED_WRITES), as recorded in ai_client_writes. */
enum AiWriteAction: string
{
    case WEIGHING_RECORD = 'weighing.record';
    case CATEGORY_CHANGE = 'category.change';
    case DEATH_RECORD = 'death.record';
    case CONSUMPTION_RECORD = 'consumption.record';
    case TASK_CREATE = 'task.create';
    case TASK_UPDATE = 'task.update';
    case TACTO_DIAGNOSE = 'tacto.diagnose';
    case SERVICE_ORDER_CLOSE = 'service_order.close';

    public function label(): string
    {
        return match ($this) {
            self::WEIGHING_RECORD => 'Pesada',
            self::CATEGORY_CHANGE => 'Cambio de categoría',
            self::DEATH_RECORD => 'Muerte',
            self::CONSUMPTION_RECORD => 'Consumo en lote',
            self::TASK_CREATE => 'Tarea creada',
            self::TASK_UPDATE => 'Tarea editada',
            self::TACTO_DIAGNOSE => 'Tacto',
            self::SERVICE_ORDER_CLOSE => 'Cierre de orden de servicio',
        };
    }
}
