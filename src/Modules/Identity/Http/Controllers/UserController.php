<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Actions\CreateUserAccount;
use Modules\Identity\Actions\IssueTemporaryPassword;
use Modules\Identity\Actions\ListUsers;
use Modules\Identity\Actions\SetAccountActive;
use Modules\Identity\Actions\SyncUserRoles;
use Modules\Identity\Http\Requests\CreateUserRequest;
use Modules\Identity\Http\Requests\ListUsersRequest;
use Modules\Identity\Http\Requests\SyncUserRolesRequest;
use Modules\Identity\Http\Resources\IssuedPasswordResource;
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
     * Same audience as the list: `roles.manage` (system admin) or `accounts.manage` (HR).
     */
    public function show(User $user): UserResource
    {
        Gate::authorize('view', $user);

        return new UserResource($user->load(['roles', 'employee']));
    }

    /**
     * Deactivate an account.
     *
     * Logs it out everywhere. Employee accounts: `accounts.manage` (HR); accounts without an employee: `roles.manage`;
     * accounts holding `ceo` / `owner`: only the owner. Never your own account (403). The last active system admin
     * cannot be deactivated (422). Protected-role accounts notify the owners and the CEO. Already inactive: no change.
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
     */
    public function activate(Request $request, User $user, SetAccountActive $action): UserResource
    {
        Gate::authorize('changeStatus', $user);

        return new UserResource($action->handle($user, true, $this->actor($request)));
    }

    /**
     * Create an account without an employee record.
     *
     * For accounts such as the owner or an extra system admin (`roles.manage` only). Employee accounts are
     * created together with the employee. Returns the generated temporary password ONCE; it must be changed
     * at first login.
     *
     * @status 201
     */
    public function store(CreateUserRequest $request, CreateUserAccount $createAccount): JsonResponse
    {
        $result = $createAccount->handle(
            $request->string('name')->toString(),
            $request->string('email')->toString(),
            $request->roles(),
            $request->user(),
        );

        return (new IssuedPasswordResource($result))->response()->setStatusCode(201);
    }

    /**
     * Issue a new temporary password.
     *
     * Replaces the password with a generated one (returned ONCE), forces a change at next login and logs out
     * every device. Employee accounts: `accounts.manage` (HR). Accounts without an employee: `roles.manage`.
     * A disabled account stays disabled.
     */
    public function issueTemporaryPassword(User $user, IssueTemporaryPassword $issue): IssuedPasswordResource
    {
        Gate::authorize('issueTemporaryPassword', $user);

        return new IssuedPasswordResource($issue->handle($user));
    }

    /**
     * Replace a user's roles.
     *
     * `roles.manage`, or a narrow right: Administration may change only `storekeeper`; the owner only `ceo` / `owner`.
     * Only the owner may grant or remove `ceo` / `owner`; nobody may give themselves hr, administration, ceo,
     * deputy_ceo or owner (every change of these 5 notifies the owners and the CEO). Accounts linked to an employee
     * must keep `employee`; accounts without one cannot get it. The last active `system_admin` cannot lose that role.
     * Business-rule violations → 422 on `roles`.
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
