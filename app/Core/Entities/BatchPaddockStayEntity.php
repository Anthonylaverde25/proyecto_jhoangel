<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Exceptions\PaddockException;

/**
 * A batch in a paddock between two dates. The open stay (leftOn null) is the batch's current paddock
 * (P26). Dates are calendar days in the company's time zone, never hours.
 */
final readonly class BatchPaddockStayEntity
{
    public function __construct(
        public int $id,
        public int $companyId,
        public int $batchId,
        public int $paddockId,
        public string $enteredOn,
        public ?string $leftOn,
        public PaddockStaySource $source,
        public ?PaddockStayExitSource $exitSource,
        public ?int $movedByUserId,
        public ?string $paddockName = null,
        public ?string $batchName = null,
        public ?string $wentToPaddockName = null,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->leftOn === null;
    }

    /** The day it can be closed on: never before it started. */
    public function assertCanCloseOn(string $date): void
    {
        if ($date < $this->enteredOn) {
            $paddock = $this->paddockName ?? 'el potrero';
            throw PaddockException::on('date', "La fecha no puede ser anterior al {$this->enteredOnLabel()}, cuando el lote entró a {$paddock}.");
        }
    }

    public function enteredOnLabel(): string
    {
        return \DateTimeImmutable::createFromFormat('Y-m-d', $this->enteredOn)?->format('d/m/Y') ?? $this->enteredOn;
    }
}
