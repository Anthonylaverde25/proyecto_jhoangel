<?php

declare(strict_types=1);

namespace App\Application\DTOs;

/**
 * The unit or presentation a read line is loaded in, for the item it was resolved to (Delivery I).
 * Only MATCHED and SINGLE_OPTION are set on the line; SUGGESTED waits for the user's click; the rest
 * leave it empty and say why (AGENTS.md §5.D).
 */
final readonly class PaperUnitResolution
{
    /** Written as a unit on the paper, one option. */
    public const MATCHED = 'MATCHED';
    /** From the description or a content without unit: the user confirms it. */
    public const SUGGESTED = 'SUGGESTED';
    /** Nothing on the paper, but the item admits one option only. */
    public const SINGLE_OPTION = 'SINGLE_OPTION';
    public const NOT_PRINTED = 'NOT_PRINTED';
    public const NO_MATCH = 'NO_MATCH';
    public const AMBIGUOUS = 'AMBIGUOUS';

    public const KIND_UNIT = 'UNIT';
    public const KIND_PRESENTATION = 'PRESENTATION';

    /** Where the paper says it. */
    public const BASIS_PRINTED = 'PRINTED';
    public const BASIS_DESCRIBED = 'DESCRIBED';
    public const BASIS_NONE = 'NONE';

    /** Why nothing was set. */
    public const REASON_UNKNOWN_UNIT = 'UNKNOWN_UNIT';
    public const REASON_INCOMPATIBLE_UNIT = 'INCOMPATIBLE_UNIT';
    public const REASON_NO_PRESENTATION = 'NO_PRESENTATION';
    public const REASON_CONTENT_MISMATCH = 'CONTENT_MISMATCH';

    /**
     * @param list<int> $candidates presentations of the container the paper names, when it did not decide.
     */
    public function __construct(
        public string $status,
        public string $basis,
        public ?string $kind = null,
        public ?int $id = null,
        public ?string $reason = null,
        public array $candidates = [],
    ) {
    }

    public function withStatus(string $status, string $basis): self
    {
        return new self($status, $basis, $this->kind, $this->id, $this->reason, $this->candidates);
    }
}
