<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles and permissions per company. Catalog tables (modules, submodules, permissions, roles,
 * permission_role) are product data, equal in every tenant and filled by the next migration.
 * A permission always hangs from a submodule; a module only groups.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();              // "commercial"
            $table->string('name', 80);                        // "Comercial"
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('submodules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_id')->constrained('modules')->restrictOnDelete();
            $table->string('code', 80)->unique();              // "commercial.sales"
            $table->string('name', 80);                        // "Ventas"
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['module_id', 'sort_order']);
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            // NOT NULL: there is no module-wide permission.
            $table->foreignId('submodule_id')->constrained('submodules')->restrictOnDelete();
            $table->string('action', 16);                      // view | write | void | execute
            $table->string('code', 120)->unique();             // "commercial.sales.write"
            $table->string('name', 120);
            $table->timestamps();

            $table->unique(['submodule_id', 'action']);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();              // OWNER | ADMIN | FOREMAN | VETERINARIAN
            $table->string('name', 80);
            // Orders the hierarchy only; permissions come from permission_role.
            $table->unsignedSmallInteger('rank')->default(0);
            // Shipped roles are not edited from the app; leaves room for client roles.
            $table->boolean('is_system')->default(true);
            $table->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['role_id', 'permission_id']);
        });

        // A single permission granted to one member, on top of their role, optionally until a date.
        Schema::create('company_user_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_user_id')->constrained('company_user')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();       // null = permanent
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_user_id', 'permission_id'], 'cup_member_permission_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_user_permissions');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('submodules');
        Schema::dropIfExists('modules');
    }
};
