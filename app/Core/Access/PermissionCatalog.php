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
                // A weighing is never deleted: no void.
                'weighings' => ['name' => 'Pesadas', 'actions' => ['view', 'write']],
                'transfers' => ['name' => 'Traslados', 'actions' => ['view', 'write', 'void']],
                'orders' => ['name' => 'Órdenes a ejecutar', 'actions' => ['view', 'execute']],
            ],
        ],
        // The company's configuration screen (/settings), one submodule per menu group. It guards
        // the screen and every write; reading the catalogs stays open to any member, because the
        // work screens use them as selectors. Per-user preferences (appearance, theme) are not
        // company configuration and need no permission.
        'settings' => [
            'name' => 'Configuración',
            'submodules' => [
                'company' => ['name' => 'Datos de la empresa', 'actions' => ['view', 'write']],
                // Who enters the company and what they may do. Only through a role: never a single grant.
                'users' => ['name' => 'Usuarios y permisos', 'actions' => ['manage']],
                // The people who work for the company (employees), with or without access to the system.
                'staff' => ['name' => 'Personal', 'actions' => ['view', 'write']],
                // Activities, animal categories, breeds, dentition, weighing types, work templates.
                'livestock' => ['name' => 'Hacienda', 'actions' => ['view', 'write']],
                // Warehouses (and cryo tanks), units of measure, item categories.
                'supplies' => ['name' => 'Insumos', 'actions' => ['view', 'write']],
                // Connecting an AI client (MCP) on the member's behalf: issuing a token or approving
                // an OAuth request, and keeping the ones already issued working.
                'ai' => ['name' => 'Conexiones de IA', 'actions' => ['manage']],
                // What the AI channels (assistant, MCP, WhatsApp) recorded in the company, by whom.
                'ai_activity' => ['name' => 'Registros de IA', 'actions' => ['view']],
            ],
        ],
        // Reproducción: one submodule per stage of the breeding cycle. Discarding what never started
        // is write; cutting an issued order or an insemination is void.
        'breeding' => [
            'name' => 'Reproducción',
            'submodules' => [
                // Service orders (natural and AI), bulls, inseminations, closing the service, LSER-01.
                'services' => ['name' => 'Servicio', 'actions' => ['view', 'write', 'void']],
                // Gestation diagnosis (manual, bulk, AI, OCR), not diagnosed, incidents, abortion and loss.
                'diagnosis' => ['name' => 'Tacto', 'actions' => ['view', 'write']],
                // Calving orders, births, PAR-01, pending paternity.
                'births' => ['name' => 'Parición', 'actions' => ['view', 'write', 'void']],
                // Weaning orders, deviations, DEST-01.
                'weaning' => ['name' => 'Destete', 'actions' => ['view', 'write', 'void']],
            ],
        ],
        // Sanidad (/health). Reading a bull's health verdict stays open: choosing a bull for
        // service (orders, replacement, start of service, TOR-01/LSER-01) hides the unfit ones
        // with it. Recording or changing that verdict is this module.
        'health' => [
            'name' => 'Sanidad',
            'submodules' => [
                // Pre-service: bull evaluations, chute sheet, diagnoses, lab results, clinical history.
                'evaluations' => ['name' => 'Evaluación pre-servicio', 'actions' => ['view', 'write']],
                // Diagnostic protocols digitized from external evidence (lab reports).
                'protocols' => ['name' => 'Protocolos de diagnóstico', 'actions' => ['view', 'write', 'void']],
                // Licensed professionals and their batch assignments.
                'veterinarians' => ['name' => 'Veterinarios', 'actions' => ['view', 'write']],
                // Temporary keys of the veterinary portal.
                'portal' => ['name' => 'Portal veterinario', 'actions' => ['view', 'write']],
            ],
        ],
    ];

    /** Granted only by a role, never as a single permission: it would let a member escalate. */
    public const ROLE_ONLY_PREFIXES = ['settings.users.'];

    public const ACTION_NAMES = [
        'view' => 'Ver',
        'write' => 'Operar',
        'void' => 'Anular',
        'execute' => 'Ejecutar',
        'manage' => 'Administrar',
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

    public static function isGrantable(string $code): bool
    {
        foreach (self::ROLE_ONLY_PREFIXES as $prefix) {
            if (str_starts_with($code, $prefix)) {
                return false;
            }
        }

        return in_array($code, self::codes(), true);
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
