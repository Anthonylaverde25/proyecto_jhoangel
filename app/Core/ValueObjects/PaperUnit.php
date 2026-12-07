<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What a provider document line says about its unit (Delivery I, H1), as the AI agent normalized it:
 * the unit printed in the unit column or next to the quantity, the counting word that opens the
 * description (only a hint) and what one container holds. Nothing here is chosen for the item.
 */
final readonly class PaperUnit
{
    public function __construct(
        /** As printed ("kg", "frascos", "tamb."). */
        public ?string $printedText = null,
        /** Catalog unit code of the printed text (KG, ML, UNIT…). */
        public ?string $printedCode = null,
        /** Container of the printed text (FRASCO, BOLSA…). */
        public ?string $printedContainer = null,
        /** The description's opening word ("Rollos"), when it names a container. */
        public ?string $describedText = null,
        public ?string $describedContainer = null,
        /** What one container holds ("x 500 cc" → 500 and ML); the code is null when unwritten ("x 1000"). */
        public ?float $contentQuantity = null,
        public ?string $contentCode = null,
    ) {
    }

    /**
     * @param mixed $raw The agent's "paper_unit": {printed, described, content}.
     */
    public static function fromAgent(mixed $raw): ?self
    {
        if (!is_array($raw)) {
            return null;
        }

        $text = static fn (mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $printed = is_array($raw['printed'] ?? null) ? $raw['printed'] : [];
        $described = is_array($raw['described'] ?? null) ? $raw['described'] : [];
        $content = is_array($raw['content'] ?? null) ? $raw['content'] : [];
        $quantity = $content['quantity'] ?? null;

        $unit = new self(
            printedText: $text($printed['text'] ?? null, 32),
            printedCode: $text($printed['code'] ?? null, 16),
            printedContainer: $text($printed['container'] ?? null, 16),
            describedText: $text($described['text'] ?? null, 32),
            describedContainer: $text($described['container'] ?? null, 16),
            contentQuantity: (is_int($quantity) || is_float($quantity)) && $quantity > 0 ? (float) $quantity : null,
            contentCode: $text($content['code'] ?? null, 16),
        );

        return $unit->isEmpty() ? null : $unit;
    }

    public function isEmpty(): bool
    {
        return $this->printedText === null && $this->describedContainer === null && $this->contentQuantity === null;
    }
}
