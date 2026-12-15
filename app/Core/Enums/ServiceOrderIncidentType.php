<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Facts of a service order that never block the work but must be settled by someone.
 */
enum ServiceOrderIncidentType: string
{
    /** Diagnosed empty, moved out of the service batch, and found pregnant in a later round. */
    case PREGNANT_OUTSIDE_SERVICE_BATCH = 'PREGNANT_OUTSIDE_SERVICE_BATCH';
    /** Moved into a batch under natural service while another order still waits for her tacto. */
    case JOINED_WITH_PENDING_TACTO = 'JOINED_WITH_PENDING_TACTO';
    /** The months declared at the tacto place the conception before her service started or after it ended. */
    case CONCEPTION_OUTSIDE_SERVICE = 'CONCEPTION_OUTSIDE_SERVICE';
    /** Females that should not be with the bulls, left in the place on purpose when the service started (P12). */
    case UNWANTED_EXPOSURE = 'UNWANTED_EXPOSURE';
    /** A batch with females ended up where the order's bulls are and joined the service from that day (P6). */
    case BATCH_JOINED_SERVICE = 'BATCH_JOINED_SERVICE';
    /** Females that should not be served arrived where the order's bulls are (P12, after the start). */
    case UNFIT_JOINED_SERVICE = 'UNFIT_JOINED_SERVICE';
    /** Fertile bulls without an order ended up in a paddock with females (P13/P16). Raised without an order. */
    case UNPLANNED_CROSSING = 'UNPLANNED_CROSSING';
    /** Two orders' bulls ended up in the same paddock (a juntada): each order keeps its own, the females meet both. */
    case SERVICES_JOINED = 'SERVICES_JOINED';
    /** An order ended its service in a juntada and its females stayed with the other order's bulls. */
    case FEMALES_LEFT_WITH_BULLS = 'FEMALES_LEFT_WITH_BULLS';
    /** P27: two WhatsApp reminders in a row without an answer about where the service is. */
    case LOCATION_UNCONFIRMED = 'LOCATION_UNCONFIRMED';

    public function label(): string
    {
        return match ($this) {
            self::PREGNANT_OUTSIDE_SERVICE_BATCH => 'Preñada fuera del lote de servicio',
            self::JOINED_WITH_PENDING_TACTO => 'Entró al servicio con tacto pendiente',
            self::CONCEPTION_OUTSIDE_SERVICE => 'Concepción fuera del servicio',
            self::UNWANTED_EXPOSURE => 'Exposición no deseada aceptada',
            self::BATCH_JOINED_SERVICE => 'Lote que se sumó al servicio',
            self::UNFIT_JOINED_SERVICE => 'No aptas que llegaron al servicio',
            self::UNPLANNED_CROSSING => 'Cruce no planificado',
            self::LOCATION_UNCONFIRMED => 'Lugar del servicio sin confirmar',
            self::SERVICES_JOINED => 'Servicios juntos en un potrero',
            self::FEMALES_LEFT_WITH_BULLS => 'Hembras con toros de otra orden',
        };
    }

    /**
     * What the user can do from the incident besides writing a resolution.
     *
     * @return list<string>
     */
    public function actions(): array
    {
        return match ($this) {
            self::UNWANTED_EXPOSURE, self::UNFIT_JOINED_SERVICE => ['SET_ASIDE'],
            self::BATCH_JOINED_SERVICE, self::SERVICES_JOINED, self::FEMALES_LEFT_WITH_BULLS => ['VIEW_ORDER'],
            self::UNPLANNED_CROSSING => ['REGISTER_SERVICE', 'ALREADY_SEPARATED'],
            self::CONCEPTION_OUTSIDE_SERVICE => ['REGISTER_SERVICE'],
            default => [],
        };
    }
}
