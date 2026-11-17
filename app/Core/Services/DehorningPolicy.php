<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\DehorningStatus;
use App\Core\ValueObjects\DehorningRecord;

final class DehorningPolicy
{
    /** @var list<string> */
    public const MALE_CATEGORIES = ['TERNERO', 'NOVILLITO', 'NOVILLO', 'TORITO', 'TORO'];

    /**
     * Resolves the dehorning status of an animal.
     * Returns null for females because this module applies only to males.
     */
    public function status(AnimalSex $sex, bool $hasActiveDehorning): ?DehorningStatus
    {
        if ($sex === AnimalSex::FEMALE) {
            return null;
        }

        return $hasActiveDehorning
            ? DehorningStatus::DEHORNED
            : DehorningStatus::NOT_RECORDED;
    }

    /**
     * Explains why the animal cannot be dehorned, or returns null if eligible.
     */
    public function refusal(AnimalSex $sex, ?string $categoryCode, ?DehorningRecord $active): ?string
    {
        if ($sex === AnimalSex::FEMALE) {
            return 'sólo se descornan machos';
        }

        if ($categoryCode === null || trim($categoryCode) === '') {
            return 'asigná la categoría primero';
        }

        $code = strtoupper(trim($categoryCode));

        if (!in_array($code, self::MALE_CATEGORIES, true)) {
            return 'sólo se descornan machos de categoría TERNERO, NOVILLITO, NOVILLO, TORITO o TORO';
        }

        if ($active !== null) {
            $formattedDate = date('d/m/Y', strtotime($active->dehornedOn));

            return "ya está descornado desde {$formattedDate}";
        }

        return null;
    }
}
