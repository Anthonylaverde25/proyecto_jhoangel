<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\HeiferDestination;
use App\Core\Enums\ServiceEntryKind;

/**
 * What the user said of each batch that meets the bulls: it enters the service, or it is left with
 * them without planning it. A batch with no answer cannot be put with the bulls.
 */
final readonly class ServiceEntryAnswers
{
    /**
     * @param array<int, ServiceEntryKind> $kinds by batch id
     * @param list<int> $acceptedFemaleIds unfit females of a chosen batch left with the bulls on purpose
     * @param list<int> $planBullIds bulls of the planned services given up that go with their batches
     * @param array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> $heifers what they are for, by batch
     */
    public function __construct(
        private array $kinds = [],
        private array $acceptedFemaleIds = [],
        public array $planBullIds = [],
        public array $heifers = [],
    ) {
    }

    /**
     * @param list<int> $planBullIds
     * @param array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> $heifers
     */
    public static function of(int $batchId, ?ServiceEntryKind $kind, array $planBullIds = [], array $heifers = []): self
    {
        return new self($kind === null ? [] : [$batchId => $kind], [], $planBullIds, $heifers);
    }

    public function kindOf(int $batchId): ?ServiceEntryKind
    {
        return $this->kinds[$batchId] ?? null;
    }

    public function accepts(int $femaleId): bool
    {
        return in_array($femaleId, $this->acceptedFemaleIds, true);
    }
}
