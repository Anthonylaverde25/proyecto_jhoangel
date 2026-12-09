<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the bulls of a natural service are, with dates (P18): stored once per order, not per bull.
 * paddock_id null = a place not registered in the system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_order_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('service_order_id')->constrained('service_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id')->nullable();
            $table->date('entered_on');
            $table->date('left_on')->nullable();               // null = current place
            $table->string('source', 30);                      // PaddockStaySource
            $table->foreignId('moved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'])
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->index(['service_order_id', 'left_on'], 'idx_sol_order_open');
            $table->index(['paddock_id', 'left_on'], 'idx_sol_paddock_open');
        });

        $this->createGuards();
    }

    public function down(): void
    {
        Schema::dropIfExists('service_order_locations');
    }

    /** One current place per order, and one running natural service per registered paddock. */
    private function createGuards(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_sol_one_open_per_order ON service_order_locations (service_order_id) WHERE left_on IS NULL');
            DB::statement('CREATE UNIQUE INDEX uq_sol_one_order_per_paddock ON service_order_locations (paddock_id) WHERE left_on IS NULL AND paddock_id IS NOT NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_sol_one_open_per_order ON service_order_locations ((IF(left_on IS NULL, service_order_id, NULL)))');
        DB::statement('CREATE UNIQUE INDEX uq_sol_one_order_per_paddock ON service_order_locations ((IF(left_on IS NULL, paddock_id, NULL)))');
    }
};
