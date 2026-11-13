<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/** A rule of "Usuarios y permisos" was broken (rank, self, role-only permission): a 422. */
final class MembershipDomainException extends DomainException
{
}
