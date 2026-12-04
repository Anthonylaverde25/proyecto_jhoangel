<?php

declare(strict_types=1);

namespace App\Core\Entities;

final class CompanyEntity
{
    /** @var list<string> */
    private array $permissions = [];

    public function __construct(
        private readonly ?int $id,
        private string $name,
        private ?string $renspa,
        private ?string $location,
        private bool $isActive = true,
        private ?string $role = null,
        private ?string $cuit = null,
        private ?int $employeeId = null
    ) {}

    /** Digits only; null while the company has not loaded it. */
    public function getCuit(): ?string
    {
        return $this->cuit;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getRenspa(): ?string
    {
        return $this->renspa;
    }

    public function setRenspa(?string $renspa): void
    {
        $this->renspa = $renspa;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function setLocation(?string $location): void
    {
        $this->location = $location;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): void
    {
        $this->isActive = $isActive;
    }

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function setRole(?string $role): void
    {
        $this->role = $role;
    }

    /** Linked employee id of the signed-in user inside this company, when one exists. */
    public function getEmployeeId(): ?int
    {
        return $this->employeeId;
    }

    /**
     * The member's effective permissions in this company (role ∪ grants in force), so the SPA can
     * mirror what the API will allow. Empty until resolved.
     *
     * @return list<string>
     */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    /** @param list<string> $permissions */
    public function setPermissions(array $permissions): void
    {
        $this->permissions = $permissions;
    }
}
