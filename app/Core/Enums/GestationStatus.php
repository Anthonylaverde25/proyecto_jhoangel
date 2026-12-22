<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** What the records say today of a female that breeds. */
enum GestationStatus: string
{
    // She carries a current pregnancy.
    case PREGNANT = 'PREGNANT';
    // Her last tacto was empty and she did not go back to service since.
    case EMPTY = 'EMPTY';
    // Never diagnosed, or served again after her last tacto.
    case UNDIAGNOSED = 'UNDIAGNOSED';
}
