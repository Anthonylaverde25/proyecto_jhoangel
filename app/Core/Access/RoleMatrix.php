<?php

declare(strict_types=1);

namespace App\Core\Access;

use App\Core\Enums\SystemRole;

/**
 * What each system role grants. Patterns (`commercial.*`, `herd.orders.*`) are expanded by
 * PermissionCatalog::expand() when the matrix is synchronized; the database only stores codes.
 *
 * FOREMAN (encargado) works the herd but neither voids nor configures, and has no access to the
 * commercial module by default: purchases, sales, suppliers and customers stay with OWNER/ADMIN.
 * A single permission can still be granted to one member (company_user_permissions).
 */
final class RoleMatrix
{
    /** @var array<string, list<string>> role code => grant patterns */
    public const GRANTS = [
        'OWNER' => ['commercial.*', 'herd.*'],
        'ADMIN' => ['commercial.*', 'herd.*'],
        'FOREMAN' => [
            'herd.animals.view', 'herd.animals.write',
            'herd.batches.view', 'herd.batches.write',
            'herd.weighings.view', 'herd.weighings.write',
            'herd.transfers.view', 'herd.transfers.write',
            'herd.orders.view', 'herd.orders.execute',
            'herd.settings.view',
        ],
        'VETERINARIAN' => [],
    ];

    /** @return list<string> concrete permission codes granted to the role */
    public static function permissionsOf(SystemRole $role): array
    {
        $codes = [];

        foreach (self::GRANTS[$role->value] ?? [] as $pattern) {
            array_push($codes, ...PermissionCatalog::expand($pattern));
        }

        return array_values(array_unique($codes));
    }
}
