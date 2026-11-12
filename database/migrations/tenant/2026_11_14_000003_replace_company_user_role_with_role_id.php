<?php

declare(strict_types=1);

use App\Core\Enums\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The membership's free-text role becomes a reference to the role catalog:
 * owner → OWNER, admin → ADMIN, operator (and anything unknown) → FOREMAN,
 * veterinarian → VETERINARIAN. One membership per (company, user): a duplicated pair keeps the
 * row with the highest role, so nobody is demoted by the cleanup.
 */
return new class extends Migration
{
    private const LEGACY = [
        'OWNER' => 'owner',
        'ADMIN' => 'admin',
        'FOREMAN' => 'operator',
        'VETERINARIAN' => 'veterinarian',
    ];

    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id')->nullable()->after('user_id');
        });

        $roleIds = DB::table('roles')->pluck('id', 'code');
        $ranks = DB::table('roles')->pluck('rank', 'id');

        foreach (DB::table('company_user')->select('role')->distinct()->pluck('role') as $legacy) {
            DB::table('company_user')
                ->where('role', $legacy)
                ->update(['role_id' => $roleIds[SystemRole::fromLegacy($legacy)->value]]);
        }

        $this->removeDuplicatedMemberships($ranks->all());

        Schema::table('company_user', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id')->nullable(false)->change();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            $table->unique(['company_id', 'user_id'], 'company_user_member_unique');
        });

        Schema::table('company_user', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }

    public function down(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->string('role')->default('operator')->after('user_id');
        });

        foreach (DB::table('roles')->pluck('code', 'id') as $roleId => $code) {
            DB::table('company_user')->where('role_id', $roleId)->update(['role' => self::LEGACY[$code] ?? 'operator']);
        }

        Schema::table('company_user', function (Blueprint $table) {
            $table->dropUnique('company_user_member_unique');
            $table->dropForeign(['role_id']);
        });

        Schema::table('company_user', function (Blueprint $table) {
            $table->dropColumn('role_id');
        });
    }

    /** @param array<int, int> $ranks role id => rank */
    private function removeDuplicatedMemberships(array $ranks): void
    {
        $pairs = DB::table('company_user')
            ->select('company_id', 'user_id')
            ->groupBy('company_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($pairs as $pair) {
            $rows = DB::table('company_user')
                ->where('company_id', $pair->company_id)
                ->where('user_id', $pair->user_id)
                ->get(['id', 'role_id'])
                ->sortByDesc(fn ($row) => [$ranks[(int) $row->role_id] ?? 0, -$row->id])
                ->values();

            DB::table('company_user')->whereIn('id', $rows->slice(1)->pluck('id'))->delete();
        }
    }
};
