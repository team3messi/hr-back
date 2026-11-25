<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * A.18 on the signed photo file: a caller who sends a Bearer token for an employee they may not see gets 404, like an
 * unknown id, BEFORE the signature check (which would answer 403 and confirm nothing, but differently from the record's
 * other routes). Without a token (a real signed link) or for a viewer who may see the employee, nothing changes.
 */
final class HideEmployeeFromBearerOutsider
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();

        if ($user instanceof User) {
            $id = $request->route('employee');
            $employee = is_string($id) ? Employee::query()->find($id) : null;
            abort_unless($employee instanceof Employee && Gate::forUser($user)->allows('view', $employee), 404);
        }

        return $next($request);
    }
}
