<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Exceptions\WeighingOrderDomainException;

/**
 * The sex a row of a group weighing covers. Only a category of both sexes (Ternero) splits by sex:
 * males and females wean at different weights, so one average would understate one and overstate
 * the other. Null means the whole category, both sexes weighed together.
 */
final class WeighingRowSex
{
    public const MALE = 'M';

    public const FEMALE = 'H';

    /** @throws WeighingOrderDomainException */
    public static function check(?string $sex): ?string
    {
        if ($sex !== null && ! in_array($sex, [self::MALE, self::FEMALE], true)) {
            throw WeighingOrderDomainException::domainError("Sexo de fila inválido: {$sex}.", 'INVALID_ROW_SEX');
        }

        return $sex;
    }

    /** "Ternero · machos", "Ternero · hembras" or the category alone. */
    public static function label(?string $categoryName, ?string $sex): string
    {
        $name = $categoryName ?? 'Sin categoría';

        return match ($sex) {
            self::MALE => "{$name} · machos",
            self::FEMALE => "{$name} · hembras",
            default => $name,
        };
    }

    /** Whether an animal of this sex belongs to a row of that sex. */
    public static function covers(?string $rowSex, string $animalSex): bool
    {
        return $rowSex === null || $rowSex === $animalSex;
    }
}
