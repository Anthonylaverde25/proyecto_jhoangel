<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\MembershipEntity;
use App\Core\Enums\SystemRole;
use DateTimeImmutable;

/** Memberships of a company (company_user) and their single grants (company_user_permissions). */
interface IMembershipRepository
{
    /** @return list<MembershipEntity> every member of the company with their grants in force */
    public function listForCompany(int $companyId): array;

    public function find(int $membershipId, int $companyId): ?MembershipEntity;

    public function findByUser(int $userId, int $companyId): ?MembershipEntity;

    public function add(int $companyId, int $userId, SystemRole $role, ?int $employeeId = null): int;

    public function changeRole(int $membershipId, SystemRole $role): void;

    public function remove(int $membershipId): void;

    public function grant(
        int $membershipId,
        string $permissionCode,
        ?string $reason,
        ?DateTimeImmutable $expiresAt,
        int $grantedByUserId,
    ): int;

    /** Revokes a grant in force of that membership; false when there is none with that id. */
    public function revokeGrant(int $membershipId, int $grantId, int $revokedByUserId): bool;
}
