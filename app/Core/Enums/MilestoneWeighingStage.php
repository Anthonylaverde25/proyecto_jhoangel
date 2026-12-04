<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * How late a milestone weight is, by the days since the birth or the weaning. Five fixed stages;
 * each company only moves their limits. Past the last one the milestone weight is lost: a later
 * weighing is a control.
 */
enum MilestoneWeighingStage: string
{
    case ON_TIME = 'ON_TIME';
    case LATE = 'LATE';
    case CRITICAL = 'CRITICAL';
    case LAST_WARNING = 'LAST_WARNING';
    case EXPIRED = 'EXPIRED';

    public function label(): string
    {
        return match ($this) {
            self::ON_TIME => 'En plazo',
            self::LATE => 'Atrasado',
            self::CRITICAL => 'Crítico',
            self::LAST_WARNING => 'Último aviso',
            self::EXPIRED => 'Vencido',
        };
    }

    /** Whether a weight taken at this stage still counts as the milestone weight. */
    public function countsAsMilestone(): bool
    {
        return $this !== self::EXPIRED;
    }

    /** Whether the stage asks for someone's attention (dashboard, assistant). */
    public function isAlert(): bool
    {
        return in_array($this, [self::CRITICAL, self::LAST_WARNING, self::EXPIRED], true);
    }
}
