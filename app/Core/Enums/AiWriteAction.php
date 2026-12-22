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
    case BULLS_WITHDRAW = 'service_order.bulls_withdraw';
    case ENTRY_DTE_LOAD = 'entry_dte.load';
    case ENTRY_DTE_CORRECT = 'entry_dte.correct';
    case ENTRY_RECEIVE = 'entry.receive';
    case ENTRY_IDENTIFY = 'entry.identify';
    case BIRTH_REGISTER = 'birth.register';
    case CALF_TAG = 'calf.tag';
    case ABORTION_RECORD = 'abortion.record';
    case WEANING_REGISTER = 'weaning.register';
    case WEANING_EXECUTE = 'weaning.execute';
    case PADDOCK_MOVE = 'paddock.move';
    case PADDOCK_ROTATE = 'paddock.rotate';
    case BATCH_WEIGHING = 'batch.weighing';
    case PADDOCK_WEIGHING = 'paddock.weighing';
    case UNPLANNED_SERVICE_REGISTER = 'service_order.unplanned';
    case BREEDING_STEP = 'batch.breeding_step';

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
            self::BULLS_WITHDRAW => 'Retiro de toros',
            self::ENTRY_DTE_LOAD => 'DTE de ingreso',
            self::ENTRY_DTE_CORRECT => 'Corrección de cabezas del DTE',
            self::ENTRY_RECEIVE => 'Recepción de hacienda',
            self::ENTRY_IDENTIFY => 'Registro de caravanas de ingreso',
            self::BIRTH_REGISTER => 'Parto',
            self::CALF_TAG => 'Caravaneo de cría',
            self::ABORTION_RECORD => 'Aborto',
            self::WEANING_REGISTER => 'Destete',
            self::WEANING_EXECUTE => 'Destete con orden',
            self::PADDOCK_MOVE => 'Cambio de potrero',
            self::PADDOCK_ROTATE => 'Rotación de potrero',
            self::BATCH_WEIGHING => 'Pesada de lote',
            self::PADDOCK_WEIGHING => 'Pesada de potrero',
            self::UNPLANNED_SERVICE_REGISTER => 'Cruce registrado como servicio',
            self::BREEDING_STEP => 'Paso a Cría',
        };
    }
}
