<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\WeighingMilestone;
use App\Core\Exceptions\MilestoneWeighingException;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;

/**
 * The company's scales for the birth and the weaning weight. Saving one never touches weights
 * already recorded: each kept the stage it was taken at.
 */
final class MilestoneWeighingWindowsUseCase
{
    public function __construct(private readonly IMilestoneWeighingRepository $milestones)
    {
    }

    /** @return list<array<string, mixed>> */
    public function get(int $companyId): array
    {
        return array_map(
            fn (WeighingMilestone $m): array => [
                ...$this->milestones->window($companyId, $m)->toArray(),
                'defaults' => MilestoneWeighingWindow::default($m)->toArray(),
            ],
            WeighingMilestone::cases()
        );
    }

    /**
     * @param list<array{milestone: string, on_time_days: int, late_days: int, critical_days: int, last_warning_days: int}> $windows
     * @return list<array<string, mixed>>
     *
     * @throws MilestoneWeighingException
     */
    public function save(int $companyId, array $windows): array
    {
        $parsed = [];
        foreach ($windows as $row) {
            $milestone = WeighingMilestone::from((string) $row['milestone']);
            try {
                $parsed[] = new MilestoneWeighingWindow(
                    $milestone,
                    (int) $row['on_time_days'],
                    (int) $row['late_days'],
                    (int) $row['critical_days'],
                    (int) $row['last_warning_days']
                );
            } catch (\InvalidArgumentException $e) {
                throw new MilestoneWeighingException($e->getMessage(), 'INVALID_WINDOW');
            }
        }

        foreach ($parsed as $window) {
            $this->milestones->saveWindow($companyId, $window);
        }

        return $this->get($companyId);
    }
}
