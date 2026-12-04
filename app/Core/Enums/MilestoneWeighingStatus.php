<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** Where the milestone weight of one calf stands. */
enum MilestoneWeighingStatus: string
{
    /** Born or weaned without weight: "se pesa después". */
    case PENDING = 'PENDING';
    /** Weighed at the event or within its scale. */
    case WEIGHED = 'WEIGHED';
    /** The scale ran out without a weight: the milestone weight is lost. */
    case EXPIRED = 'EXPIRED';
}
