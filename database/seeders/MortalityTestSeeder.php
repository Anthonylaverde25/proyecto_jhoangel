<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\DTOs\Caravans\RegisterDeathDTO;
use App\Application\Services\DeathBatchResolver;
use App\Application\UseCases\Caravans\RegisterDeathUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Models\AnimalCategory;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanDeath;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\DeathCause;
use Illuminate\Database\Seeder;

/**
 * Deaths for the "mortandad" query: animals of their own (MORT-*) in the base batches, dead on
 * dates spread over the year through "Registrar muerte", so the deaths carry their cause, batch,
 * activity and age as a real load would. Calves die mostly of diarrhea and pneumonia; one death
 * is from last year, for the period filter.
 *
 * Re-running it only adds what is missing:
 *     php artisan tenants:seed --class=MortalityTestSeeder
 */
final class MortalityTestSeeder extends Seeder
{
    /** tag, batch, category, sex, birth date, death date, cause code, observation */
    private const DEATHS = [
        ['MORT-T01', RodeoDemoSeeder::BATCH_COWS, 'TERNERO', 'M', '2026-08-10', '2026-09-12', 'DIARRHEA', 'Deshidratado en la recorrida.'],
        ['MORT-T02', RodeoDemoSeeder::BATCH_COWS, 'TERNERO', 'H', '2026-08-20', '2026-10-03', 'DIARRHEA', null],
        ['MORT-T03', RodeoDemoSeeder::BATCH_COWS, 'TERNERO', 'M', '2026-08-25', '2026-11-08', 'PNEUMONIA', 'Después de la helada.'],
        ['MORT-T04', RodeoDemoSeeder::BATCH_RECRIA, 'TERNERO', 'M', '2025-11-01', '2026-06-20', 'PNEUMONIA', null],
        ['MORT-V01', RodeoDemoSeeder::BATCH_COWS, 'VACA', 'H', null, '2026-10-20', 'CALVING_COMPLICATION', 'Distocia, ternero grande.'],
        ['MORT-V02', RodeoDemoSeeder::BATCH_COWS, 'VACA', 'H', null, '2026-04-02', 'BLOAT', null],
        ['MORT-V03', RodeoDemoSeeder::BATCH_COWS, 'VACA', 'H', null, '2026-01-15', 'ACCIDENT', 'Enganchada en el alambrado.'],
        ['MORT-N01', RodeoDemoSeeder::BATCH_RECRIA, 'NOVILLITO', 'M', null, '2025-11-30', 'PREDATOR', null],
    ];

    public function run(): void
    {
        $company = Company::first();
        if ($company === null) {
            $this->command?->warn('MortalityTestSeeder: no hay compañía cargada. Se omite.');
            return;
        }
        $companyId = (int) $company->id;
        // "Registrar muerte" works inside a company (its death batch is created there).
        app(ICompanyContext::class)->setCompanyId($companyId);
        $categories = AnimalCategory::withoutGlobalScopes()->pluck('id', 'code');
        $register = app(RegisterDeathUseCase::class);
        $deathBatchId = $this->deathBatchId($companyId);
        $added = 0;

        foreach (self::DEATHS as [$tag, $batchName, $category, $sex, $birth, $died, $causeCode, $notes]) {
            $batch = Batch::withoutGlobalScopes()->where('company_id', $companyId)->where('name', $batchName)->first();
            $causeId = DeathCause::withoutGlobalScopes()->where('company_id', $companyId)->where('code', $causeCode)->value('id');
            if ($batch === null || $causeId === null) {
                $this->command?->warn("MortalityTestSeeder: falta el lote '{$batchName}' o la causa {$causeCode}; se omite {$tag}.");
                continue;
            }

            $animal = Caravan::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'identification' => $tag],
                ['batch_id' => $batch->id, 'sex' => $sex, 'category_id' => (int) $categories[$category], 'teeth' => 0, 'entry_weight' => 80.0],
            );
            if (CaravanDeath::withoutGlobalScopes()->where('caravan_id', $animal->id)->exists()) {
                continue;
            }
            // A calf born here: its mother is a cow of the same batch, for its age at death.
            $motherId = Caravan::withoutGlobalScopes()->where('batch_id', $batch->id)->where('sex', 'H')
                ->where('identification', 'not like', 'MORT-%')->orderBy('id')->value('id');
            if ($birth !== null && $motherId !== null) {
                CaravanLineage::withoutGlobalScopes()->firstOrCreate(
                    ['caravan_id' => $animal->id],
                    ['mother_id' => $motherId, 'birth_date' => $birth, 'is_nursing' => false],
                );
            }

            $register(new RegisterDeathDTO(
                caravanIds: [(int) $animal->id],
                deathDate: $died,
                deathCauseId: (int) $causeId,
                observations: $notes,
                deathBatchId: $deathBatchId,
                companyId: $companyId,
                userId: null,
            ));
            $added++;
        }

        // batches.caravans_count is a cache: the animals were created without it and then moved out
        // by the death, so every batch this scenario touched is counted again.
        $touched = Caravan::withoutGlobalScopes()->where('identification', 'like', 'MORT-%')->pluck('batch_id')
            ->merge(Batch::withoutGlobalScopes()->whereIn('name', array_column(self::DEATHS, 1))->pluck('id'))
            ->filter()->unique();
        foreach ($touched as $batchId) {
            Batch::withoutGlobalScopes()->whereKey($batchId)
                ->update(['caravans_count' => Caravan::withoutGlobalScopes()->where('batch_id', $batchId)->count()]);
        }

        $this->command?->info("MortalityTestSeeder: {$added} muertes nuevas (MORT-*), " . count(self::DEATHS) . ' en el escenario.');
    }

    /**
     * An active "Lote de Muertes" of the company, created with its company when there is none:
     * scenario seeders run without model events, so the one "Registrar muerte" would create alone
     * would have no company.
     */
    private function deathBatchId(int $companyId): int
    {
        $existing = Batch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('farm_id')
            ->where('batch_type_id', BatchType::withoutGlobalScopes()->where('code', DeathBatchResolver::TYPE)->value('id'))
            ->orderBy('id')
            ->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) Batch::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'name' => 'Lote de Muertes',
            'batch_type_id' => BatchType::withoutGlobalScopes()->where('code', DeathBatchResolver::TYPE)->value('id'),
            'activity_id' => Activity::withoutGlobalScopes()->where('code', 'INTERNAL')->value('id'),
            'observaciones' => 'Creado al registrar la primera muerte.',
            'is_active' => true,
        ])->id;
    }
}
