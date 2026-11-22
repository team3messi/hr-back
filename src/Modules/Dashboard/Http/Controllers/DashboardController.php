<?php

declare(strict_types=1);

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Dashboard\Actions\ShowDashboard;
use Modules\Dashboard\Http\Resources\DashboardResource;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class DashboardController extends Controller
{
    /**
     * My dashboard.
     *
     * The widgets of each account type you hold (several types: all of them, each key once). A `count` widget is the
     * `meta.total` of the list in its `link`, opened as you; a `grouped` widget holds entries, each with its own `value`
     * and `link`; a `value` widget has no link. Computed on request, cached up to 60 seconds for you only, and rebuilt at
     * once when your roles, permissions, department or managed departments change. The system admin gets no widget.
     */
    public function __invoke(Request $request, ShowDashboard $action): DashboardResource
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return new DashboardResource($action->handle($user, app()->getLocale()));
    }
}
