<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\CastrationStatus;
use App\Core\Enums\MaleExposureStatus;
use App\Core\ValueObjects\MaleServiceAge;
use App\Core\ValueObjects\SireFacts;
use DateTimeImmutable;

/**
 * Whether a growing male is a risk beside females: not castrated, and old enough to serve (or about
 * to be, or of an age nobody recorded). An adult bull is out: having him there is a decision, and
 * the unplanned crossing already follows it.
 */
final class MaleExposurePolicy
{
    private const ADULT_BULL = 'TORO';

    public function __construct(private readonly CastrationPolicy $castration)
    {
    }

    public function status(SireFacts $male, MaleServiceAge $age, string $today): ?MaleExposureStatus
    {
        if (strtoupper(trim($male->categoryCode ?? '')) === self::ADULT_BULL
            || $this->castration->status(AnimalSex::MALE, $male->categoryCode, $male->castratedOn !== null) === CastrationStatus::CASTRATED
            || $male->castratedOn !== null) {
            return null;
        }
        if ($male->birthDate === null) {
            return MaleExposureStatus::AGE_UNKNOWN;
        }

        return match (true) {
            $this->reaches($male->birthDate, $age->months) <= $today => MaleExposureStatus::CAN_SERVE,
            $this->reaches($male->birthDate, $age->months - $age->warningMonths) <= $today => MaleExposureStatus::SOON,
            default => null,
        };
    }

    /** The day he reaches the given age. */
    public function reaches(string $birthDate, int $months): string
    {
        return (new DateTimeImmutable(substr($birthDate, 0, 10)))->modify("+{$months} months")->format('Y-m-d');
    }

    public function ageInMonths(string $birthDate, string $today): int
    {
        $age = (new DateTimeImmutable(substr($birthDate, 0, 10)))->diff(new DateTimeImmutable($today));

        return $age->y * 12 + $age->m;
    }
}
