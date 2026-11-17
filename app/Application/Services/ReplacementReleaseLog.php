<?php

declare(strict_types=1);

namespace App\Application\Services;

/**
 * What ReplacementReleaseOnFattening changed during one request: the replacement heifers that
 * stopped being replacement because they went to Invernada. One per request (scoped), read by the
 * HTTP layer to ask the user for confirmation before the movement is kept.
 */
final class ReplacementReleaseLog
{
    /** @var array<int, array{caravan_id: int, identification: string, from_label: string, to_label: string, target_batch_id: ?int, target_batch_name: string, target_activity_name: string}> by caravan id */
    private array $rows = [];

    /**
     * @param array{caravan_id: int, identification: string, from_label: string, to_label: string, target_batch_id: ?int, target_batch_name: string, target_activity_name: string} $row
     */
    public function add(array $row): void
    {
        $this->rows[$row['caravan_id']] = $row;
    }

    /** @return list<array{caravan_id: int, identification: string, from_label: string, to_label: string, target_batch_id: ?int, target_batch_name: string, target_activity_name: string}> */
    public function rows(): array
    {
        return array_values($this->rows);
    }

    public function reset(): void
    {
        $this->rows = [];
    }
}
