<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * For tests written when routes/api/legacy.php was served without a session: the fixture now
 * signs in as an owner of every company of the tenant, which is what those anonymous calls could
 * reach. Tests about permissions build their own members instead.
 */
trait ActsAsCompanyOwner
{
    protected ?User $companyOwner = null;

    protected function actAsOwnerOfEveryCompany(): User
    {
        $this->companyOwner ??= User::create([
            'name' => 'Dueño de prueba',
            'email' => 'owner-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);

        $this->linkOwnerToEveryCompany();
        $this->actingAs($this->companyOwner, 'sanctum');

        return $this->companyOwner;
    }

    /** Call again after a test creates another company it then addresses through X-Company-ID. */
    protected function linkOwnerToEveryCompany(): void
    {
        $roleId = RoleIds::of(SystemRole::OWNER);
        $linked = DB::table('company_user')->where('user_id', $this->companyOwner->id)->pluck('company_id')->all();

        foreach (Company::query()->whereNotIn('id', $linked)->pluck('id') as $companyId) {
            DB::table('company_user')->insert([
                'company_id' => $companyId,
                'user_id' => $this->companyOwner->id,
                'role_id' => $roleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
