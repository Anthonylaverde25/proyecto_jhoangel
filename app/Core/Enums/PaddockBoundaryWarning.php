<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What a saved outline warns about without blocking it. Overlap with a neighbour (MP5) is not here:
 * the map checks it before saving, the backend does not clip polygons.
 */
enum PaddockBoundaryWarning: string
{
    /** Measured and declared hectares differ more than the threshold (MP4). */
    case AREA_MISMATCH = 'AREA_MISMATCH';
    /** Far from the company's other outlines: most likely drawn somewhere else. */
    case FAR_FROM_FIELD = 'FAR_FROM_FIELD';
    /** Larger than a paddock usually is: it may be real or a drawing mistake. */
    case LARGE_AREA = 'LARGE_AREA';
}
