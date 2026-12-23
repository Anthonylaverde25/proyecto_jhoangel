<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per time a paddock was under water. Whether it is today, how long it lasted and whether it
 * tends to are all read from these rows, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_waterloggings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');
            $table->string('extent', 10);                       // WaterloggingExtent: PARTIAL | TOTAL
            $table->date('started_on');                         // first day with water
            $table->date('ended_on')->nullable();               // first day without it; null = still waterlogged
            $table->decimal('area_ha', 10, 2)->nullable();      // under water, only when partial and known
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'], 'fk_pwl_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->index(['company_id', 'paddock_id', 'started_on'], 'idx_pwl_paddock_timeline');
        });

        $this->createOneOpenGuard();
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_waterloggings');
    }

    /** At most one open row per paddock. SQLite: partial unique index. MySQL: functional unique index. */
    private function createOneOpenGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_pwl_one_open_per_paddock ON paddock_waterloggings (paddock_id) WHERE ended_on IS NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_pwl_one_open_per_paddock ON paddock_waterloggings ((IF(ended_on IS NULL, paddock_id, NULL)))');
    }
};
