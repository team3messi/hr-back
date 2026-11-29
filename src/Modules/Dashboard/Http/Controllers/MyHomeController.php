<?php

declare(strict_types=1);

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Dashboard\Services\MyHome;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MyHomeController extends Controller
{
    /**
     * My home (employee dashboard).
     *
     * V45: everything about you in one call. Each part is exactly the `data` of its own endpoint for you (same
     * permissions and masking) and is ABSENT when that endpoint refuses you: profile (me/profile), leave_balances,
     * attendance_month (this month's totals), schedule (today, with the week's hours in `version.days`), evaluations
     * (scope=mine, 6 newest), evaluation_summary, warnings, thank_you_letters, circulars, circulars_pending (awaiting
     * your acknowledgment), memos (mine), leave_requests, trainings (5 newest each), custody, contracts and
     * unread_notifications. `meta.totals` holds each list part's full count. 404 for an account without an employee
     * record (e.g. the system admin).
     *
     * @throws NotFoundHttpException an account without an employee record
     */
    public function __invoke(Request $request, MyHome $home): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        if ($user->employee_id === null) {
            throw new NotFoundHttpException;
        }

        $result = $home->build($request, $user->employee_id);

        return response()->json([
            'data' => (object) $result['parts'],
            'meta' => ['totals' => (object) $result['totals']],
        ]);
    }
}
