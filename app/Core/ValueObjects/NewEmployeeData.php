<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Exceptions\MembershipDomainException;

/**
 * The person behind a new staff account: first name, last name and phone, all mandatory. The
 * account name (users.name) is copied from it at sign-up; afterwards each one is edited apart.
 */
final class NewEmployeeData
{
    public readonly string $firstName;
    public readonly string $lastName;
    public readonly string $phone;

    public function __construct(string $firstName, string $lastName, string $phone)
    {
        $this->firstName = trim($firstName);
        $this->lastName = trim($lastName);
        $this->phone = trim($phone);

        if ($this->firstName === '' || $this->lastName === '' || $this->phone === '') {
            throw new MembershipDomainException('Nombre, apellido y teléfono son obligatorios.');
        }
    }

    public function fullName(): string
    {
        return $this->firstName . ' ' . $this->lastName;
    }
}
