<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\SystemRole;

/**
 * A person on the company's staff. The access (login email and role in this company) is present
 * only when the employee is also a user of the system.
 */
final class EmployeeEntity
{
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $phone,
        public readonly ?string $accessEmail = null,
        public readonly ?SystemRole $accessRole = null,
    ) {
    }

    public function hasAccess(): bool
    {
        return $this->accessEmail !== null;
    }
}
