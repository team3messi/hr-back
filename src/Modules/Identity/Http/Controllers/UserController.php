<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Actions\CreateUserAccount;
use Modules\Identity\Actions\IssueTemporaryPassword;
use Modules\Identity\Actions\ListUsers;
use Modules\Identity\Actions\SetAccountActive;
use Modules\Identity\Actions\SyncUserRoles;
use Modules\Identity\Http\Requests\CreateUserRequest;
use Modules\Identity\Http\Requests\ListUsersRequest;
use Modules\Identity\Http\Requests\SyncUserRolesRequest;
use Modules\Identity\Http\Resources\IssuedPasswordResource;
use Modules\Identity\Http\Resources\PasswordResetRequestResource;
use Modules\Identity\Http\Resources\UserResource;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Accounts
 */
final class UserController
{
    /**
     * List accounts.
     *
     * Search and filter login accounts. Allowed for `roles.manage` (system admin) or `accounts.manage` (HR).
     *
     * @return AnonymousResourceCollection<LengthAwarePaginator<int, UserResource>>
     */
    public function index(ListUsersRequest $request, ListUsers $listUsers): AnonymousResourceCollection
    {
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : null;
        $role = $request->filled('role') ? $request->string('role')->toString() : null;
        $search = $request->filled('search') ? $request->string('search')->toString() : null;

        return UserResource::collection($listUsers->handle($search, $role, $isActive, $request->perPage()));
    }

    /**
     * Show an account.
     *
     * The list's audience: `roles.manage` (system admin) or `accounts.manage` (HR). The CEO and the Deputy CEO see a
     * read-only view (id, email, roles, is_active, last_login_at, abilities) of exactly the accounts they may act on.
     * Any other account answers 404 (never 403: its existence is not confirmed).
     */
    public function show(User $user): UserResource
    {
        abort_unless(Gate::allows('view', $user), 404);

        return new UserResource($user->load(['roles', 'employee']));
    }

    /**
     * Deactivate an account.
     *
     * Logs it out everywhere. Employee accounts: `accounts.manage` (HR); accounts without an employee: `roles.manage`.
     * Sensitive accounts (V7): the CEO's account only by an active Deputy CEO, the Deputy CEO's only by an active CEO,
     * `hr` / `system_admin` accounts by an active CEO or Deputy CEO. Never your own account (403). The last active
     * system admin cannot be deactivated (422). Protected-role accounts notify the CEO and the Deputy CEO. Already
     * inactive: no change.
     *
     * @throws ValidationException the last active system admin
     */
    public function deactivate(Request $request, User $user, SetAccountActive $action): UserResource
    {
        Gate::authorize('changeStatus', $user);

        return new UserResource($action->handle($user, false, $this->actor($request)));
    }

    /**
     * Activate an account.
     *
     * Same rights as deactivating. The account of a terminated employee cannot be activated (422).
     *
     * @throws ValidationException the account of a terminated employee
     */
    public function activate(Request $request, User $user, SetAccountActive $action): UserResource
    {
        Gate::authorize('changeStatus', $user);

        return new UserResource($action->handle($user, true, $this->actor($request)));
    }

    /**
     * Create an account without an employee record: a system admin account.
     *
     * Only an active CEO or (V39) an active system admin, and only with `roles: ["system_admin"]` (422 otherwise; every other role needs an
     * employee-linked account, created together with the employee). No password is returned: a password-reset link
     * is emailed to the new account's address. The CEO and the Deputy CEO are notified.
     *
     * @status 201
     */
    public function store(CreateUserRequest $request, CreateUserAccount $createAccount): JsonResponse
    {
        $user = $createAccount->handle(
            $request->string('name')->toString(),
            $request->string('email')->toString(),
            $request->roles(),
            $this->actor($request),
        );

        return (new UserResource($user))->additional(['meta' => ['reset_link_sent' => true]])->response()->setStatusCode(201);
    }

    /**
     * Issue a new temporary password.
     *
     * Replaces the password with a generated one (returned ONCE), forces a change at next login and logs out
     * every device. Employee accounts: `accounts.manage` (HR). Accounts without an employee: `roles.manage`.
     * A disabled account stays disabled.
     *
     * H-01: the password is returned ONLY for a brand-new ordinary account that has never logged in (the holder is
     * told). Every other account, and every sensitive one (ceo, deputy_ceo, hr, system_admin; V7 decides who may ask),
     * gets a reset link at its own address: the answer is `{"data": {"view": "link_sent", "sent": true}}`, 422 when it has no email
     * address. Sensitive accounts notify the CEO and the Deputy CEO. An account WITHOUT an email: 202 with a
     * pending reset request that an active CEO / Deputy CEO approves (`password-reset-requests/{id}/approve`).
     */
    public function issueTemporaryPassword(Request $request, User $user, IssueTemporaryPassword $issue): JsonResponse
    {
        Gate::authorize('issueTemporaryPassword', $user);

        $result = $issue->handle($user, $this->actor($request));

        if ($result['sent']) {
            return response()->json(['data' => ['view' => 'link_sent', 'sent' => true]]);
        }

        if (isset($result['request'])) {
            return (new PasswordResetRequestResource($result['request']->load(['user', 'requestedBy'])))->response()->setStatusCode(202);
        }

        // A one-time password: never cached anywhere on the way (owner (c)).
        return (new IssuedPasswordResource($result))->response()->header('Cache-Control', 'no-store');
    }

    /**
     * Replace a user's roles.
     *
     * `roles.manage`, or a narrow right: HR (`roles.grant_storekeeper`) may change only `storekeeper`. The sensitive
     * roles (`ceo`, `deputy_ceo`, `hr`, `system_admin`) are granted or removed only by an active CEO, and every such
     * change notifies the CEO and the Deputy CEO (V6, V9); the executive seats (`ceo`, `deputy_ceo`: one holder each)
     * move only through the server commands. Nobody changes the roles of their own account (V21). Accounts linked to
     * an employee must keep `employee`; accounts without one cannot get it. The last active `system_admin` cannot
     * lose that role. A newly granted sensitive role signs the account out on every device; its password is kept
     * (V40). Business-rule violations → 422 on `roles`.
     */
    public function syncRoles(SyncUserRolesRequest $request, User $user, SyncUserRoles $syncRoles): UserResource
    {
        return new UserResource($syncRoles->handle($user, $request->roles(), $request->user()));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $actor;
    }
}
