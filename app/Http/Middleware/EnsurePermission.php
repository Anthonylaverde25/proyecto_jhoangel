<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `permission:a,b`: the member needs ANY of the listed codes in the active company. Declared on
 * the route (or its group), so a screen hidden in the SPA is also closed when called directly.
 * Deny by default: without an authenticated user or an active company there is no permission.
 */
final class EnsurePermission
{
    public function __construct(private readonly IAccessControl $access)
    {
    }

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if (!$this->access->can(...$permissions)) {
            throw AccessDeniedException::missing(array_values($permissions));
        }

        return $next($request);
    }
}
