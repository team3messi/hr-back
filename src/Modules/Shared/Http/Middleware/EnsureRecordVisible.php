<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * A.18 / RA-1 / RA-2: a record the caller may not see answers 404 on EVERY route (show, actions, sub-resources), like
 * an unknown id, so an action never confirms that it exists. Runs after route-model binding and before the form request:
 * "may see" (404) → "may act" (403, the action's own check) → state (422).
 *
 * Usage: `->middleware('visible:leaveRequest')` (ability `view`) or `'visible:custody,custody.view-record'`; the
 * ability is the one the record's show endpoint uses. Alternatives separated by `|` (any one is enough), for a
 * sub-resource some readers reach through their own permission: `'visible:employee,view|custody.view-employee'`.
 */
final class EnsureRecordVisible
{
    public function handle(Request $request, Closure $next, string $parameter, string $ability = 'view'): Response
    {
        $record = $request->route($parameter);

        if ($record instanceof Model && ! Gate::forUser($request->user())->any(explode('|', $ability), [$record])) {
            abort(404);
        }

        return $next($request);
    }
}
