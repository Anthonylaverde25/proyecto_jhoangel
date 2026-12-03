<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\GestationEntity;

/**
 * A cow that lost her calf is not a cow that failed her service: she conceived and carried it.
 *
 * The loss is declared, never inferred: a calf born dead (NM), a calf born alive that died at foot
 * (M), or a lost pregnancy registered as such (abortion, reabsorption…). A tacto that finds her
 * empty closes the gestation without a reason and is not a loss.
 *
 * A full-term calving and a late abortion (7 months or more) bring the milk down; without a calf to
 * suckle it dries off within about 20 days. In that window she is a possible nurse cow.
 */
final class CalfLossPolicy
{
    /** Days a cow that lost her calf at calving keeps her milk. */
    public const MILK_WINDOW_DAYS = 20;

    /** From this month of pregnancy an abortion brings the milk down. */
    public const LATE_ABORTION_MONTHS = 7.0;

    /** Declared reasons a pregnancy was lost; MOTHER_DEATH leaves no cow, a tacto leaves none. */
    private const LOSS_REASONS = ['ABORTION', 'STILLBORN', 'REABSORPTION', 'OTHER'];

    /**
     * Whether a closed gestation ended with the calf lost.
     */
    public static function isCalfLoss(GestationEntity $gestation): bool
    {
        if ($gestation->isCurrent() || $gestation->getEndDate() === null) {
            return false;
        }

        if ($gestation->getSuccess() === true) {
            return $gestation->isCalfDiedAtFoot();
        }

        return $gestation->getSuccess() === false
            && in_array($gestation->getLossReasonCode(), self::LOSS_REASONS, true);
    }

    /**
     * Whether the loss left her with milk: a full-term calving (NM, M) or a late abortion. An
     * abortion whose months are unknown is not taken as late.
     */
    public static function leavesMilk(GestationEntity $gestation): bool
    {
        if (!self::isCalfLoss($gestation)) {
            return false;
        }

        if ($gestation->getSuccess() === true || $gestation->getLossReasonCode() === 'STILLBORN') {
            return true;
        }

        $months = $gestation->getLossGestationMonths();

        return $gestation->getLossReasonCode() === 'ABORTION'
            && $months !== null
            && $months >= self::LATE_ABORTION_MONTHS;
    }

    /**
     * The last day she is taken as lactating without a calf, or null when the loss left no milk.
     */
    public static function milkUntil(GestationEntity $gestation): ?string
    {
        if (!self::leavesMilk($gestation)) {
            return null;
        }

        return (new \DateTimeImmutable((string) $gestation->getEndDate()))
            ->modify('+' . self::MILK_WINDOW_DAYS . ' days')
            ->format('Y-m-d');
    }
}
