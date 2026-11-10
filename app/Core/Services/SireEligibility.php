<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\CastrationStatus;
use App\Core\ValueObjects\SireFacts;
use DateTimeImmutable;

/**
 * Whether a male could have sired a calf conceived in a given window: he was old enough to serve
 * and not castrated yet. The current category alone is not enough: a calf today was never a sire,
 * but a steer today may have served as a young bull and been castrated afterwards. What is not
 * known never excludes him: a bought bull without a birth date is still offered.
 */
final class SireEligibility
{
    /** The youngest a bull can serve: a precocious young bull, so no real sire is ever hidden. */
    public const MIN_SERVICE_AGE_MONTHS = 10;

    private const CALF_CATEGORY = 'TERNERO';

    public function __construct(private readonly CastrationPolicy $castration)
    {
    }

    /**
     * The span in which he could sire: from the day he reached service age (null when his birth is
     * unknown) to the day he was castrated (null while intact). Null when he never could: a calf,
     * or a steer whose castration was never registered.
     *
     * @return array{from: ?string, until: ?string}|null
     */
    public function fertilePeriod(SireFacts $male): ?array
    {
        if ($this->isCalf($male) || $this->castratedWithoutDate($male)) {
            return null;
        }

        return [
            'from' => $this->serviceAgeDate($male),
            'until' => $male->castratedOn,
        ];
    }

    /**
     * Why he could not have sired a calf conceived in the window, or null when he could.
     *
     * @param array{from: string, to: string} $window
     */
    public function refusal(SireFacts $male, array $window): ?string
    {
        $tag = $male->identification;

        if ($this->isCalf($male)) {
            return "{$tag} es ternero: no tenía edad para servir.";
        }
        if ($this->castratedWithoutDate($male)) {
            $category = mb_strtolower($male->categoryName ?? 'castrado');

            return "{$tag} es {$category} (castrado) y no tiene castración registrada: no pudo servir.";
        }
        if ($male->castratedOn !== null && $male->castratedOn < $window['from']) {
            return "{$tag} se castró el {$this->format($male->castratedOn)}, antes de la concepción estimada ({$this->format($window['from'])} – {$this->format($window['to'])}).";
        }
        $serviceAge = $this->serviceAgeDate($male);
        if ($serviceAge !== null && $serviceAge > $window['to']) {
            return "{$tag} tenía menos de " . self::MIN_SERVICE_AGE_MONTHS . " meses en la concepción estimada (nació el {$this->format((string) $male->birthDate)}).";
        }

        return null;
    }

    /**
     * When he could sire but has been castrated since: what the user should know before choosing
     * him, or null.
     *
     * @param array{from: string, to: string} $window
     */
    public function castrationNotice(SireFacts $male, array $window): ?string
    {
        if ($male->castratedOn === null || $male->castratedOn < $window['from']) {
            return null;
        }
        $when = $male->castratedOn > $window['to'] ? 'después de' : 'durante';

        return "{$male->identification} se castró el {$this->format($male->castratedOn)}, {$when} la concepción estimada: pudo ser el padre.";
    }

    private function isCalf(SireFacts $male): bool
    {
        return strtoupper(trim($male->categoryCode ?? '')) === self::CALF_CATEGORY;
    }

    private function castratedWithoutDate(SireFacts $male): bool
    {
        return $male->castratedOn === null
            && $this->castration->status(AnimalSex::MALE, $male->categoryCode, false) === CastrationStatus::CASTRATED;
    }

    private function serviceAgeDate(SireFacts $male): ?string
    {
        if ($male->birthDate === null) {
            return null;
        }

        return (new DateTimeImmutable(substr($male->birthDate, 0, 10)))
            ->modify('+' . self::MIN_SERVICE_AGE_MONTHS . ' months')
            ->format('Y-m-d');
    }

    private function format(string $date): string
    {
        return (new DateTimeImmutable(substr($date, 0, 10)))->format('d/m/Y');
    }
}
