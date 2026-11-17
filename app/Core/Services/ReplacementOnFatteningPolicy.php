<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * An animal kept for replacement (Vaquillona / Reposición) that is sent to fattening stops being
 * replacement: a batch of Invernada is fattened for slaughter, so a future breeding female has no
 * place there. She keeps her category (still a Vaquillona) and loses the replacement subcategory.
 *
 * The movement is never refused: the screen tells the user what will change and the user confirms.
 */
final class ReplacementOnFatteningPolicy
{
    /** Subcategory codes that mean "kept for replacement". */
    public const REPLACEMENT_SUBCATEGORIES = ['REPOSICION'];

    public const FATTENING_ACTIVITY = 'INVERNADA';

    public function releases(?string $subcategoryCode, ?string $destinationActivityCode): bool
    {
        return $this->isReplacement($subcategoryCode)
            && strtoupper(trim((string) $destinationActivityCode)) === self::FATTENING_ACTIVITY;
    }

    public function isReplacement(?string $subcategoryCode): bool
    {
        return in_array(strtoupper(trim((string) $subcategoryCode)), self::REPLACEMENT_SUBCATEGORIES, true);
    }
}
