<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\ServiceReminderStatus;

/**
 * The service location reminders (P27) and the per-company setting that paces them.
 */
interface IServiceOrderReminderRepository
{
    /**
     * Running natural services of the companies with reminders on, with what the message names.
     *
     * @return list<array{order_id: int, company_id: int, code: string, employee_id: ?int, started_on: ?string,
     *     reminder_days: int, last_sent_on: ?string, place: ?string, batches: list<string>, bulls: list<string>}>
     */
    public function runningNaturalServices(): array;

    /**
     * The user and the WhatsApp number of an employee of the company, when both exist.
     *
     * @return array{user_id: int, conversation_id: int, wa_id: string, last_inbound_at: ?string}|null
     */
    public function recipientOf(int $companyId, int $employeeId): ?array;

    /** @return list<ServiceReminderStatus> the latest first */
    public function latestStatuses(int $serviceOrderId, int $limit): array;

    /** The day of the last answered reminder, or null. */
    public function lastAnsweredOn(int $serviceOrderId): ?string;

    /** Reminders of the order still waiting that were sent on that day or before become UNANSWERED. */
    public function closeUnanswered(int $serviceOrderId, string $sentUpTo): void;

    public function record(int $companyId, int $serviceOrderId, ?int $recipientUserId, string $sentOn, string $channel, ServiceReminderStatus $status, ?string $wamid): int;

    /**
     * @return array{id: int, company_id: int, service_order_id: int, code: string, recipient_user_id: ?int, status: ServiceReminderStatus}|null
     */
    public function find(int $reminderId): ?array;

    public function attachWamid(int $reminderId, string $wamid): void;

    public function answer(int $reminderId, ServiceReminderStatus $status): void;

    public function reminderDays(int $companyId): int;

    public function saveReminderDays(int $companyId, int $days): void;
}
