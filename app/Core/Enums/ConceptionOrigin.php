<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** When a female got pregnant, as the user says it at the closing of the order she was checked in. */
enum ConceptionOrigin: string
{
    /** With the bulls she was with before this service. */
    case BEFORE = 'BEFORE';
    /** In this service: the months of the tacto are approximate. */
    case IN_SERVICE = 'IN_SERVICE';
}
