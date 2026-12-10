<?php

declare(strict_types=1);

namespace App\Application\DTOs\Lser01;

/**
 * LSER-01 (Potreros 2.8): the sheet of a planned service order. The header carries the order, the
 * day the bulls went out, the paddock (the planned one unless the operator changed it) and the bulls
 * that actually went; each row is a female with the batch written next to her.
 */
final readonly class Lser01SubmissionDTO
{
    /**
     * @param list<string> $bullTags
     * @param array<int, array{caravana: string, lote_id: ?int, observations: ?string}> $rows
     */
    public function __construct(
        public int $companyId,
        public int $userId,
        public int $serviceOrderId,
        public string $startDate,
        public ?int $paddockId,
        public array $bullTags,
        public ?string $responsable,
        public ?string $observaciones,
        public array $rows
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, int $companyId, int $userId): self
    {
        $rows = [];
        foreach ((array) ($data['rows'] ?? []) as $row) {
            $rows[] = [
                'caravana' => trim((string) ($row['caravana'] ?? '')),
                'lote_id' => isset($row['lote_id']) && $row['lote_id'] !== '' ? (int) $row['lote_id'] : null,
                'observations' => self::nullableString($row['observations'] ?? null),
            ];
        }

        // Blank bull slots of the printed box are not bulls.
        $bulls = array_values(array_filter(
            array_map(static fn ($tag): string => trim((string) $tag), (array) ($data['toros'] ?? [])),
            static fn (string $tag): bool => $tag !== ''
        ));

        return new self(
            companyId: $companyId,
            userId: $userId,
            serviceOrderId: (int) ($data['service_order_id'] ?? 0),
            startDate: (string) ($data['start_date'] ?? ''),
            paddockId: isset($data['paddock_id']) ? (int) $data['paddock_id'] : null,
            bullTags: $bulls,
            responsable: self::nullableString($data['responsable'] ?? null),
            observaciones: self::nullableString($data['observaciones'] ?? null),
            rows: $rows
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
