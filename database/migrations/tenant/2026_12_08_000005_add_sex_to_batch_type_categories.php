<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE = 'batch_type_categories_unique';

    private const UNIQUE_BY_SEX = 'batch_type_categories_unique_by_sex';

    /**
     * Each recría batch type receives only its own category, now also by sex:
     *
     *  - `sex` (M / H, null = either) narrows a row: "Ternero en Recría Macho" takes male calves only.
     *  - "Novillitos de Recría" stops taking Novillo: a novillo goes to "Novillos de Recría".
     *
     * Same rows as BatchTypeSeeder: written here too so tenants created before it get them as well.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('batch_type_categories', 'sex')) {
            // The new unique index is created before the old one is dropped: on MySQL the old one also
            // backs the batch_type_id foreign key, which cannot be left without an index.
            Schema::table('batch_type_categories', function (Blueprint $table) {
                // Null = both sexes; M / H = only that sex (AnimalSex).
                $table->char('sex', 1)->nullable()->after('animal_subcategory_id');
                $table->unique(
                    ['batch_type_id', 'animal_category_id', 'animal_subcategory_id', 'sex'],
                    self::UNIQUE_BY_SEX
                );
            });

            Schema::table('batch_type_categories', function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
            });
        }

        $this->narrowCalfTypesBySex();
        $this->dropNovilloFromNovillitos();
    }

    public function down(): void
    {
        if (!Schema::hasColumn('batch_type_categories', 'sex')) {
            return;
        }

        $novillo = DB::table('animal_categories')->where('code', 'NOVILLO')->value('id');
        $steers = DB::table('batch_types')->where('code', 'GROWING_STEERS')->value('id');

        if ($novillo !== null && $steers !== null) {
            DB::table('batch_type_categories')->insertOrIgnore([
                'batch_type_id' => $steers,
                'animal_category_id' => $novillo,
                'animal_subcategory_id' => null,
                'sex' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('batch_type_categories')->update(['sex' => null]);

        Schema::table('batch_type_categories', function (Blueprint $table) {
            $table->unique(['batch_type_id', 'animal_category_id', 'animal_subcategory_id'], self::UNIQUE);
        });

        Schema::table('batch_type_categories', function (Blueprint $table) {
            $table->dropUnique(self::UNIQUE_BY_SEX);
        });

        Schema::table('batch_type_categories', function (Blueprint $table) {
            $table->dropColumn('sex');
        });
    }

    private function narrowCalfTypesBySex(): void
    {
        $ternero = DB::table('animal_categories')->where('code', 'TERNERO')->value('id');

        if ($ternero === null) {
            return;
        }

        foreach (['GROWING_MALE_CALVES' => 'M', 'GROWING_FEMALE_CALVES' => 'H'] as $typeCode => $sex) {
            $typeId = DB::table('batch_types')->where('code', $typeCode)->value('id');

            if ($typeId === null) {
                continue;
            }

            DB::table('batch_type_categories')
                ->where('batch_type_id', $typeId)
                ->where('animal_category_id', $ternero)
                ->whereNull('animal_subcategory_id')
                ->update(['sex' => $sex, 'updated_at' => now()]);
        }
    }

    private function dropNovilloFromNovillitos(): void
    {
        $novillo = DB::table('animal_categories')->where('code', 'NOVILLO')->value('id');
        $steers = DB::table('batch_types')->where('code', 'GROWING_STEERS')->value('id');

        if ($novillo === null || $steers === null) {
            return;
        }

        DB::table('batch_type_categories')
            ->where('batch_type_id', $steers)
            ->where('animal_category_id', $novillo)
            ->delete();
    }
};
