<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderStatus;

/**
 * Days a female was with the bulls of another order with no tacto of hers there: she may have
 * conceived in them, so they count for her possible sires and for the conception her months imply.
 */
final readonly class OtherServiceExposure
{
    public function __construct(
        public int $femaleId,
        public int $orderId,
        public string $orderCode,
        public ServiceOrderStatus $orderStatus,
        public string $from,
        public ?string $until,
        public ServiceEntryKind $kind,
        /** Her row there still waits for a tacto (false: declared without diagnosis). */
        public bool $pending,
    ) {
    }

    /** Over on that day: nothing after it can make her pregnant there. */
    public function endedBy(string $day): bool
    {
        return $this->until !== null && $this->until <= $day;
    }

    /** @return array{from: string, until: string} the days she could conceive there, up to that day */
    public function window(string $onDay): array
    {
        return ['from' => $this->from, 'until' => $this->until ?? $onDay];
    }
}
