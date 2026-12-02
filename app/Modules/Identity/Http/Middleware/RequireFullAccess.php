<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Support\DataAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * For what is computed over every file at once, the dashboards and the exports (D-058): refused to a user kept
 * from any data (a branch, hidden fields, registers or documents), whatever their permissions.
 */
class RequireFullAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (DataAccess::current()->restricted()) {
            throw new AccessDeniedHttpException(__('identity.full_access_needed'));
        }

        return $next($request);
    }
}
