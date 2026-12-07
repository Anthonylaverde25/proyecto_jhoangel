<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * The header printed on a provider document as the vision model transcribed it and the agent
 * normalized it (Delivery H): the document word's class, its letter and printed ARCA code, point
 * of sale, number and issue date. Never reconciled with the ARCA QR here: the two are compared
 * field by field and the user decides on a difference (AGENTS.md §5.D).
 */
final readonly class PrintedFiscalHeader
{
    public function __construct(
        /** INVOICE | CREDIT_NOTE | DEBIT_NOTE | DELIVERY_NOTE | TICKET, from the printed word. */
        public ?string $kind,
        /** The word as printed ("NOTA DE CRÉDITO"), to show when no type matches it. */
        public ?string $kindText,
        public ?string $letter,
        /** The ARCA code printed under the letter ("CÓD. 91" -> 91). */
        public ?int $typeCode,
        public ?int $pointOfSale,
        public ?int $number,
        /** Y-m-d. */
        public ?string $issuedAt,
    ) {
    }

    /** @param array<string, mixed> $document The agent's "document" block. */
    public static function fromAgentBlock(array $document): self
    {
        $int = static fn (mixed $v): ?int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
        $text = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $date = $text($document['issued_at'] ?? null);

        return new self(
            kind: $text($document['kind'] ?? null),
            kindText: $text($document['kind_text'] ?? null),
            letter: $text($document['letter'] ?? null),
            typeCode: $int($document['type_code'] ?? null),
            pointOfSale: $int($document['point_of_sale'] ?? null),
            number: $int($document['number'] ?? null),
            issuedAt: $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->kind === null && $this->letter === null && $this->typeCode === null
            && $this->pointOfSale === null && $this->number === null && $this->issuedAt === null;
    }
}
