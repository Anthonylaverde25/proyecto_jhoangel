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
    /** The paddock a batch is moved out to has bulls of another service too. */
    public const ENTRY_ELSEWHERE = 'ENTRY_ELSEWHERE';
    /** A bull of the planned service that the batch gives up by entering this one. */
    public const PLAN_BULL = 'PLAN_BULL';
    /** Heifers that go to the service with another destination on record, or with none. */
    public const HEIFERS = 'HEIFERS';
    /** Heifers under the weight of a replacement one, or not weighed. */
    public const HEIFER_WEIGHT = 'HEIFER_WEIGHT';
    public const SERVED = 'SERVED';
    public const BYSTANDERS = 'BYSTANDERS';

    /** Take the unfit females out of the served batch into another batch outside the place. */
    public const SET_ASIDE = 'SET_ASIDE';
    /** Left with the bulls without planning it: the batch, or the unfit females of one in service. */
    public const ACCEPT = 'ACCEPT';
    /** Move the other batch to another paddock. */
    public const MOVE = 'MOVE';
    /** Serve the other batch too. */
    public const INCLUDE = 'INCLUDE';
    /** The planned bull enters the service with its batch. */
    public const BULL_GOES = 'BULL_GOES';
    /** The planned bull stays out: the batch is left with the bulls already there. */
    public const BULL_STAYS = 'BULL_STAYS';

    /** The heifers stay in the herd as future mothers. */
    public const TO_REPLACEMENT = 'TO_REPLACEMENT';
    /** They stay as they are: what they are for is decided after the tacto. */
    public const DECIDE_LATER = 'DECIDE_LATER';

    /** Every answer a question may take. */
    public const ACTIONS = [self::SET_ASIDE, self::ACCEPT, self::MOVE, self::INCLUDE, self::BULL_GOES, self::BULL_STAYS, self::TO_REPLACEMENT, self::DECIDE_LATER];

    /**
     * @param list<array{id: int, tag: string, reason?: string}> $caravans
     * @param list<string> $options
     * @param string|null $default an answer suggested; null = nothing is marked for the user
     * @param array<string, int> $counts
     * @param string|null $note why an option is missing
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
        public ?string $note = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(?PlaceDecision $answer = null): array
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
            'note' => $this->note,
            'answer' => $answer?->action,
        ];
    }
}
