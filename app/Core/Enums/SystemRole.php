<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The roles the product ships with. A role is a named set of permissions (RoleMatrix); its rank
 * only orders the hierarchy ("an ADMIN does not touch an OWNER") and grants nothing.
 *
 * VETERINARIAN is not staff: it holds no module permission and only enters the veterinary portal.
 */
enum SystemRole: string
{
    case OWNER = 'OWNER';
    case ADMIN = 'ADMIN';
    case FOREMAN = 'FOREMAN';
    case VETERINARIAN = 'VETERINARIAN';

    public function label(): string
    {
        return match ($this) {
            self::OWNER => 'Dueño',
            self::ADMIN => 'Administrador',
            self::FOREMAN => 'Encargado',
            self::VETERINARIAN => 'Veterinario',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::OWNER => 30,
            self::ADMIN => 20,
            self::FOREMAN => 10,
            self::VETERINARIAN => 0,
        };
    }

    /** Staff of the company: everyone but the portal-only veterinarian. */
    public function isStaff(): bool
    {
        return $this !== self::VETERINARIAN;
    }

    /** @return list<string> */
    public static function staffCodes(): array
    {
        return array_values(array_map(
            fn (self $role) => $role->value,
            array_filter(self::cases(), fn (self $role) => $role->isStaff())
        ));
    }

    /**
     * The legacy `company_user.role` text this role replaces. Unknown text falls back to the
     * lowest staff role, never to a higher one.
     */
    public static function fromLegacy(?string $legacy): self
    {
        return match (strtolower(trim((string) $legacy))) {
            'owner' => self::OWNER,
            'admin' => self::ADMIN,
            'veterinarian' => self::VETERINARIAN,
            default => self::FOREMAN,
        };
    }
}
