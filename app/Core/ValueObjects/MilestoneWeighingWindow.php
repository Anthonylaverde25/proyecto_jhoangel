<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\MilestoneWeighingStage;
use App\Core\Enums\WeighingMilestone;
use InvalidArgumentException;

/**
 * The scale of one milestone for one company: until how many days after the birth or the weaning
 * each stage lasts. Days, because births, weanings and weighings are recorded by date.
 *
 * Up to `onTimeDays` the weight is on time, up to `lateDays` late, up to `criticalDays` critical,
 * up to `lastWarningDays` the last warning; past that it is expired and no longer the milestone
 * weight.
 */
final readonly class MilestoneWeighingWindow
{
    private const DEFAULTS = [
        'BIRTH' => [1, 2, 3, 5],
        'WEANING' => [1, 3, 7, 15],
    ];

    public function __construct(
        public WeighingMilestone $milestone,
        public int $onTimeDays,
        public int $lateDays,
        public int $criticalDays,
        public int $lastWarningDays,
    ) {
        if ($onTimeDays < 0) {
            throw new InvalidArgumentException('El plazo «En plazo» no puede ser negativo.');
        }

        if (!($onTimeDays < $lateDays && $lateDays < $criticalDays && $criticalDays < $lastWarningDays)) {
            throw new InvalidArgumentException(
                "Los plazos de {$milestone->label()} tienen que crecer: En plazo < Atrasado < Crítico < Último aviso."
            );
        }

        if ($lastWarningDays > 365) {
            throw new InvalidArgumentException('El último aviso no puede pasar de 365 días.');
        }
    }

    public static function default(WeighingMilestone $milestone): self
    {
        [$onTime, $late, $critical, $last] = self::DEFAULTS[$milestone->value];

        return new self($milestone, $onTime, $late, $critical, $last);
    }

    public function stageFor(int $elapsedDays): MilestoneWeighingStage
    {
        return match (true) {
            $elapsedDays <= $this->onTimeDays => MilestoneWeighingStage::ON_TIME,
            $elapsedDays <= $this->lateDays => MilestoneWeighingStage::LATE,
            $elapsedDays <= $this->criticalDays => MilestoneWeighingStage::CRITICAL,
            $elapsedDays <= $this->lastWarningDays => MilestoneWeighingStage::LAST_WARNING,
            default => MilestoneWeighingStage::EXPIRED,
        };
    }

    /** Whole days from the event to the weighing (both dates, no time). */
    public static function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable(substr($from, 0, 10)))->diff(new \DateTimeImmutable(substr($to, 0, 10)))->format('%r%a');
    }

    /** @return array{milestone: string, label: string, on_time_days: int, late_days: int, critical_days: int, last_warning_days: int} */
    public function toArray(): array
    {
        return [
            'milestone' => $this->milestone->value,
            'label' => $this->milestone->label(),
            'on_time_days' => $this->onTimeDays,
            'late_days' => $this->lateDays,
            'critical_days' => $this->criticalDays,
            'last_warning_days' => $this->lastWarningDays,
        ];
    }
}
