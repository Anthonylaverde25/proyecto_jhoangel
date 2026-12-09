<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

/**
 * One finding of the place review, decided as a group (P12): what it is, how serious, and the
 * ways out the user may pick from.
 */
final readonly class PlaceGroup
{
    /** Stops the start; the only way out is to change the place or move animals first. */
    public const BLOCK = 'BLOCK';
    /** Waits for the user's choice among the options. */
    public const DECIDE = 'DECIDE';
    /** Shown so the user knows; nothing to choose. */
    public const INFO = 'INFO';

    public const OTHER_ORDER = 'OTHER_ORDER';
    public const QUARANTINE = 'QUARANTINE';
    public const FERTILE_MALES = 'FERTILE_MALES';
    public const UNFIT_IN_SERVED = 'UNFIT_IN_SERVED';
    public const OTHER_BATCH = 'OTHER_BATCH';
    public const SERVED = 'SERVED';
    public const BYSTANDERS = 'BYSTANDERS';

    /** Take the unfit females out of the served batch into another batch outside the place. */
    public const SET_ASIDE = 'SET_ASIDE';
    /** Leave them with the bulls on purpose: exposure not wanted, recorded with an incident. */
    public const ACCEPT = 'ACCEPT';
    /** Move the other batch to another paddock. */
    public const MOVE = 'MOVE';
    /** Serve the other batch too. */
    public const INCLUDE = 'INCLUDE';
    /** Serve somewhere else: answered by choosing another place, never at the start itself. */
    public const CHANGE_PLACE = 'CHANGE_PLACE';

    /**
     * @param list<array{id: int, tag: string, reason?: string}> $caravans
     * @param list<string> $options
     * @param array<string, int> $counts
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $severity,
        public ?int $batchId,
        public ?string $batchName,
        public string $message,
        public array $caravans = [],
        public array $options = [],
        public ?string $default = null,
        public array $counts = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind,
            'severity' => $this->severity,
            'batch' => $this->batchId === null ? null : ['id' => $this->batchId, 'name' => $this->batchName],
            'message' => $this->message,
            'caravans' => $this->caravans,
            'options' => $this->options,
            'default' => $this->default,
            'counts' => $this->counts,
        ];
    }
}
