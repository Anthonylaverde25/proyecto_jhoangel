<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Semen S-C: allows gestation_sires and caravan_lineage to reference an external semen sire
 * (semen_sires) in addition to a physical bull caravan (caravans). Own-bull semen resolves to the
 * bull's caravan (SG1), never to semen_sire_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';

        if (!$isSqlite) {
            Schema::table('gestation_sires', function (Blueprint $table) {
                $table->dropForeign(['sire_id']);
            });
        }

        Schema::table('gestation_sires', function (Blueprint $table) use ($isSqlite) {
            $table->unsignedBigInteger('sire_id')->nullable()->change();
            if (!$isSqlite) {
                $table->foreign('sire_id')->references('id')->on('caravans')->cascadeOnDelete();
            }
            $table->foreignId('semen_sire_id')
                ->nullable()
                ->after('sire_id')
                ->constrained('semen_sires')
                ->restrictOnDelete();
            $table->unique(['gestation_id', 'semen_sire_id'], 'uq_gs_gestation_semen_sire');
        });

        if (!$isSqlite) {
            Schema::table('caravan_lineage', function (Blueprint $table) {
                $table->dropForeign(['father_id']);
            });
        }

        Schema::table('caravan_lineage', function (Blueprint $table) use ($isSqlite) {
            if (!$isSqlite) {
                $table->foreign('father_id')->references('id')->on('caravans')->restrictOnDelete();
            }
            $table->foreignId('semen_sire_id')
                ->nullable()
                ->after('father_id')
                ->constrained('semen_sires')
                ->restrictOnDelete();
            $table->index('semen_sire_id', 'idx_lineage_semen_sire');
        });

        if (!$isSqlite) {
            DB::statement(
                'ALTER TABLE gestation_sires ADD CONSTRAINT chk_gs_exactly_one_sire CHECK ((sire_id IS NOT NULL) <> (semen_sire_id IS NOT NULL))'
            );
            DB::statement(
                'ALTER TABLE caravan_lineage ADD CONSTRAINT chk_lineage_at_most_one_sire CHECK (NOT (father_id IS NOT NULL AND semen_sire_id IS NOT NULL))'
            );
        }
    }

    public function down(): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';

        if (!$isSqlite) {
            DB::statement('ALTER TABLE gestation_sires DROP CHECK chk_gs_exactly_one_sire');
            DB::statement('ALTER TABLE caravan_lineage DROP CHECK chk_lineage_at_most_one_sire');
        }

        if (!$isSqlite) {
            Schema::table('caravan_lineage', function (Blueprint $table) {
                $table->dropForeign(['father_id']);
                $table->dropForeign(['semen_sire_id']);
            });
        }

        Schema::table('caravan_lineage', function (Blueprint $table) use ($isSqlite) {
            $table->dropIndex('idx_lineage_semen_sire');
            $table->dropColumn('semen_sire_id');
            if (!$isSqlite) {
                $table->foreign('father_id')->references('id')->on('caravans')->nullOnDelete();
            }
        });

        if (!$isSqlite) {
            Schema::table('gestation_sires', function (Blueprint $table) {
                $table->dropForeign(['sire_id']);
                $table->dropForeign(['semen_sire_id']);
            });
        }

        Schema::table('gestation_sires', function (Blueprint $table) use ($isSqlite) {
            $table->dropUnique('uq_gs_gestation_semen_sire');
            $table->dropColumn('semen_sire_id');
            $table->unsignedBigInteger('sire_id')->nullable(false)->change();
            if (!$isSqlite) {
                $table->foreign('sire_id')->references('id')->on('caravans')->cascadeOnDelete();
            }
        });
    }
};
