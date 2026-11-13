<?php

declare(strict_types=1);

namespace App\Core\Access;

use App\Core\Enums\SystemRole;
use App\Core\Exceptions\MembershipDomainException;

/**
 * Who may change whom in "Usuarios y permisos". The rank orders the hierarchy:
 *
 *  - nobody changes their own access (role, single grants, removal);
 *  - nobody changes a member of equal or higher rank: an ADMIN never touches an OWNER or another
 *    ADMIN, so the last OWNER can only leave through the platform;
 *  - a role is assigned only below one's own rank, except that an OWNER may name a co-owner;
 *  - a single permission is granted only if the granter holds it and it is not role-only;
 *  - veterinarians are managed from Sanidad (their portal role), not here.
 */
final class MembershipRules
{
    public static function assertCanManage(SystemRole $actor, SystemRole $target, bool $isSelf): void
    {
        if ($isSelf) {
            throw new MembershipDomainException('No podés modificar tu propio acceso: lo hace otro dueño o administrador.');
        }

        if ($target === SystemRole::VETERINARIAN) {
            throw new MembershipDomainException('Los veterinarios se gestionan desde Sanidad.');
        }

        if ($target->rank() >= $actor->rank()) {
            throw new MembershipDomainException(
                "No podés modificar a un miembro con rol {$target->label()}: tiene tu mismo rango o uno mayor."
            );
        }
    }

    public static function assertCanAssign(SystemRole $actor, SystemRole $role): void
    {
        if ($role === SystemRole::VETERINARIAN) {
            throw new MembershipDomainException('El rol Veterinario se asigna desde Sanidad, al invitar al profesional.');
        }

        $coOwner = $actor === SystemRole::OWNER && $role === SystemRole::OWNER;

        if (!$coOwner && $role->rank() >= $actor->rank()) {
            throw new MembershipDomainException("No podés asignar el rol {$role->label()}.");
        }
    }

    public static function assertCanGrant(PermissionSet $actorPermissions, string $code): void
    {
        if (!PermissionCatalog::isGrantable($code)) {
            throw new MembershipDomainException('Ese permiso sólo se obtiene con el rol, no como permiso suelto.');
        }

        if (!$actorPermissions->has($code)) {
            throw new MembershipDomainException('No podés dar un permiso que vos no tenés.');
        }
    }

    /** @return list<SystemRole> the roles the actor may assign, highest first */
    public static function assignableBy(SystemRole $actor): array
    {
        return array_values(array_filter(
            SystemRole::cases(),
            function (SystemRole $role) use ($actor): bool {
                try {
                    self::assertCanAssign($actor, $role);

                    return true;
                } catch (MembershipDomainException) {
                    return false;
                }
            }
        ));
    }
}
