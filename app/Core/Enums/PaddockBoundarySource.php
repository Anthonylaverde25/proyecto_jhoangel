<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** How an outline version got into the system. */
enum PaddockBoundarySource: string
{
    /** Drawn on the satellite map. */
    case DRAWN = 'DRAWN';
    /** Read from a file (KML/KMZ, next delivery). */
    case IMPORTED = 'IMPORTED';
}
