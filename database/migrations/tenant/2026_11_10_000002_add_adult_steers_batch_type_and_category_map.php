<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CODE = 'GROWING_ADULT_STEERS';

    /**
     * Type code => [category code, subcategory code or null]. Same table as BatchTypeSeeder: it is
     * written here too so tenants created before the seeder knew it get it as well.
     */
    private const ACCEPTED_CATEGORIES = [
        'GROWING_REPLACEMENT_FEMALES' => [['VAQUILLONA', 'REPOSICION']],
        'GROWING_REPLACEMENT_BULLS' => [['TORITO', null]],
        'GROWING_HEIFERS' => [['VAQUILLONA', null]],
        'GROWING_STEERS' => [['NOVILLITO', null], ['NOVILLO', null]],
        'GROWING_ADULT_STEERS' => [['NOVILLO', null]],
        'GROWING_MIXED' => [['TERNERO', null], ['VAQUILLONA', null], ['NOVILLITO', null], ['NOVILLO', null], ['TORITO', null]],
    ];

    /**
     * "Novillos de Recría": a recría type for adult steers, and the categories every recría type
     * receives (used to suggest the destination batch of a transfer, never to block it).
     */
    public function up(): void
    {
        if (!DB::table('batch_types')->where('code', self::CODE)->exists()) {
            DB::table('batch_types')->insert([
                'code' => self::CODE,
                'name' => 'Novillos de Recría',
                'description' => 'Machos castrados adultos que siguen en recría antes de pasar a terminación',
                'icon' => 'heroicons-outline:chart-bar-square',
                'color' => '#1d4ed8',
                'activity_id' => DB::table('activities')->where('code', 'RECRIA')->value('id'),
                'is_active' => true,
                'is_selectable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $typeId = DB::table('batch_types')->where('code', self::CODE)->value('id');

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $enabled = DB::table('company_batch_type')
                ->where('company_id', $companyId)
                ->where('batch_type_id', $typeId)
                ->exists();

            if (!$enabled) {
                DB::table('company_batch_type')->insert([
                    'company_id' => $companyId,
                    'batch_type_id' => $typeId,
                    'is_enabled' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $this->seedAcceptedCategories();
    }

    public function down(): void
    {
        $typeId = DB::table('batch_types')->where('code', self::CODE)->value('id');

        if ($typeId === null) {
            return;
        }

        if (DB::table('batches')->where('batch_type_id', $typeId)->exists()) {
            throw new RuntimeException('Cannot roll back: there are "Novillos de Recría" batches. Change their type first.');
        }

        // The map of the other types stays: it belongs to the table's own migration.
        DB::table('batch_type_categories')->where('batch_type_id', $typeId)->delete();
        $novillo = DB::table('animal_categories')->where('code', 'NOVILLO')->value('id');
        $novillitos = DB::table('batch_types')->whereIn('code', ['GROWING_STEERS', 'GROWING_MIXED'])->pluck('id');
        DB::table('batch_type_categories')
            ->whereIn('batch_type_id', $novillitos)
            ->where('animal_category_id', $novillo)
            ->delete();
        DB::table('company_batch_type')->where('batch_type_id', $typeId)->delete();
        DB::table('batch_types')->where('id', $typeId)->delete();
    }

    /** Creates what is missing; a row someone added by hand is kept. */
    private function seedAcceptedCategories(): void
    {
        foreach (self::ACCEPTED_CATEGORIES as $typeCode => $pairs) {
            $typeId = DB::table('batch_types')->where('code', $typeCode)->value('id');

            if ($typeId === null) {
                continue;
            }

            foreach ($pairs as [$categoryCode, $subcategoryCode]) {
                $categoryId = DB::table('animal_categories')->where('code', $categoryCode)->value('id');

                if ($categoryId === null) {
                    continue;
                }

                $subcategoryId = $subcategoryCode === null
                    ? null
                    : DB::table('animal_subcategories')
                        ->where('category_id', $categoryId)
                        ->where('code', $subcategoryCode)
                        ->value('id');

                if ($subcategoryCode !== null && $subcategoryId === null) {
                    continue;
                }

                $exists = DB::table('batch_type_categories')
                    ->where('batch_type_id', $typeId)
                    ->where('animal_category_id', $categoryId)
                    ->where(fn ($q) => $subcategoryId === null
                        ? $q->whereNull('animal_subcategory_id')
                        : $q->where('animal_subcategory_id', $subcategoryId))
                    ->exists();

                if (!$exists) {
                    DB::table('batch_type_categories')->insert([
                        'batch_type_id' => $typeId,
                        'animal_category_id' => $categoryId,
                        'animal_subcategory_id' => $subcategoryId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }
};
