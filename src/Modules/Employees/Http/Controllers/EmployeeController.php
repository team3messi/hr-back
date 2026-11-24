<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Actions\CreateEmployeePhotoUrl;
use Modules\Employees\Actions\ListEmployeeOptions;
use Modules\Employees\Actions\ListEmployees;
use Modules\Employees\Actions\ListJobHistory;
use Modules\Employees\Actions\RequestOrTerminateEmployee;
use Modules\Employees\Actions\UpdateEmployee;
use Modules\Employees\Actions\UpdateMyProfile;
use Modules\Employees\Actions\UploadEmployeePhoto;
use Modules\Employees\Http\Requests\EmployeeOptionsRequest;
use Modules\Employees\Http\Requests\ListEmployeesRequest;
use Modules\Employees\Http\Requests\MyPhotoRequest;
use Modules\Employees\Http\Requests\PaginationRequest;
use Modules\Employees\Http\Requests\StoreEmployeeRequest;
use Modules\Employees\Http\Requests\TerminateEmployeeRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeRequest;
use Modules\Employees\Http\Requests\UpdateMyProfileRequest;
use Modules\Employees\Http\Requests\UploadEmployeePhotoRequest;
use Modules\Employees\Http\Resources\EmployeeOptionResource;
use Modules\Employees\Http\Resources\EmployeeResource;
use Modules\Employees\Http\Resources\JobHistoryResource;
use Modules\Employees\Http\Resources\TerminationRequestResource;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Employees\Services\EmployeeOverview;
use Modules\Identity\Http\Resources\PasswordResetRequestResource;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Employees
 */
final class EmployeeController extends Controller
{
    /**
     * List employees.
     *
     * Paginated (15 per page by default, `per_page` up to 100), ordered by employee number.
     * Users with `employees.view_all` see everyone; a department manager sees only the employees of
     * their departments' whole subtree; anyone else gets 403. Financial fields of other employees are only
     * included for users with `employees.view_financial` (an employee always sees their own).
     */
    public function index(ListEmployeesRequest $request, ListEmployees $action): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Employee::class);

        return EmployeeResource::collection($action->handle(
            $this->user($request),
            $request->filters(),
            $request->integer('per_page', 15),
        ));
    }

    /**
     * Employee picker options.
     *
     * B2-2: ACTIVE employees as `{id, employee_number, name}` only. HR, the CEO, the Deputy CEO and every department
     * head; others 403. `search` matches the name or the employee number; `team=1` narrows to the subtree(s) you
     * manage. Throttled (60 / minute).
     */
    public function options(EmployeeOptionsRequest $request, ListEmployeeOptions $action): AnonymousResourceCollection
    {
        return EmployeeOptionResource::collection($action->handle($request->viewer(), $request->search(), $request->team(), $request->perPage()));
    }

    /**
     * Show an employee.
     *
     * Allowed for the employee themself, their department manager (whole subtree) and users with
     * `employees.view_all`.
     */
    public function show(Employee $employee): EmployeeResource
    {
        Gate::authorize('view', $employee);

        return new EmployeeResource($employee->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Employee overview (the record tabs in one call).
     *
     * W-2: each part is exactly the `data` of its own endpoint for you (same permissions and masking), and is ABSENT
     * when that endpoint refuses you: profile (GET employees/{id}), contracts, documents, leave_balances, custody,
     * schedule, job_history, evaluations (evaluations/summary), warnings and thank_you_letters (their lists filtered by
     * this employee, first page), request_history (first page). Never complaints. When you may not open the employee at
     * all, answers what GET employees/{id} answers (403 / 404).
     *
     * @response array{data: array{profile: EmployeeResource, contracts?: list<array<string, string|int|bool|null>>, documents?: list<array<string, string|int|bool|null>>, leave_balances?: list<array<string, string|int|float|bool|null>>, custody?: list<array<string, string|int|float|bool|null>>, schedule?: array<string, string|int|bool|null>, job_history?: list<array<string, string|int|bool|null>>, evaluations?: array<string, string|int|float|bool|null>, warnings?: list<array<string, string|int|bool|null>>, thank_you_letters?: list<array<string, string|int|bool|null>>, request_history?: list<array<string, string|int|bool|null>>}}
     */
    public function overview(Request $request, Employee $employee, EmployeeOverview $overview): JsonResponse|Response
    {
        $result = $overview->build($request, $employee->id);

        if ($result['response'] instanceof Response) {
            return $result['response'];
        }

        return response()->json(['data' => (object) $result['parts']]);
    }

    /**
     * My employee profile.
     *
     * The logged-in user's own employee record. 404 for accounts without one (e.g. system admin).
     *
     * @throws NotFoundHttpException an account without an employee record
     * @throws AccessDeniedHttpException the temporary password must be changed first (`password_change_required`)
     */
    public function me(Request $request): EmployeeResource
    {
        $employee = $this->user($request)->employee;

        if ($employee === null) {
            throw new NotFoundHttpException(__('employees.no_employee_record'));
        }

        return new EmployeeResource($employee->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Update my profile.
     *
     * W-4: your own `phone` and `address` only; any other key is ignored. The login email changes only through the
     * email-confirmation flow. Audited. 404 for accounts without an employee record.
     *
     * @throws NotFoundHttpException an account without an employee record
     */
    public function updateMe(UpdateMyProfileRequest $request, UpdateMyProfile $action): EmployeeResource
    {
        return new EmployeeResource($action->handle($request->ownEmployee(), $request->changes())->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Upload my photo.
     *
     * W-3: replaces your own photo (multipart `photo`, JPG / PNG, max 2 MB). Audited. 404 for accounts without an
     * employee record.
     *
     * @throws NotFoundHttpException an account without an employee record
     */
    public function uploadMyPhoto(MyPhotoRequest $request, UploadEmployeePhoto $action): EmployeeResource
    {
        $photo = $request->file('photo');
        abort_unless($photo instanceof UploadedFile, 422);

        return new EmployeeResource($action->handle($request->ownEmployee(), $photo)->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Create an employee.
     *
     * Requires `employees.manage`. Also creates the first job-history period (from the hire date) and the
     * login account (role `employee`, must change password at first login), in one transaction.
     * The generated temporary password is returned ONCE in `account.temporary_password`: show it to HR.
     * W-10: an optional `contract` block (the fields of POST employees/{id}/contracts) adds the first contract in the
     * same transaction, with the same rules and rights (`contracts.manage`, salary rules); errors are under
     * `contract.*`, and any refusal (403 / 422) creates no employee.
     */
    public function store(StoreEmployeeRequest $request, CreateEmployee $action): JsonResponse
    {
        $result = $action->handle($request->validated());

        return (new EmployeeResource($result['employee']->load(['department', 'jobTitle', 'room'])))
            ->additional([
                /** @var array{user_id: string, temporary_password: string} */
                'account' => [
                    'user_id' => $result['user']->id,
                    'temporary_password' => $result['temporary_password'],
                ],
            ])
            ->response()
            ->setStatusCode(201)
            ->header('Cache-Control', 'no-store'); // the new account's one-time password (owner (c))
    }

    /**
     * Update an employee.
     *
     * Requires `employees.manage`. Only the sent fields change. Changing `department_id` or `job_title_id`
     * of an active employee closes the current job-history period and opens a new one from
     * `effective_date` (default today). Email: on a sensitive account (ceo, deputy_ceo, hr, system_admin) never through
     * the API (403). G-41: for an employee with an account it waits for the new address to confirm. G-44: a FIRST email
     * for an account that has already logged in → 202 with a pending request (`kind: first_email`) for the CEO / Deputy
     * CEO; the other fields are saved.
     * A `hire_date` correction moves the start of the first job-history period. Terminated employees can be
     * corrected (including `terminated_at` and `termination_reason`) but not re-activated.
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee, UpdateEmployee $action): EmployeeResource|JsonResponse
    {
        $data = $request->safe()->except('effective_date');
        $effectiveDate = $request->filled('effective_date') ? $request->string('effective_date')->toString() : null;

        $user = $request->user();
        $result = $action->handleWithRequest($employee, $data, $effectiveDate, $user instanceof User ? $user : null);

        if ($result['first_email_request'] !== null) {
            return (new PasswordResetRequestResource($result['first_email_request']->load(['user', 'requestedBy'])))->response()->setStatusCode(202);
        }

        return new EmployeeResource($result['employee']->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Terminate an employee.
     *
     * Requires `employees.manage`. Blocked (422) while the employee manages any department: assign a new
     * manager first. Sets status `terminated`, closes the job history on `terminated_at`, disables the
     * login account and revokes all its tokens. All data is kept.
     *
     * V19: when the employee's account holds a protected role (hr, system_admin, ceo, deputy_ceo) nothing is
     * terminated yet: a PENDING termination request is created and returned with **202**; the CEO / Deputy CEO
     * approves it under `termination-requests/{id}/approve`. One pending request per employee (422 otherwise).
     */
    public function terminate(TerminateEmployeeRequest $request, Employee $employee, RequestOrTerminateEmployee $action): EmployeeResource|JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $result = $action->handle($employee, $request->string('terminated_at')->toString(), $request->string('termination_reason')->toString(), $user);

        if ($result instanceof EmployeeTerminationRequest) {
            return (new TerminationRequestResource($result->load(['employee', 'requestedBy'])))->response()->setStatusCode(202);
        }

        return new EmployeeResource($result->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Upload the employee's photo.
     *
     * Requires `employees.manage`. JPG/PNG, max 2 MB, multipart/form-data. Replaces the current photo.
     */
    public function uploadPhoto(UploadEmployeePhotoRequest $request, Employee $employee, UploadEmployeePhoto $action): EmployeeResource
    {
        $photo = $request->file('photo');
        abort_unless($photo instanceof UploadedFile, 422);

        return new EmployeeResource($action->handle($employee, $photo)->load(['department', 'jobTitle', 'room']));
    }

    /**
     * Get a link to the employee's photo.
     *
     * Same access as viewing the profile. Returns a signed URL valid for 5 minutes that needs no token
     * (usable in `<img src>`). 404 when the employee has no photo.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function photo(Request $request, Employee $employee, CreateEmployeePhotoUrl $action): JsonResponse
    {
        // Unknown and forbidden answer the same (M-1).
        abort_unless(Gate::allows('view', $employee), 404);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $action->handle($employee, $user)]);
    }

    /**
     * Employee job history.
     *
     * Same access as viewing the profile. Paginated, newest period first; the current period has
     * `ended_on: null`.
     */
    public function jobHistory(PaginationRequest $request, Employee $employee, ListJobHistory $action): AnonymousResourceCollection
    {
        Gate::authorize('view', $employee);

        return JobHistoryResource::collection($action->handle($employee, $request->perPage()));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
