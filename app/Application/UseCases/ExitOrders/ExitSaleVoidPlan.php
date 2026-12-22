<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Entities\BatchEntity;
use App\Core\Entities\CaravanEntity;

/**
 * Everything voiding a sale will undo, read before anything changes. The preview shows its
 * effects; the void carries it out. Built by ExitSaleVoidPlanner.
 */
final readonly class ExitSaleVoidPlan
{
    /**
     * @param array<string, list<string>> $blockers field => messages; the sale cannot be voided while any
     * @param list<array{batch: BatchEntity, date: string, caravans: array<int, CaravanEntity>}> $returns animals going back, by batch and day
     * @param list<int> $staysToReopen paddock stays the sale closed by emptying the batch
     * @param array<int, int> $pregnancies caravan id => gestation closed by the sale
     * @param list<int> $nursing animals nursing again (calves that left, calves weaned by the sale)
     * @param list<array{id: int, until: ?string, reason: ?string}> $exposures service exposures going back
     * @param list<array{weight_id: int, caravan_id: int}> $weighings weighings of the load
     * @param list<int> $caravanIds every animal going back
     * @param list<string> $dteNumbers DTEs loaded on the sale: they stay in force at SENASA
     * @param list<string> $effects what will happen, in the producer's words
     * @param list<array{row_id: int, active: bool}> $bulls bulls the sale took out of a service or a plan
     * @param list<int> $servedBatches served batches the sale stopped, serving again
     * @param list<array{order_id: int, note: string}> $serviceNotes what the void tells each service order
     */
    public function __construct(
        public array $blockers,
        public array $returns,
        public array $staysToReopen,
        public array $pregnancies,
        public array $nursing,
        public array $exposures,
        public array $weighings,
        public array $caravanIds,
        public array $dteNumbers,
        public array $effects,
        public array $bulls = [],
        public array $servedBatches = [],
        public array $serviceNotes = [],
    ) {
    }

    public function isBlocked(): bool
    {
        return $this->blockers !== [];
    }

    /** @return array{can_void: bool, head_count: int, blockers: list<string>, effects: list<string>, dte_numbers: list<string>} */
    public function toPreview(): array
    {
        return [
            'can_void' => !$this->isBlocked(),
            'head_count' => count($this->caravanIds),
            'blockers' => array_values(array_merge(...array_values($this->blockers ?: [[]]))),
            'effects' => $this->effects,
            'dte_numbers' => $this->dteNumbers,
        ];
    }
}
