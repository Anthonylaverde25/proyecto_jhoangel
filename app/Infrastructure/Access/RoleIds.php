<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Core\Enums\SystemRole;
use Illuminate\Support\Facades\DB;

/** The `roles.id` of a system role in the current tenant database. */
final class RoleIds
{
    public static function of(SystemRole $role): int
    {
        $id = DB::table('roles')->where('code', $role->value)->value('id');

        if ($id === null) {
            throw new \RuntimeException("The role {$role->value} is not in the catalog: run the tenant migrations.");
        }

        return (int) $id;
    }
}
