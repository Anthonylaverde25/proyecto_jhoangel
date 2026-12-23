<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockEnvironmentMapper;
use App\Core\Interfaces\IPaddockEnvironmentRepository;
use App\Core\ValueObjects\PaddockEnvironmentArea;
use App\Models\PaddockEnvironmentRecord;
use Illuminate\Database\Eloquent\Builder;

class EloquentPaddockEnvironmentRepository implements IPaddockEnvironmentRepository
{
    public function byPaddock(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->rows($companyId)->get() as $model) {
            $byPaddock[(int) $model->paddock_id][] = PaddockEnvironmentMapper::toValueObject($model);
        }

        return array_map(static function (array $environments): array {
            usort($environments, static fn (PaddockEnvironmentArea $a, PaddockEnvironmentArea $b): int => $a->environment->order() <=> $b->environment->order());

            return $environments;
        }, $byPaddock);
    }

    public function replace(int $paddockId, int $companyId, array $environments, ?int $userId): void
    {
        $kept = array_map(static fn (PaddockEnvironmentArea $e): string => $e->environment->value, $environments);
        $this->rows($companyId)->where('paddock_id', $paddockId)->whereNotIn('environment', $kept)->delete();

        foreach ($environments as $environment) {
            PaddockEnvironmentRecord::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $companyId, 'paddock_id' => $paddockId, 'environment' => $environment->environment->value],
                ['area_ha' => $environment->areaHa, 'recorded_by_user_id' => $userId],
            );
        }
    }

    private function rows(int $companyId): Builder
    {
        return PaddockEnvironmentRecord::withoutGlobalScopes()->where('company_id', $companyId);
    }
}
