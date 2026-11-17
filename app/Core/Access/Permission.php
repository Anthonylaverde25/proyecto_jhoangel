<?php

declare(strict_types=1);

namespace App\Core\Access;

/**
 * Codes referenced from application code and routes, so a typo is a missing constant instead of
 * a silent 403. The full list lives in PermissionCatalog.
 */
final class Permission
{
    public const PURCHASES_VIEW = 'commercial.purchases.view';
    public const PURCHASES_WRITE = 'commercial.purchases.write';
    public const PURCHASES_VOID = 'commercial.purchases.void';

    public const SALES_VIEW = 'commercial.sales.view';
    public const SALES_WRITE = 'commercial.sales.write';
    public const SALES_VOID = 'commercial.sales.void';

    public const SUPPLIERS_VIEW = 'commercial.suppliers.view';
    public const SUPPLIERS_WRITE = 'commercial.suppliers.write';

    public const CUSTOMERS_VIEW = 'commercial.customers.view';
    public const CUSTOMERS_WRITE = 'commercial.customers.write';

    public const HERD_ANIMALS_VIEW = 'herd.animals.view';
    public const HERD_ANIMALS_WRITE = 'herd.animals.write';
    public const HERD_ANIMALS_VOID = 'herd.animals.void';

    public const HERD_BATCHES_VIEW = 'herd.batches.view';
    public const HERD_BATCHES_WRITE = 'herd.batches.write';

    public const HERD_WEIGHINGS_VIEW = 'herd.weighings.view';
    public const HERD_WEIGHINGS_WRITE = 'herd.weighings.write';

    public const HERD_TRANSFERS_VIEW = 'herd.transfers.view';
    public const HERD_TRANSFERS_WRITE = 'herd.transfers.write';
    public const HERD_TRANSFERS_VOID = 'herd.transfers.void';

    public const HERD_ORDERS_VIEW = 'herd.orders.view';
    public const HERD_ORDERS_EXECUTE = 'herd.orders.execute';

    public const BREEDING_SERVICES_VIEW = 'breeding.services.view';
    public const BREEDING_SERVICES_WRITE = 'breeding.services.write';
    public const BREEDING_SERVICES_VOID = 'breeding.services.void';

    public const BREEDING_DIAGNOSIS_VIEW = 'breeding.diagnosis.view';
    public const BREEDING_DIAGNOSIS_WRITE = 'breeding.diagnosis.write';

    public const BREEDING_BIRTHS_VIEW = 'breeding.births.view';
    public const BREEDING_BIRTHS_WRITE = 'breeding.births.write';
    public const BREEDING_BIRTHS_VOID = 'breeding.births.void';

    public const BREEDING_WEANING_VIEW = 'breeding.weaning.view';
    public const BREEDING_WEANING_WRITE = 'breeding.weaning.write';
    public const BREEDING_WEANING_VOID = 'breeding.weaning.void';

    public const SETTINGS_COMPANY_VIEW = 'settings.company.view';
    public const SETTINGS_COMPANY_WRITE = 'settings.company.write';

    public const SETTINGS_USERS_MANAGE = 'settings.users.manage';

    public const SETTINGS_STAFF_VIEW = 'settings.staff.view';
    public const SETTINGS_STAFF_WRITE = 'settings.staff.write';

    public const SETTINGS_LIVESTOCK_VIEW = 'settings.livestock.view';
    public const SETTINGS_LIVESTOCK_WRITE = 'settings.livestock.write';

    public const SETTINGS_SUPPLIES_VIEW = 'settings.supplies.view';
    public const SETTINGS_SUPPLIES_WRITE = 'settings.supplies.write';

    public const SETTINGS_AI_MANAGE = 'settings.ai.manage';

    public const SETTINGS_AI_ACTIVITY_VIEW = 'settings.ai_activity.view';

    public const HEALTH_EVALUATIONS_VIEW = 'health.evaluations.view';
    public const HEALTH_EVALUATIONS_WRITE = 'health.evaluations.write';

    public const HEALTH_PROTOCOLS_VIEW = 'health.protocols.view';
    public const HEALTH_PROTOCOLS_WRITE = 'health.protocols.write';
    public const HEALTH_PROTOCOLS_VOID = 'health.protocols.void';

    public const HEALTH_VETERINARIANS_VIEW = 'health.veterinarians.view';
    public const HEALTH_VETERINARIANS_WRITE = 'health.veterinarians.write';

    public const HEALTH_PORTAL_VIEW = 'health.portal.view';
    public const HEALTH_PORTAL_WRITE = 'health.portal.write';
}
