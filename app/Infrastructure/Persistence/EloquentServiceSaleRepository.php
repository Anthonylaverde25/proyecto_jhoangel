<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\ServiceMethod;
use App\Core\Enums\ServiceOrderMaleStatus;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceSaleRepository;
use Illuminate\Support\Facades\DB;

final class EloquentServiceSaleRepository implements IServiceSaleRepository
{
    /** Orders a bull can still be in: running, or planned and not started. */
    private const ORDERS_WITH_BULLS = [
        ServiceOrderStatus::APPROVED->value,
        ServiceOrderStatus::PLANNED->value,
        ServiceOrderStatus::DRAFT->value,
    ];

    public function bullsInOrders(?array $caravanIds, int $companyId): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('service_order_males as m')
            ->join('service_orders as o', 'o.id', '=', 'm.service_order_id')
            ->join('caravans as c', 'c.id', '=', 'm.male_caravan_id')
            ->leftJoin('service_order_locations as l', function ($join): void {
                $join->on('l.service_order_id', '=', 'o.id')->whereNull('l.left_on');
            })
            ->leftJoin('paddocks as p', 'p.id', '=', 'l.paddock_id')
            ->where('o.company_id', $companyId)
            ->where('m.status', ServiceOrderMaleStatus::ACTIVE->value)
            ->whereIn('o.status', self::ORDERS_WITH_BULLS)
            ->when($caravanIds !== null, fn ($query) => $query->whereIn('m.male_caravan_id', $caravanIds))
            ->orderBy('o.code')
            ->orderBy('c.identification')
            ->get([
                'm.id as row_id', 'm.male_caravan_id', 'm.joined_at', 'c.identification',
                'o.id as order_id', 'o.code', 'o.status', 'o.service_method', 'p.name as paddock',
            ])
            ->map(static fn (object $row): array => [
                'caravan_id' => (int) $row->male_caravan_id,
                'identification' => (string) $row->identification,
                'row_id' => (int) $row->row_id,
                'order_id' => (int) $row->order_id,
                'order_code' => (string) $row->code,
                'order_status' => (string) $row->status,
                'insemination' => $row->service_method === ServiceMethod::AI->value,
                'joined_at' => $row->joined_at !== null ? substr((string) $row->joined_at, 0, 10) : null,
                'paddock' => $row->paddock !== null ? (string) $row->paddock : null,
            ])
            ->values()
            ->all();
    }

    public function activeBullIds(int $orderId): array
    {
        return DB::table('service_order_males')
            ->where('service_order_id', $orderId)
            ->where('status', ServiceOrderMaleStatus::ACTIVE->value)
            ->pluck('male_caravan_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function exposedFemales(array $caravanIds): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('service_order_females as f')
            ->join('service_orders as o', 'o.id', '=', 'f.service_order_id')
            ->join('caravans as c', 'c.id', '=', 'f.female_caravan_id')
            ->whereIn('f.female_caravan_id', $caravanIds)
            ->where('o.status', ServiceOrderStatus::APPROVED->value)
            ->whereNull('f.exposed_until')
            ->orderBy('o.code')
            ->get(['f.female_caravan_id', 'c.identification', 'o.id as order_id', 'o.code', 'f.reproductive_status'])
            ->map(static fn (object $row): array => [
                'caravan_id' => (int) $row->female_caravan_id,
                'identification' => (string) $row->identification,
                'order_id' => (int) $row->order_id,
                'order_code' => (string) $row->code,
                'reproductive_status' => $row->reproductive_status !== null ? (string) $row->reproductive_status : null,
            ])
            ->values()
            ->all();
    }

    public function currentPaddockOf(int $orderId): ?string
    {
        $name = DB::table('service_order_locations as l')
            ->join('paddocks as p', 'p.id', '=', 'l.paddock_id')
            ->where('l.service_order_id', $orderId)
            ->whereNull('l.left_on')
            ->value('p.name');

        return $name !== null ? (string) $name : null;
    }

    public function openExposureCount(int $orderId): int
    {
        return DB::table('service_order_females')
            ->where('service_order_id', $orderId)
            ->whereNull('exposed_until')
            ->count();
    }

    public function markSold(array $rowIds, string $date, string $saleCode): void
    {
        if ($rowIds === []) {
            return;
        }

        DB::table('service_order_males')->whereIn('id', $rowIds)->update([
            'status' => ServiceOrderMaleStatus::SOLD->value,
            'retired_at' => substr($date, 0, 10),
            'exit_notes' => "Venta {$saleCode}",
            'updated_at' => now(),
        ]);
    }
}
