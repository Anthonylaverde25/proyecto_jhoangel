<?php

declare(strict_types=1);

namespace App\Core\Entities;

use DateTimeImmutable;

/** A single permission granted to one member on top of their role, optionally until a date. */
final class PermissionGrantEntity
{
    public function __construct(
        private readonly int $id,
        private readonly string $code,
        private readonly string $name,
        private readonly ?string $reason,
        private readonly DateTimeImmutable $startsAt,
        private readonly ?DateTimeImmutable $expiresAt,
        private readonly ?string $grantedByName,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getStartsAt(): DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getGrantedByName(): ?string
    {
        return $this->grantedByName;
    }
}
