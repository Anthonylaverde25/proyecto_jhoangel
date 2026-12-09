<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where each batch was and between which dates. The open stay (left_on null) is the batch's
 * current paddock: there is no copy on batches (P26), and the database keeps one open stay per
 * batch at most.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batch_paddock_stays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('paddock_id');
            $table->date('entered_on');
            $table->date('left_on')->nullable();               // null = current stay
            $table->string('source', 30);                      // PaddockStaySource: how the entry was recorded
            $table->string('exit_source', 30)->nullable();     // PaddockStayExitSource: how it was closed
            $table->foreignId('moved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['batch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('batches')->cascadeOnDelete();
            $table->foreign(['paddock_id', 'company_id'])
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->index(['batch_id', 'left_on'], 'idx_bps_batch_open');
            $table->index(['paddock_id', 'left_on'], 'idx_bps_paddock_open');
            $table->index(['company_id', 'paddock_id', 'entered_on'], 'idx_bps_paddock_timeline');
        });

        $this->createOneOpenStayGuard();
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_paddock_stays');
    }

    /** At most one open stay per batch. SQLite: partial unique index. MySQL: functional unique index. */
    private function createOneOpenStayGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_bps_one_open_per_batch ON batch_paddock_stays (batch_id) WHERE left_on IS NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_bps_one_open_per_batch ON batch_paddock_stays ((IF(left_on IS NULL, batch_id, NULL)))');
    }
};
