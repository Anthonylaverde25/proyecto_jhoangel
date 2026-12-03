<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Interfaces\IReproductiveHistoryReader;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\ServiceOrderFemale;

/**
 * Eloquent implementation of IReproductiveHistoryReader. Every query is scoped to the caravan and
 * its company.
 */
final class EloquentReproductiveHistoryReader implements IReproductiveHistoryReader
{
    public const SERVICE = 'SERVICE';
    public const PREGNANT = 'PREGNANT';
    public const CALVED = 'CALVED';
    public const CALF_DIED_AT_FOOT = 'CALF_DIED_AT_FOOT';
    public const STILLBORN = 'STILLBORN';
    public const ABORTION = 'ABORTION';
    public const PREGNANCY_LOST = 'PREGNANCY_LOST';
    public const EMPTY_AT_RECHECK = 'EMPTY_AT_RECHECK';
    public const DIED_PREGNANT = 'DIED_PREGNANT';
    public const SOLD_PREGNANT = 'SOLD_PREGNANT';

    public function forCaravan(int $caravanId, int $companyId): array
    {
        $belongs = Caravan::withoutGlobalScopes()->whereKey($caravanId)->where('company_id', $companyId)->exists();

        if (!$belongs) {
            return [];
        }

        $events = [...$this->services($caravanId, $companyId), ...$this->gestations($caravanId)];

        // Newest first; a service and the pregnancy it gave on the same day: the pregnancy first.
        usort($events, static fn (array $a, array $b): int => [$b['date'] ?? '', $b['kind'] === self::SERVICE ? 0 : 1]
            <=> [$a['date'] ?? '', $a['kind'] === self::SERVICE ? 0 : 1]);

        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function services(int $caravanId, int $companyId): array
    {
        return ServiceOrderFemale::query()
            ->with('serviceOrder:id,code,status,planned_start_date,actual_start_date')
            ->where('female_caravan_id', $caravanId)
            ->where('company_id', $companyId)
            ->get()
            ->map(function (ServiceOrderFemale $row): array {
                $order = $row->serviceOrder;
                $from = $this->day($row->exposed_from) ?? $this->day($order?->actual_start_date) ?? $this->day($order?->planned_start_date);
                $until = $this->day($row->exposed_until);
                $verdict = FemaleReproductiveVerdict::tryFrom((string) $row->reproductive_status);

                $parts = [];
                if ($from !== null) {
                    $parts[] = $until !== null ? "Expuesta del {$this->display($from)} al {$this->display($until)}" : "Expuesta desde el {$this->display($from)}";
                }
                $parts[] = $this->verdictText($verdict, $row);

                return $this->event(
                    date: $from,
                    kind: self::SERVICE,
                    title: 'Servicio ' . ($order?->code ?? ''),
                    detail: implode(' · ', array_filter($parts)),
                    serviceOrderId: $order?->id,
                    serviceOrderCode: $order?->code
                );
            })
            ->values()
            ->all();
    }

    private function verdictText(?FemaleReproductiveVerdict $verdict, ServiceOrderFemale $row): ?string
    {
        $on = $this->day($row->diagnosed_at);
        $when = $on !== null ? " ({$this->display($on)})" : '';

        return match ($verdict) {
            FemaleReproductiveVerdict::PREGNANT => "Tacto: preñada{$when}",
            FemaleReproductiveVerdict::EMPTY => "Tacto: vacía{$when}",
            FemaleReproductiveVerdict::NOT_DIAGNOSED => 'Sin diagnóstico'
                . ($row->not_diagnosed_reason !== null ? ': ' . (NotDiagnosedReason::tryFrom((string) $row->not_diagnosed_reason)?->label() ?? $row->not_diagnosed_reason) : ''),
            FemaleReproductiveVerdict::EXITED => 'Salió antes del tacto',
            FemaleReproductiveVerdict::UNCHECKED, null => 'Sin tactar todavía',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gestations(int $caravanId): array
    {
        $gestations = CaravanGestation::query()
            ->with(['lossReason:id,code,name', 'serviceOrder:id,code'])
            ->where('caravan_id', $caravanId)
            ->get();

        $calves = CaravanLineage::query()
            ->with('caravan:id,identification')
            ->whereIn('gestation_id', $gestations->pluck('id'))
            ->get()
            ->groupBy('gestation_id');

        return $gestations->map(function (CaravanGestation $g) use ($calves): array {
            $code = $g->serviceOrder?->code;
            $fromService = $code !== null ? "Del servicio {$code}" : null;
            $calf = $calves->get($g->id)?->first()?->caravan;
            $calfRef = $calf !== null ? ['id' => (int) $calf->id, 'identification' => $calf->identification] : null;
            $months = $g->loss_gestation_months !== null ? (float) $g->loss_gestation_months : null;
            $due = $this->day($g->estimated_due_date);

            [$kind, $title, $detail] = match (true) {
                (bool) $g->is_current => [self::PREGNANT, 'Preñada', $due !== null ? "Parto estimado {$this->display($due)}" : null],
                $g->success === true && (bool) $g->calf_died_at_foot => [self::CALF_DIED_AT_FOOT, 'Parió · la cría murió al pie', null],
                $g->success === true => [self::CALVED, 'Parió', $calf !== null ? 'Cría ' . ($calf->identification ?? 'sin caravana todavía') : null],
                $g->success === null => [self::SOLD_PREGNANT, 'Vendida preñada', null],
                $g->lossReason?->code === 'STILLBORN' => [self::STILLBORN, 'Parió · nació muerto', null],
                $g->lossReason?->code === 'ABORTION' => [self::ABORTION, $months !== null ? 'Abortó con ' . $this->months($months) . ' meses' : 'Abortó (meses no informados)', null],
                $g->lossReason?->code === 'MOTHER_DEATH' => [self::DIED_PREGNANT, 'Murió preñada', null],
                $g->lossReason !== null => [self::PREGNANCY_LOST, 'Preñez perdida: ' . mb_strtolower((string) $g->lossReason->name), null],
                default => [self::EMPTY_AT_RECHECK, 'Vacía en un tacto posterior', 'La preñez del tacto anterior no se confirmó'],
            };

            $notes = $g->loss_notes !== null && trim((string) $g->loss_notes) !== '' ? trim((string) $g->loss_notes) : null;

            return $this->event(
                date: $g->is_current ? ($this->day($g->start_date) ?? $this->day($g->created_at)) : $this->day($g->end_date),
                kind: $kind,
                title: $title,
                detail: implode(' · ', array_filter([$fromService, $detail, $notes])) ?: null,
                serviceOrderId: $g->service_order_id !== null ? (int) $g->service_order_id : null,
                serviceOrderCode: $code,
                gestationId: (int) $g->id,
                calf: $calfRef,
                gestationMonths: $months
            );
        })->values()->all();
    }

    /**
     * @param array{id: int, identification: ?string}|null $calf
     * @return array<string, mixed>
     */
    private function event(
        ?string $date,
        string $kind,
        string $title,
        ?string $detail,
        ?int $serviceOrderId = null,
        ?string $serviceOrderCode = null,
        ?int $gestationId = null,
        ?array $calf = null,
        ?float $gestationMonths = null
    ): array {
        return [
            'date' => $date,
            'kind' => $kind,
            'title' => trim($title),
            'detail' => $detail !== '' ? $detail : null,
            'service_order_id' => $serviceOrderId,
            'service_order_code' => $serviceOrderCode,
            'gestation_id' => $gestationId,
            'calf' => $calf,
            'gestation_months' => $gestationMonths,
        ];
    }

    private function day(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return $value !== null && $value !== '' ? substr((string) $value, 0, 10) : null;
    }

    private function display(string $day): string
    {
        return implode('/', array_reverse(explode('-', $day)));
    }

    private function months(float $months): string
    {
        return rtrim(rtrim(number_format($months, 1, ',', ''), '0'), ',');
    }
}
