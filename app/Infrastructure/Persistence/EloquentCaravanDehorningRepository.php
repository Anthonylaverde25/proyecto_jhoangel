<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\DehorningMethod;
use App\Core\Interfaces\ICaravanDehorningRepository;
use App\Core\Services\CastrationPolicy;
use App\Core\Services\DehorningPolicy;
use App\Core\ValueObjects\DehorningRecord;
use App\Models\Caravan;
use App\Models\CaravanDehorning;
use Illuminate\Database\Eloquent\Builder;

final class EloquentCaravanDehorningRepository implements ICaravanDehorningRepository
{
    public function activeByCaravans(array $caravanIds): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return CaravanDehorning::withoutGlobalScopes()
            ->whereIn('caravan_id', $caravanIds)
            ->whereNull('voided_at')
            ->with('category')
            ->get()
            ->mapWithKeys(function (CaravanDehorning $row) {
                $record = new DehorningRecord(
                    id: (int) $row->id,
                    dehornedOn: $row->dehorned_on->format('Y-m-d'),
                    method: $row->method ? DehorningMethod::tryFrom($row->method) : null,
                    notes: $row->notes,
                    categoryId: $row->category_id ? (int) $row->category_id : null,
                    categoryCode: $row->category?->code,
                    categoryName: $row->category?->name
                );

                return [(int) $row->caravan_id => $record];
            })
            ->all();
    }

    public function save(
        int $companyId,
        int $caravanId,
        string $dehornedOn,
        ?DehorningMethod $method,
        ?string $notes,
        ?int $categoryId,
        ?int $userId
    ): int {
        $dehorning = CaravanDehorning::create([
            'company_id' => $companyId,
            'caravan_id' => $caravanId,
            'dehorned_on' => $dehornedOn,
            'method' => $method?->value,
            'notes' => $notes,
            'category_id' => $categoryId,
            'registered_by_user_id' => $userId,
        ]);

        return (int) $dehorning->id;
    }

    public function findActive(int $dehorningId): ?array
    {
        /** @var CaravanDehorning|null $row */
        $row = CaravanDehorning::where('id', $dehorningId)
            ->whereNull('voided_at')
            ->with('category')
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'caravan_id' => (int) $row->caravan_id,
            'dehorned_on' => $row->dehorned_on->format('Y-m-d'),
            'method' => $row->method ? DehorningMethod::tryFrom($row->method) : null,
            'notes' => $row->notes,
            'category_id' => $row->category_id ? (int) $row->category_id : null,
            'category_code' => $row->category?->code,
            'category_name' => $row->category?->name,
        ];
    }

    public function void(int $dehorningId, ?string $reason, ?int $userId): void
    {
        CaravanDehorning::where('id', $dehorningId)->update([
            'voided_at' => now(),
            'void_reason' => $reason,
            'voided_by_user_id' => $userId,
        ]);
    }

    private function candidateQuery(int $companyId, int $batchId): Builder
    {
        return Caravan::withoutGlobalScopes()
            ->where('caravans.company_id', $companyId)
            ->where('caravans.batch_id', $batchId)
            ->where('caravans.sex', 'M')
            ->whereDoesntHave('death')
            ->whereDoesntHave('exitLine')
            ->whereHas('category', function (Builder $q) {
                $q->whereIn('code', DehorningPolicy::MALE_CATEGORIES);
            })
            ->whereDoesntHave('dehornings', function (Builder $q) {
                $q->whereNull('voided_at');
            });
    }

    public function candidatesByBatch(int $companyId, int $batchId): array
    {
        $caravans = $this->candidateQuery($companyId, $batchId)
            ->with(['category', 'lineage', 'activeCastration.fromCategory'])
            ->get();

        if ($caravans->isEmpty()) {
            return [];
        }

        $castrationPolicy = new CastrationPolicy();

        return $caravans->map(function (Caravan $c) use ($castrationPolicy) {
            $birthDate = $c->lineage?->birth_date;
            $formattedBirth = null;
            if ($birthDate instanceof \DateTimeInterface) {
                $formattedBirth = $birthDate->format('Y-m-d');
            } elseif (is_string($birthDate)) {
                $formattedBirth = substr($birthDate, 0, 10);
            }

            $castrationStatus = $castrationPolicy->status(
                AnimalSex::MALE,
                $c->category?->code,
                $c->activeCastration !== null
            );

            return [
                'id' => (int) $c->id,
                'caravan_number' => (string) ($c->identification ?? 'Cría sin caravana'),
                'tag_number' => $c->identification,
                'category_id' => $c->category_id ? (int) $c->category_id : null,
                'category_code' => $c->category?->code,
                'category_name' => $c->category?->name,
                'birth_date' => $formattedBirth,
                'is_nursing' => $c->lineage !== null ? (bool) $c->lineage->is_nursing : null,
                'castration_status' => $castrationStatus?->value,
                'castration_status_label' => $castrationStatus?->label(),
            ];
        })->values()->all();
    }

    public function countCandidatesByBatch(int $companyId, int $batchId): int
    {
        return $this->candidateQuery($companyId, $batchId)->count();
    }
}
