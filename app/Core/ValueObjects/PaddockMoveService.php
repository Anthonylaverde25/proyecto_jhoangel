<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * The service order whose bulls are with a batch about to move (P21, P22): the screen asks whether
 * the bulls go with it. By default they go only when every batch the order serves moves too; when
 * one of several leaves, the bulls stay with the rest.
 */
final readonly class PaddockMoveService
{
    /** @param list<array{id: int, name: ?string}> $servedBatches the batches the order serves today */
    public function __construct(
        public int $orderId,
        public string $code,
        public array $servedBatches,
        public bool $bullsGoByDefault,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'order_id' => $this->orderId,
            'code' => $this->code,
            'served_batches' => $this->servedBatches,
            'bulls_go_by_default' => $this->bullsGoByDefault,
        ];
    }
}
