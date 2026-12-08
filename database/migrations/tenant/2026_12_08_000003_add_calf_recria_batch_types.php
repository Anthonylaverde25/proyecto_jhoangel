<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Two recría types for calves split by sex. Same rows as BatchTypeSeeder: written here too so
     * tenants created before the seeder knew them get them as well. Both receive Ternero, the
     * only calf category (it carries no sex), so the operator picks between them.
     */
    private const TYPES = [
        [
            'code' => 'GROWING_MALE_CALVES',
            'name' => 'Ternero en Recría Macho',
            'description' => 'Terneros machos recién destetados que inician la recría',
            'icon' => 'heroicons-outline:arrow-up-right',
            'color' => '#0ea5e9',
        ],
        [
            'code' => 'GROWING_FEMALE_CALVES',
            'name' => 'Ternero en Recría Hembra',
            'description' => 'Terneras hembras recién destetadas que inician la recría',
            'icon' => 'heroicons-outline:arrow-up-right',
            'color' => '#f472b6',
        ],
    ];

    public function up(): void
    {
        $recriaId = DB::table('activities')->where('code', 'RECRIA')->value('id');
        $terneroId = DB::table('animal_categories')->where('code', 'TERNERO')->value('id');
        $companyIds = DB::table('companies')->pluck('id');

        foreach (self::TYPES as $type) {
            if (!DB::table('batch_types')->where('code', $type['code'])->exists()) {
                DB::table('batch_types')->insert($type + [
                    'activity_id' => $recriaId,
                    'is_active' => true,
                    'is_selectable' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $typeId = DB::table('batch_types')->where('code', $type['code'])->value('id');

            foreach ($companyIds as $companyId) {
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

            if ($terneroId === null) {
                continue;
            }

            $mapped = DB::table('batch_type_categories')
                ->where('batch_type_id', $typeId)
                ->where('animal_category_id', $terneroId)
                ->whereNull('animal_subcategory_id')
                ->exists();

            if (!$mapped) {
                DB::table('batch_type_categories')->insert([
                    'batch_type_id' => $typeId,
                    'animal_category_id' => $terneroId,
                    'animal_subcategory_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $typeIds = DB::table('batch_types')
            ->whereIn('code', array_column(self::TYPES, 'code'))
            ->pluck('id');

        if ($typeIds->isEmpty()) {
            return;
        }

        if (DB::table('batches')->whereIn('batch_type_id', $typeIds)->exists()) {
            throw new RuntimeException('Cannot roll back: there are calf recría batches. Change their type first.');
        }

        DB::table('batch_type_categories')->whereIn('batch_type_id', $typeIds)->delete();
        DB::table('company_batch_type')->whereIn('batch_type_id', $typeIds)->delete();
        DB::table('batch_types')->whereIn('id', $typeIds)->delete();
    }
};
