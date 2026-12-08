<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\BatchType;
use App\Models\BatchTypeCategory;
use App\Models\Company;
use App\Models\CompanyBatchType;
use Illuminate\Database\Seeder;

/**
 * Canonical batch type catalogue (sixteen types in four families).
 *
 * `activity_id` is a CATALOGUE constraint, not an instance one: a type with an
 * activity is only offered inside that activity, and a type with NULL is
 * cross-cutting and offered everywhere. The management system (pen vs. pasture)
 * is NOT part of this catalogue: it lives in `batches.is_confined`.
 */
class BatchTypeSeeder extends Seeder
{
    /**
     * The categories each recría type receives: type code => [category code, subcategory code or
     * null, sex (M / H) or null]. An animal only enters a batch whose type receives it
     * (BatchCategoryFit); a type with no rows (Operativo, Destete…) receives any animal.
     * Recría General takes them all, so a more specific type wins whenever both match.
     */
    private const ACCEPTED_CATEGORIES = [
        'GROWING_REPLACEMENT_FEMALES' => [['VAQUILLONA', 'REPOSICION', null]],
        'GROWING_REPLACEMENT_BULLS' => [['TORITO', null, null]],
        'GROWING_HEIFERS' => [['VAQUILLONA', null, null]],
        // One category per type: a novillito that becomes novillo is offered "Novillos de Recría".
        'GROWING_STEERS' => [['NOVILLITO', null, null]],
        'GROWING_ADULT_STEERS' => [['NOVILLO', null, null]],
        // Ternero carries no sex in its category: the calf types split by sex say it themselves.
        'GROWING_MALE_CALVES' => [['TERNERO', null, 'M']],
        'GROWING_FEMALE_CALVES' => [['TERNERO', null, 'H']],
        'GROWING_CALVES' => [['TERNERO', null, null]],
        'GROWING_MIXED' => [['TERNERO', null, null], ['VAQUILLONA', null, null], ['NOVILLITO', null, null], ['NOVILLO', null, null], ['TORITO', null, null]],
    ];

    public function run(): void
    {
        $activityIds = Activity::whereIn('code', ['CRIA', 'RECRIA', 'INTERNAL'])
            ->pluck('id', 'code')
            ->all();

        $criaId = $activityIds['CRIA'] ?? null;
        $recriaId = $activityIds['RECRIA'] ?? null;
        $internalId = $activityIds['INTERNAL'] ?? null;

        $batchTypes = [
            // --- General (cross-cutting) ---
            [
                'code' => 'OPERATIONAL',
                'name' => 'Operativo',
                'description' => 'Lote operacional | Estandar',
                'icon' => 'heroicons-outline:check-circle',
                'color' => '#10b981',
                'activity_id' => null,
                'is_active' => true,
            ],
            [
                'code' => 'RESERVE',
                'name' => 'Reserva / Apartados',
                'description' => 'Lote interno del sistema para animales apartados y reserva genética',
                'icon' => 'heroicons-outline:archive-box',
                'color' => '#6366f1',
                'activity_id' => null,
                'is_active' => true,
                // Created only by GetOrCreateReserveBatchUseCase, never picked by hand.
                'is_selectable' => false,
            ],

            // --- Cría ---
            [
                'code' => 'WEANING',
                'name' => 'Lote de Destete',
                'description' => 'Lote transitorio de desmadre, acostumbramiento o concentración para comercialización',
                'icon' => 'heroicons-outline:clock',
                'color' => '#8b5cf6',
                'activity_id' => $criaId,
                'is_active' => true,
            ],

            // --- Recría ---
            [
                'code' => 'GROWING_HEIFERS',
                'name' => 'Vaquillonas de Recría',
                'description' => 'Hembras en crecimiento destinadas a engorde o venta',
                'icon' => 'heroicons-outline:arrow-trending-up',
                'color' => '#06b6d4',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_STEERS',
                'name' => 'Novillitos de Recría',
                'description' => 'Machos castrados en desarrollo esquelético, previo a terminación',
                'icon' => 'heroicons-outline:chart-bar',
                'color' => '#3b82f6',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_ADULT_STEERS',
                'name' => 'Novillos de Recría',
                'description' => 'Machos castrados adultos que siguen en recría antes de pasar a terminación',
                'icon' => 'heroicons-outline:chart-bar-square',
                'color' => '#1d4ed8',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_MALE_CALVES',
                'name' => 'Ternero en Recría Macho',
                'description' => 'Terneros machos recién destetados que inician la recría',
                'icon' => 'heroicons-outline:arrow-up-right',
                'color' => '#0ea5e9',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_FEMALE_CALVES',
                'name' => 'Ternero en Recría Hembra',
                'description' => 'Terneras hembras recién destetadas que inician la recría',
                'icon' => 'heroicons-outline:arrow-up-right',
                'color' => '#f472b6',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_CALVES',
                'name' => 'Ternero en Recría',
                'description' => 'Terneros machos y hembras recién destetados que inician la recría juntos',
                'icon' => 'heroicons-outline:arrow-up-right',
                'color' => '#14b8a6',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_REPLACEMENT_FEMALES',
                'name' => 'Vientres de Reposición',
                'description' => 'Hembras retenidas para reemplazar los vientres de descarte del rodeo',
                'icon' => 'heroicons-outline:sparkles',
                'color' => '#ec4899',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_REPLACEMENT_BULLS',
                'name' => 'Toritos de Reposición',
                'description' => 'Machos enteros de alto mérito genético destinados a futuros toros padres',
                'icon' => 'heroicons-outline:academic-cap',
                'color' => '#ea580c',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],
            [
                'code' => 'GROWING_MIXED',
                'name' => 'Recría General',
                'description' => 'Tropa mixta post-destete todavía sin clasificar por sexo y destino',
                'icon' => 'heroicons-outline:user-group',
                'color' => '#64748b',
                'activity_id' => $recriaId,
                'is_active' => true,
            ],

            // --- Internal ---
            [
                'code' => 'QUARANTINE',
                'name' => 'Cuarentena',
                'description' => 'Lote en cuarentena sanitaria',
                'icon' => 'heroicons-outline:shield-exclamation',
                'color' => '#f59e0b',
                'activity_id' => $internalId,
                'is_active' => true,
            ],
            [
                'code' => 'INTERNAL_CONSUMPTION',
                'name' => 'Consumo interno',
                'description' => 'Lote destinado a consumo interno',
                'icon' => 'heroicons-outline:home',
                'color' => '#3b82f6',
                'activity_id' => $internalId,
                'is_active' => true,
            ],
            [
                'code' => 'INTERNAL_DEATH',
                'name' => 'Muertes',
                'description' => 'Lote asociado a bajas o mortalidad interna',
                'icon' => 'heroicons-outline:x-circle',
                'color' => '#ef4444',
                'activity_id' => $internalId,
                'is_active' => true,
            ],
            [
                'code' => 'INTERNAL_EXIT',
                'name' => 'Egresos',
                'description' => 'Lote de los animales que salieron de la empresa (egresos)',
                'icon' => 'heroicons-outline:arrow-right-on-rectangle',
                'color' => '#64748b',
                'activity_id' => $internalId,
                'is_active' => true,
            ],
        ];

        // 1. Seed canonical batch types. `firstOrCreate` does not touch pre-existing
        //    rows, so the catalogue attributes are applied with an explicit update.
        foreach ($batchTypes as $data) {
            $data['is_selectable'] = $data['is_selectable'] ?? true;

            BatchType::firstOrCreate(['code' => $data['code']], $data);

            BatchType::where('code', $data['code'])->update([
                'activity_id'   => $data['activity_id'],
                'is_selectable' => $data['is_selectable'],
            ]);
        }

        $this->seedAcceptedCategories();

        // 2. Attach canonical types to all existing companies via company_batch_type pivot
        $allBatchTypes = BatchType::all();
        $companies = Company::all();

        foreach ($companies as $company) {
            foreach ($allBatchTypes as $type) {
                CompanyBatchType::firstOrCreate(
                    [
                        'company_id' => $company->id,
                        'batch_type_id' => $type->id,
                    ],
                    [
                        'is_enabled' => true,
                    ]
                );
            }
        }
    }

    /** Creates what is missing; a mapping someone added by hand is kept. */
    private function seedAcceptedCategories(): void
    {
        foreach (self::ACCEPTED_CATEGORIES as $typeCode => $pairs) {
            $typeId = BatchType::where('code', $typeCode)->value('id');

            if ($typeId === null) {
                continue;
            }

            foreach ($pairs as [$categoryCode, $subcategoryCode, $sex]) {
                $categoryId = AnimalCategory::withoutGlobalScopes()->where('code', $categoryCode)->value('id');

                if ($categoryId === null) {
                    continue;
                }

                $subcategoryId = $subcategoryCode === null
                    ? null
                    : AnimalSubcategory::withoutGlobalScopes()
                        ->where('category_id', $categoryId)
                        ->where('code', $subcategoryCode)
                        ->value('id');

                if ($subcategoryCode !== null && $subcategoryId === null) {
                    continue;
                }

                BatchTypeCategory::firstOrCreate([
                    'batch_type_id' => $typeId,
                    'animal_category_id' => $categoryId,
                    'animal_subcategory_id' => $subcategoryId,
                    'sex' => $sex,
                ]);
            }
        }
    }
}
