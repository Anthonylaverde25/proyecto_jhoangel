<?php

declare(strict_types=1);

namespace App\Core\Access;

use App\Core\Enums\SystemRole;

/**
 * What each system role grants. Patterns (`commercial.*`, `herd.orders.*`) are expanded by
 * PermissionCatalog::expand() when the matrix is synchronized; the database only stores codes.
 *
 * FOREMAN (encargado) works the herd but neither voids nor configures: no access to the commercial
 * module (purchases, sales, suppliers, customers), the settings module nor the health module by
 * default; they stay with OWNER/ADMIN. Reading the catalogs as selectors needs no permission.
 * A single permission can still be granted to one member (company_user_permissions).
 */
final class RoleMatrix
{
    /** @var array<string, list<string>> role code => grant patterns */
    public const GRANTS = [
        'OWNER' => ['commercial.*', 'herd.*', 'breeding.*', 'settings.*', 'health.*'],
        'ADMIN' => ['commercial.*', 'herd.*', 'breeding.*', 'settings.*', 'health.*'],
        'FOREMAN' => [
            'herd.animals.view', 'herd.animals.write',
            'herd.batches.view', 'herd.batches.write',
            'herd.weighings.view', 'herd.weighings.write',
            'herd.transfers.view', 'herd.transfers.write',
            'herd.orders.view', 'herd.orders.execute',
            // The whole breeding cycle in the field, without voiding.
            'breeding.services.view', 'breeding.services.write',
            'breeding.diagnosis.view', 'breeding.diagnosis.write',
            'breeding.births.view', 'breeding.births.write',
            'breeding.weaning.view', 'breeding.weaning.write',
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
