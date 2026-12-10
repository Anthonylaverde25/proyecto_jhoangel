<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceReminders;

use App\Core\Interfaces\IServiceOrderReminderRepository;

/**
 * Every how many days the responsible person of a natural service is asked where it is (P27):
 * Configuración → Hacienda. 0 turns the reminders off for the company.
 */
final class ServiceReminderSettingsUseCase
{
    public const MAX_DAYS = 90;

    public function __construct(private readonly IServiceOrderReminderRepository $reminders)
    {
    }

    /** @return array{days: int} */
    public function __invoke(int $companyId, ?int $days = null): array
    {
        if ($days !== null) {
            $this->reminders->saveReminderDays($companyId, $days);
        }

        return ['days' => $this->reminders->reminderDays($companyId)];
    }
}
