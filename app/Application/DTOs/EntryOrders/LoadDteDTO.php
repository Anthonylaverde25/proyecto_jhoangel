<?php

declare(strict_types=1);

namespace App\Application\DTOs\EntryOrders;

/**
 * A DTE as loaded from the screen: the document and how many head it declares. No caravans: they
 * are written down when the animals arrive. The number and date are required: every movement of
 * bovines is covered by its DT-e.
 */
final readonly class LoadDteDTO
{
    public function __construct(
        public ?string $dteNumber,
        public ?string $dteDate,
        public int $headCount,
        public ?string $observations,
        /** Why the DTE declares more head than the purchase: written on the excess incident. */
        public ?string $excessReason = null
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $observations = trim((string) ($data['observations'] ?? ''));
        $excessReason = trim((string) ($data['excess_reason'] ?? ''));

        return new self(
            dteNumber: strtoupper(trim((string) ($data['dte_number'] ?? ''))),
            dteDate: (string) ($data['dte_date'] ?? ''),
            headCount: (int) $data['head_count'],
            observations: $observations !== '' ? $observations : null,
            excessReason: $excessReason !== '' ? $excessReason : null
        );
    }
}
