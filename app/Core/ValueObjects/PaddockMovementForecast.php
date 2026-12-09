<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What a movement of animals means for the paddocks, said before it is confirmed (P7):
 * the batches it leaves empty (they leave their paddock) and the destination batches that are in
 * no paddock (the screen asks where they go, suggesting the last one).
 */
final readonly class PaddockMovementForecast
{
    /**
     * @param list<array{batch_id: int, batch_name: string, paddock_id: int, paddock_name: string, message: string}> $notices
     * @param list<array{batch_id: int, batch_name: string, last_paddock: array{id: int, name: string}|null}> $prompts
     */
    public function __construct(
        public array $notices,
        public array $prompts,
    ) {
    }
}
