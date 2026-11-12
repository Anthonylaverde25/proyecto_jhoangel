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

    public const HERD_ORDERS_VIEW = 'herd.orders.view';
    public const HERD_ORDERS_EXECUTE = 'herd.orders.execute';
}
