<?php

declare(strict_types=1);

namespace App\Core\Access;

/**
 * The product's permission catalog: module → submodule → actions. It is the single source of
 * truth; AccessCatalogSynchronizer copies it into the tenant database (modules, submodules,
 * permissions) and never deletes what is already there.
 *
 * A permission always hangs from a submodule. A module only groups submodules (permissions
 * screen, contracted plan); it never grants anything by itself.
 *
 * Codes are `<module>.<submodule>.<action>`, in English. Names are what the user reads.
 */
final class PermissionCatalog
{
    public const MODULES = [
        'commercial' => [
            'name' => 'Comercial',
            'submodules' => [
                'purchases' => ['name' => 'Compras', 'actions' => ['view', 'write', 'void']],
                'sales' => ['name' => 'Ventas', 'actions' => ['view', 'write', 'void']],
                'suppliers' => ['name' => 'Proveedores', 'actions' => ['view', 'write']],
                'customers' => ['name' => 'Clientes', 'actions' => ['view', 'write']],
            ],
        ],
        'herd' => [
            'name' => 'Hacienda',
            'submodules' => [
                'animals' => ['name' => 'Caravanas', 'actions' => ['view', 'write', 'void']],
                'batches' => ['name' => 'Lotes', 'actions' => ['view', 'write']],
                'weighings' => ['name' => 'Pesadas', 'actions' => ['view', 'write', 'void']],
                'transfers' => ['name' => 'Traslados', 'actions' => ['view', 'write', 'void']],
                'orders' => ['name' => 'Órdenes a ejecutar', 'actions' => ['view', 'execute']],
                'settings' => ['name' => 'Configuración', 'actions' => ['view', 'write']],
            ],
        ],
    ];

    public const ACTION_NAMES = [
        'view' => 'Ver',
        'write' => 'Operar',
        'void' => 'Anular',
        'execute' => 'Ejecutar',
    ];

    /**
     * Every permission code of the catalog, in catalog order.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        $codes = [];

        foreach (self::MODULES as $moduleCode => $module) {
            foreach ($module['submodules'] as $submoduleCode => $submodule) {
                foreach ($submodule['actions'] as $action) {
                    $codes[] = "{$moduleCode}.{$submoduleCode}.{$action}";
                }
            }
        }

        return $codes;
    }

    /**
     * Expands a grant pattern into concrete codes: `commercial.*` (a module), `herd.orders.*`
     * (a submodule) or an exact code. Wildcards only exist in the role matrix, never in the
     * database.
     *
     * @return list<string>
     */
    public static function expand(string $pattern): array
    {
        if (!str_ends_with($pattern, '.*')) {
            if (!in_array($pattern, self::codes(), true)) {
                throw new \InvalidArgumentException("Unknown permission code [{$pattern}].");
            }

            return [$pattern];
        }

        $prefix = substr($pattern, 0, -1);
        $matches = array_values(array_filter(self::codes(), fn (string $code) => str_starts_with($code, $prefix)));

        if ($matches === []) {
            throw new \InvalidArgumentException("The pattern [{$pattern}] matches no permission.");
        }

        return $matches;
    }
}
