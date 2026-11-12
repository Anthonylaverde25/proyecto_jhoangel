<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * The member lacks the permission the action needs. Rendered as 403, never as a 422: it is not a
 * broken business rule but a door the role does not open.
 */
final class AccessDeniedException extends \RuntimeException
{
    /** @param list<string> $permissions any of these would have been enough */
    public function __construct(string $message, private readonly array $permissions = [])
    {
        parent::__construct($message);
    }

    /** @param list<string> $permissions */
    public static function missing(array $permissions, string $message = 'No tenés permiso para esta acción.'): self
    {
        return new self($message, $permissions);
    }

    /** @return list<string> */
    public function getPermissions(): array
    {
        return $this->permissions;
    }
}
