<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\ServiceMethod;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Enums\ServiceReminderStatus;
use App\Core\Interfaces\IServiceOrderReminderRepository;
use App\Models\ServiceOrderReminder;
use Illuminate\Support\Facades\DB;

/**
 * Reads across the companies of the tenant: the reminder job runs from the console, without an
 * active company, so every query names its company or order explicitly.
 */
final class EloquentServiceOrderReminderRepository implements IServiceOrderReminderRepository
{
    public function runningNaturalServices(): array
    {
        $orders = DB::table('service_orders as so')
            ->join('companies as c', 'c.id', '=', 'so.company_id')
            ->where('so.status', ServiceOrderStatus::APPROVED->value)
            ->where('so.service_method', ServiceMethod::NATURAL->value)
            ->where('c.service_reminder_days', '>', 0)
            ->orderBy('so.id')
            ->get(['so.id', 'so.company_id', 'so.code', 'so.employee_id', 'so.actual_start_date', 'c.service_reminder_days']);
        if ($orders->isEmpty()) {
            return [];
        }
        $ids = $orders->pluck('id')->all();

        $lastSent = DB::table('service_order_reminders')->whereIn('service_order_id', $ids)
            ->groupBy('service_order_id')->pluck(DB::raw('MAX(sent_on)'), 'service_order_id');
        $places = DB::table('service_order_locations as sol')
            ->leftJoin('paddocks as p', 'p.id', '=', 'sol.paddock_id')
            ->whereIn('sol.service_order_id', $ids)->whereNull('sol.left_on')
            ->orderBy('sol.id')->pluck('p.name', 'sol.service_order_id');
        $batches = DB::table('service_order_batches as sob')
            ->join('batches as b', 'b.id', '=', 'sob.batch_id')
            ->whereIn('sob.service_order_id', $ids)->whereNull('sob.served_until')
            ->orderBy('sob.id')->get(['sob.service_order_id', 'b.name'])->groupBy('service_order_id');
        $bulls = DB::table('service_order_males as som')
            ->join('caravans as cv', 'cv.id', '=', 'som.male_caravan_id')
            ->whereIn('som.service_order_id', $ids)->where('som.status', 'ACTIVE')
            ->orderBy('cv.identification')->get(['som.service_order_id', 'cv.identification'])->groupBy('service_order_id');

        return $orders->map(static fn (object $o): array => [
            'order_id' => (int) $o->id,
            'company_id' => (int) $o->company_id,
            'code' => (string) $o->code,
            'employee_id' => $o->employee_id !== null ? (int) $o->employee_id : null,
            'started_on' => $o->actual_start_date !== null ? substr((string) $o->actual_start_date, 0, 10) : null,
            'reminder_days' => (int) $o->service_reminder_days,
            'last_sent_on' => isset($lastSent[$o->id]) ? substr((string) $lastSent[$o->id], 0, 10) : null,
            'place' => isset($places[$o->id]) ? (string) $places[$o->id] : null,
            'batches' => array_values(array_unique(($batches[$o->id] ?? collect())->pluck('name')->map('strval')->all())),
            'bulls' => array_values(($bulls[$o->id] ?? collect())->pluck('identification')->map('strval')->all()),
        ])->values()->all();
    }

    public function recipientOf(int $companyId, int $employeeId): ?array
    {
        $row = DB::table('company_user as cu')
            ->join('whatsapp_conversations as wc', 'wc.user_id', '=', 'cu.user_id')
            ->where('cu.company_id', $companyId)
            ->where('cu.employee_id', $employeeId)
            ->orderByDesc('wc.last_inbound_at')
            ->first(['cu.user_id', 'wc.id', 'wc.wa_id', 'wc.last_inbound_at']);

        return $row === null ? null : [
            'user_id' => (int) $row->user_id,
            'conversation_id' => (int) $row->id,
            'wa_id' => (string) $row->wa_id,
            'last_inbound_at' => $row->last_inbound_at !== null ? (string) $row->last_inbound_at : null,
        ];
    }

    public function latestStatuses(int $serviceOrderId, int $limit): array
    {
        return ServiceOrderReminder::query()
            ->where('service_order_id', $serviceOrderId)
            ->orderByDesc('sent_on')->orderByDesc('id')
            ->limit($limit)
            ->pluck('status')
            ->map(static fn ($status): ServiceReminderStatus => ServiceReminderStatus::from((string) $status))
            ->all();
    }

    public function lastAnsweredOn(int $serviceOrderId): ?string
    {
        $at = ServiceOrderReminder::query()
            ->where('service_order_id', $serviceOrderId)
            ->whereIn('status', [ServiceReminderStatus::CONFIRMED->value, ServiceReminderStatus::CHANGES->value])
            ->max('answered_at');

        return $at !== null ? substr((string) $at, 0, 10) : null;
    }

    public function closeUnanswered(int $serviceOrderId, string $sentUpTo): void
    {
        ServiceOrderReminder::query()
            ->where('service_order_id', $serviceOrderId)
            ->where('status', ServiceReminderStatus::SENT->value)
            ->whereDate('sent_on', '<=', $sentUpTo)
            ->update(['status' => ServiceReminderStatus::UNANSWERED->value]);
    }

    public function record(int $companyId, int $serviceOrderId, ?int $recipientUserId, string $sentOn, string $channel, ServiceReminderStatus $status, ?string $wamid): int
    {
        return (int) ServiceOrderReminder::query()->create([
            'company_id' => $companyId,
            'service_order_id' => $serviceOrderId,
            'recipient_user_id' => $recipientUserId,
            'sent_on' => $sentOn,
            'channel' => $channel,
            'status' => $status->value,
            'wamid' => $wamid,
        ])->id;
    }

    public function find(int $reminderId): ?array
    {
        $row = DB::table('service_order_reminders as r')
            ->join('service_orders as so', 'so.id', '=', 'r.service_order_id')
            ->where('r.id', $reminderId)
            ->first(['r.id', 'r.company_id', 'r.service_order_id', 'so.code', 'r.recipient_user_id', 'r.status']);

        return $row === null ? null : [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'service_order_id' => (int) $row->service_order_id,
            'code' => (string) $row->code,
            'recipient_user_id' => $row->recipient_user_id !== null ? (int) $row->recipient_user_id : null,
            'status' => ServiceReminderStatus::from((string) $row->status),
        ];
    }

    public function attachWamid(int $reminderId, string $wamid): void
    {
        ServiceOrderReminder::query()->whereKey($reminderId)->update(['wamid' => $wamid]);
    }

    public function answer(int $reminderId, ServiceReminderStatus $status): void
    {
        ServiceOrderReminder::query()->whereKey($reminderId)->update(['status' => $status->value, 'answered_at' => now()]);
    }

    public function reminderDays(int $companyId): int
    {
        return (int) (DB::table('companies')->where('id', $companyId)->value('service_reminder_days') ?? 15);
    }

    public function saveReminderDays(int $companyId, int $days): void
    {
        DB::table('companies')->where('id', $companyId)->update(['service_reminder_days' => $days]);
    }
}
