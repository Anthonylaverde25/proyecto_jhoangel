<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\CastrationStatus;
use App\Core\Enums\CategoryChangeCause;

/**
 * Which category a person may give an animal by hand (owner's decision or a load correction).
 *
 * Two levels:
 *  - Always: the category matches the sex; a castrated animal is never TORITO / TORO; a female
 *    that calved is never TERNERO / VAQUILLONA again.
 *  - By cause: going back in age (NOVILLO -> TERNERO, VACA -> VAQUILLONA) is only a load
 *    correction, never a management decision.
 */
final class CategoryTransitionPolicy
{
    private const BULL_CODES = ['TORITO', 'TORO'];
    private const BEFORE_CALVING_CODES = ['TERNERO', 'VAQUILLONA'];

    /** Age stage of each category: a change to a lower stage goes back in time. */
    private const STAGE = [
        'TERNERO' => 0,
        'VAQUILLONA' => 1,
        'NOVILLITO' => 1,
        'TORITO' => 1,
        'VACA' => 2,
        'NOVILLO' => 2,
        'TORO' => 2,
    ];

    /**
     * Why the change is refused, or null when it is allowed.
     *
     * @param string      $toSex       the target category's sex: 'M', 'H' or 'BOTH'
     * @param string|null $castratedOn the date of the active castration event, if any
     */
    public function refusal(
        AnimalSex $sex,
        ?string $fromCode,
        ?string $fromName,
        string $toCode,
        string $toName,
        string $toSex,
        ?CastrationStatus $castrationStatus,
        ?string $castratedOn,
        bool $hasCalved,
        CategoryChangeCause $cause
    ): ?string {
        $from = $this->normalize($fromCode);
        $to = $this->normalize($toCode);

        if ($toSex !== 'BOTH' && $toSex !== $sex->value) {
            return $sex === AnimalSex::FEMALE
                ? "es hembra: no puede ser {$toName}"
                : "es macho: no puede ser {$toName}";
        }

        if ($castrationStatus === CastrationStatus::CASTRATED && in_array($to, self::BULL_CODES, true)) {
            if ($castratedOn !== null) {
                $date = date('d/m/Y', (int) strtotime($castratedOn));

                return "está castrado desde el {$date}: no puede ser {$toName}. Si la castración se cargó por error, anulala desde la ficha";
            }

            // Castrated only because of its category: if that category was a load mistake, it can be fixed.
            if ($cause !== CategoryChangeCause::CORRECTION) {
                return "es {$fromName} (castrado): no puede pasar a {$toName}. Si se cargó mal, elegí «Corrección de carga»";
            }
        }

        if ($hasCalved && in_array($to, self::BEFORE_CALVING_CODES, true)) {
            return "ya tiene un parto registrado: no vuelve a {$toName}";
        }

        if ($cause !== CategoryChangeCause::CORRECTION && $this->goesBack($from, $to)) {
            return "pasar de {$fromName} a {$toName} es volver atrás: sólo se hace como «Corrección de carga»";
        }

        return null;
    }

    /** Whether the target category comes before the current one in the animal's life. */
    public function goesBack(?string $fromCode, string $toCode): bool
    {
        $from = self::STAGE[$this->normalize($fromCode)] ?? null;
        $to = self::STAGE[$this->normalize($toCode)] ?? null;

        return $from !== null && $to !== null && $to < $from;
    }

    /** Whether the category is a bull's: a bull working in an open service order cannot leave it. */
    public function isBull(?string $code): bool
    {
        return in_array($this->normalize($code), self::BULL_CODES, true);
    }

    private function normalize(?string $code): string
    {
        return strtoupper(trim($code ?? ''));
    }
}
