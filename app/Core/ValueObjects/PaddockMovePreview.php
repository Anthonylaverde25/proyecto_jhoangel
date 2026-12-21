<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;

/**
 * What a move will do, before it is written: the stay that closes, the paddock it enters (null =
 * taken out of every paddock), who it will share the place with, and the warnings. The screen and
 * the AI "review" mode show the same thing.
 */
final readonly class PaddockMovePreview
{
    /**
     * @param list<PaddockBatch> $sharesWith batches already in the target paddock
     * @param list<string> $warnings informative: they never stop the move
     * @param array<string, mixed>|null $joinsService the running service the batch joins (H4)
     * @param array{order_id: int, code: string, ended_on: string, bulls: list<array{id: int, tag: string}>}|null $loneBulls bulls an ended service left in the target paddock: the screen proposes a new order
     */
    public function __construct(
        public PaddockBatch $batch,
        public ?BatchPaddockStayEntity $from,
        public ?PaddockEntity $to,
        public string $date,
        public array $sharesWith,
        public array $warnings,
        public ?PaddockMoveService $service = null,
        public ?array $joinsService = null,
        public ?array $loneBulls = null,
    ) {
    }

    /** The same move, telling which service order's bulls are with the batch (P22). */
    public function withService(?PaddockMoveService $service): self
    {
        return new self($this->batch, $this->from, $this->to, $this->date, $this->sharesWith, $this->warnings, $service, $this->joinsService, $this->loneBulls);
    }

    /**
     * The same move, entering where another order's bulls are: the batch joins that service (P6),
     * and a planned service of the batch gives way (H1). Told before the user confirms (H4).
     *
     * @param array{order_id: ?int, code: ?string, options: list<array{order_id: int, code: string}>, planned_orders: list<array<string, mixed>>} $join order_id null: several services there and none chosen yet
     */
    public function withJoin(array $join, string $warning): self
    {
        return new self($this->batch, $this->from, $this->to, $this->date, $this->sharesWith, [...$this->warnings, $warning], $this->service, $join, $this->loneBulls);
    }

    /**
     * The same move, entering where an ended service left its bulls alone: the batch joins nobody,
     * and the screen asks whether a new order starts with it and those bulls.
     *
     * @param array{order_id: int, code: string, ended_on: string, bulls: list<array{id: int, tag: string}>} $lone
     */
    public function withLoneBulls(array $lone): self
    {
        return new self($this->batch, $this->from, $this->to, $this->date, $this->sharesWith, $this->warnings, $this->service, $this->joinsService, $lone);
    }
}
