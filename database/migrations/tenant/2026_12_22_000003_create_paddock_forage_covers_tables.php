<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each paddock was used for over time and which forages it had. The open cover (ended_on null)
 * is what it has today: there is no copy on paddocks, and the database keeps one open cover per
 * paddock at most.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_forage_covers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');
            $table->string('land_use', 16);                     // PaddockLandUse: FORAGE | NATURAL | STUBBLE | CROP
            $table->date('started_on')->nullable();             // null = unknown, oldest cover only
            $table->date('ended_on')->nullable();               // null = current cover
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'], 'fk_pfc_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->unique(['id', 'company_id'], 'uq_pfc_id_company');
            $table->index(['paddock_id', 'ended_on'], 'idx_pfc_paddock_open');
            $table->index(['company_id', 'paddock_id', 'started_on'], 'idx_pfc_paddock_timeline');
        });

        Schema::create('paddock_cover_forages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_forage_cover_id');
            $table->unsignedBigInteger('forage_id');
            $table->date('sown_on')->nullable();                // when this plant was sown, if known
            $table->timestamps();

            $table->foreign(['paddock_forage_cover_id', 'company_id'], 'fk_pcf_cover_company')
                ->references(['id', 'company_id'])->on('paddock_forage_covers')->cascadeOnDelete();
            $table->foreign(['forage_id', 'company_id'], 'fk_pcf_forage_company')
                ->references(['id', 'company_id'])->on('forages')->restrictOnDelete();

            $table->unique(['paddock_forage_cover_id', 'forage_id'], 'uq_pcf_cover_forage');
        });

        $this->createOneOpenCoverGuard();
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_cover_forages');
        Schema::dropIfExists('paddock_forage_covers');
    }

    /** At most one open cover per paddock. SQLite: partial unique index. MySQL: functional unique index. */
    private function createOneOpenCoverGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_pfc_one_open_per_paddock ON paddock_forage_covers (paddock_id) WHERE ended_on IS NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_pfc_one_open_per_paddock ON paddock_forage_covers ((IF(ended_on IS NULL, paddock_id, NULL)))');
    }
};
