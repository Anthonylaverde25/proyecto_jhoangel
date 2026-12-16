<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\HeiferDestination;
use App\Core\Enums\ServiceEntryKind;

/**
 * What the place review settled for a start: the batches served (with the ones included), where the
 * unfit females go, which batches move out and what was left with the bulls on purpose.
 */
final class ServicePlacePlan
{
    /** @var array<string, array{caravan_ids: list<int>, batch_id: int}> group key => females set aside */
    public array $setAside = [];

    /** @var array<int, array{batch_id: int, paddock_id: int, entry: ?ServiceEntryKind}> by batch; entry: how it stands with the bulls of that paddock */
    public array $moves = [];

    /** @var list<array{group: string, batch_id: ?int, caravans: list<array{id: int, tag: string}>, reason: ?string}> */
    public array $accepted = [];

    /** @var list<int> other batches left with the bulls: served without being the ones the service is for */
    public array $acceptedBatchIds = [];

    /** @var list<int> bulls of the planned services given up that the user sends with their batches */
    public array $planBullIds = [];

    /** @var array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> what the heifers are for, by batch */
    public array $heifers = [];

    /**
     * @param list<int> $servedBatchIds the batches to serve, the included ones too
     */
    public function __construct(
        public readonly array $servedBatchIds,
        public readonly ?int $paddockId,
    ) {
    }

    /** How a batch moved out stands with the bulls of the paddock it goes to. */
    public function enterElsewhere(int $batchId, ServiceEntryKind $kind): ?string
    {
        if (isset($this->moves[$batchId])) {
            $this->moves[$batchId]['entry'] = $kind;
        }

        return null;
    }

    /** What was answered for each batch that meets the bulls in this place. */
    public function entries(): ServiceEntryAnswers
    {
        return new ServiceEntryAnswers(
            array_fill_keys($this->servedBatchIds, ServiceEntryKind::CHOSEN) + array_fill_keys($this->acceptedBatchIds, ServiceEntryKind::UNPLANNED),
            $this->acceptedFemaleIds(),
            $this->planBullIds,
            $this->heifers
        );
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
