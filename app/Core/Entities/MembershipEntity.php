<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\SystemRole;

/** One user's access to one company: their role and the single permissions granted on top. */
final class MembershipEntity
{
    /** @param list<PermissionGrantEntity> $grants grants in force */
    public function __construct(
        private readonly int $id,
        private readonly int $companyId,
        private readonly int $userId,
        private readonly string $userName,
        private readonly string $userEmail,
        private readonly SystemRole $role,
        private readonly bool $mustChangePassword = false,
        private readonly array $grants = [],
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getUserName(): string
    {
        return $this->userName;
    }

    public function getUserEmail(): string
    {
        return $this->userEmail;
    }

    public function getRole(): SystemRole
    {
        return $this->role;
    }

    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    /** @return list<PermissionGrantEntity> */
    public function getGrants(): array
    {
        return $this->grants;
    }
}
