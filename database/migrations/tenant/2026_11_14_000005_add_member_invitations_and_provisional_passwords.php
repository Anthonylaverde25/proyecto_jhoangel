<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Members of the company, not only veterinarians:
 * - users.must_change_password: an account created by the owner or the administrator with an
 *   initial password; the app asks its holder to replace it on first sign-in.
 * - user_invitations.role_id: an invitation offers a role. It is a veterinarian invitation
 *   (veterinarian_id, the portal role) or a member invitation (role_id), never neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password');
        });

        Schema::table('user_invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('veterinarian_id')->nullable()->change();
            $table->foreignId('role_id')->nullable()->after('veterinarian_id')->constrained('roles')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE user_invitations ADD CONSTRAINT chk_user_invitations_kind CHECK (veterinarian_id IS NOT NULL OR role_id IS NOT NULL)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE user_invitations DROP CHECK chk_user_invitations_kind');
        }

        if (DB::table('user_invitations')->whereNull('veterinarian_id')->exists()) {
            throw new RuntimeException('Cannot roll back: there are member invitations without a veterinarian.');
        }

        Schema::table('user_invitations', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn('role_id');
            $table->unsignedBigInteger('veterinarian_id')->nullable(false)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
