<?php

declare(strict_types=1);

namespace App\Application\Services;

/**
 * What the place review settled for a start: the batches served (with the ones included), where the
 * unfit females go, which batches move out and what was left with the bulls on purpose.
 */
final class ServicePlacePlan
{
    /** @var array<string, array{caravan_ids: list<int>, batch_id: int}> group key => females set aside */
    public array $setAside = [];

    /** @var list<array{batch_id: int, paddock_id: int}> */
    public array $moves = [];

    /** @var list<array{group: string, batch_id: ?int, caravans: list<array{id: int, tag: string}>, reason: ?string}> */
    public array $accepted = [];

    /** @var list<int> other batches left with the bulls: served without being the ones the service is for */
    public array $acceptedBatchIds = [];

    /**
     * @param list<int> $servedBatchIds the batches to serve, the included ones too
     */
    public function __construct(
        public readonly array $servedBatchIds,
        public readonly ?int $paddockId,
    ) {
    }

    /** @return list<int> females left with the bulls on purpose, exposed though not the service's own */
    public function acceptedFemaleIds(): array
    {
        $ids = [];
        foreach ($this->accepted as $accepted) {
            array_push($ids, ...array_column($accepted['caravans'], 'id'));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
