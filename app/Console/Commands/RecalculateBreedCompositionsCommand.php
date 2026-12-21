<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\UseCases\Caravans\RecalculateBreedCompositionUseCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Calculates the composition and the breed of every animal born here, parents before calves, with
 * the current threshold of its company (2.7). Never changes the breed of one chosen by hand, but
 * does its composition. Re-runnable: a development and repair tool, never a side effect of changing
 * the threshold (D14). Run it in a tenant: php artisan tenants:run caravans:recalculate-breed-compositions
 */
final class RecalculateBreedCompositionsCommand extends Command
{
    protected $signature = 'caravans:recalculate-breed-compositions
                            {--company= : Only this company id}';

    protected $description = 'Recalculate the breed composition of every animal born here';

    public function handle(RecalculateBreedCompositionUseCase $recalculate): int
    {
        $companyIds = $this->option('company') !== null
            ? [(int) $this->option('company')]
            : DB::table('companies')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        foreach ($companyIds as $companyId) {
            $calfIds = DB::table('caravan_lineage as l')
                ->join('caravans as c', 'c.id', '=', 'l.caravan_id')
                ->where('c.company_id', $companyId)
                ->pluck('l.caravan_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $count = DB::transaction(fn (): int => $recalculate($calfIds, $companyId));
            $this->info("Empresa {$companyId}: {$count} animales recalculados.");
        }

        return self::SUCCESS;
    }
}
