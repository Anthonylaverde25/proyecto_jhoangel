<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** Why a male that is not castrated deserves a look when he lives with females. */
enum MaleExposureStatus: string
{
    /** He reached the age of service. */
    case CAN_SERVE = 'CAN_SERVE';
    /** He reaches it within the company's warning time. */
    case SOON = 'SOON';
    /** No birth date on record: only the rancher can tell. */
    case AGE_UNKNOWN = 'AGE_UNKNOWN';
}
