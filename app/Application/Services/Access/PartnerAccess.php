<?php

declare(strict_types=1);

namespace App\Application\Services\Access;

use App\Core\Access\Permission;
use App\Core\Entities\PartnerEntity;
use App\Core\Enums\PartnerRole;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;

/**
 * Who may see and edit a partner. A partner has two sides, supplier and customer, each owned by
 * its own submodule (commercial.suppliers / commercial.customers):
 *
 *  - seeing a side: its submodule, or working the flow that picks from it (purchases picks
 *    suppliers, sales picks customers);
 *  - creating on a side, or adding that role to an existing partner: its submodule's write, or the
 *    flow's write (quick creation from the selector while loading a purchase or a sale);
 *  - editing the card (name, CUIT, contacts) or removing a role: the submodule's write of a side
 *    the partner holds. A partner that is both may be edited from either side.
 */
final class PartnerAccess
{
    public function __construct(private readonly IAccessControl $access)
    {
    }

    /**
     * The roles the member may list, intersected with the ones asked for (null = every role).
     *
     * @param list<PartnerRole>|null $requested
     * @return list<PartnerRole>
     */
    public function visibleRoles(?array $requested): array
    {
        $visible = [
            ...($this->seesSuppliers() ? PartnerRole::supplierRoles() : []),
            ...($this->seesCustomers() ? PartnerRole::customerRoles() : []),
        ];

        $roles = $requested === null
            ? $visible
            : array_values(array_filter($requested, fn (PartnerRole $role) => in_array($role, $visible, true)));

        if ($roles === []) {
            throw AccessDeniedException::missing(
                [Permission::SUPPLIERS_VIEW, Permission::CUSTOMERS_VIEW],
                'No tenés acceso a clientes ni proveedores.'
            );
        }

        return $roles;
    }

    public function assertCanSee(PartnerEntity $partner): void
    {
        if (($partner->isSupplier() && $this->seesSuppliers()) || ($partner->isCustomer() && $this->seesCustomers())) {
            return;
        }

        throw AccessDeniedException::missing(
            [Permission::SUPPLIERS_VIEW, Permission::CUSTOMERS_VIEW],
            'No tenés acceso a este cliente o proveedor.'
        );
    }

    /** @param list<PartnerRole> $roles */
    public function assertCanCreateWith(array $roles): void
    {
        foreach ($roles as $role) {
            $this->assertCanAdd($role);
        }
    }

    public function assertCanEdit(PartnerEntity $partner): void
    {
        $this->assertCanSee($partner);

        if (($partner->isSupplier() && $this->access->can(Permission::SUPPLIERS_WRITE))
            || ($partner->isCustomer() && $this->access->can(Permission::CUSTOMERS_WRITE))) {
            return;
        }

        throw AccessDeniedException::missing(
            [Permission::SUPPLIERS_WRITE, Permission::CUSTOMERS_WRITE],
            'No podés editar la ficha de este cliente o proveedor.'
        );
    }

    /**
     * Adding a role follows the creation rule (the flows add it on the fly); removing one needs the
     * submodule of that side.
     *
     * @param list<PartnerRole> $next
     */
    public function assertCanChangeRoles(PartnerEntity $partner, array $next): void
    {
        $this->assertCanSee($partner);

        $current = $partner->getRoles();

        foreach (array_udiff($next, $current, fn ($a, $b) => strcmp($a->value, $b->value)) as $added) {
            $this->assertCanAdd($added);
        }

        foreach (array_udiff($current, $next, fn ($a, $b) => strcmp($a->value, $b->value)) as $removed) {
            $permission = $removed->isSupplier() ? Permission::SUPPLIERS_WRITE : Permission::CUSTOMERS_WRITE;

            if (!$this->access->can($permission)) {
                throw AccessDeniedException::missing([$permission], 'No podés quitarle ese rol.');
            }
        }
    }

    private function assertCanAdd(PartnerRole $role): void
    {
        $permissions = $role->isSupplier()
            ? [Permission::SUPPLIERS_WRITE, Permission::PURCHASES_WRITE]
            : [Permission::CUSTOMERS_WRITE, Permission::SALES_WRITE];

        if (!$this->access->can(...$permissions)) {
            throw AccessDeniedException::missing(
                $permissions,
                $role->isSupplier() ? 'No podés dar de alta proveedores.' : 'No podés dar de alta clientes.'
            );
        }
    }

    private function seesSuppliers(): bool
    {
        return $this->access->can(Permission::SUPPLIERS_VIEW, Permission::PURCHASES_VIEW);
    }

    private function seesCustomers(): bool
    {
        return $this->access->can(Permission::CUSTOMERS_VIEW, Permission::SALES_VIEW);
    }
}
