<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Identity\Services\UserAbilities;

/**
 * A login account in the admin account list.
 *
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $employee = $this->employee;
        $viewer = $request->user();
        $abilities = $viewer instanceof User
            ? app(UserAbilities::class)->for($viewer, $this->resource)
            : ['activate' => false, 'deactivate' => false, 'temporary_password' => false, 'roles' => false];

        // The CEO / Deputy CEO (no full-view right): the executive view, the same in the account list (V24, read-only)
        // and on a single account: name, login, roles, active flag, last login and the HR record; never secrets.
        if ($viewer instanceof User && ! Gate::forUser($viewer)->allows('fullView', User::class)) {
            return [
                'id' => $this->id,
                'abilities' => $abilities,
                /** The view (OpenAPI discriminator): a constant of the view, never derived from the account's data. */
                'view' => 'executive',
                /** V24: the account's name, so the CEO / Deputy can find it in the list. */
                'name' => $this->name,
                'email' => $this->email,
                'is_active' => $this->is_active,
                'last_login_at' => $this->last_login_at?->toIso8601String(),
                'roles' => $this->getRoleNames()->values()->all(),
                /** The linked HR record, or null for accounts without one. */
                'employee' => $employee === null ? null : [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                ],
            ];
        }

        return [
            'id' => $this->id,
            /**
             * F3: what the viewer may do on this account now (same rules as the endpoints).
             *
             * @var array{activate: bool, deactivate: bool, temporary_password: bool, roles: bool}
             */
            'abilities' => $abilities,
            /** full (HR, the system admin) | executive (the CEO / Deputy CEO: name, login, roles, active flag, last login, HR record). */
            'view' => 'full',
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            /**
             * Deprecated (V36): always false. There is no forced password change any more.
             *
             * @var bool
             */
            'must_change_password' => false,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            /** @var list<string> */
            'roles' => $this->getRoleNames()->values()->all(),
            /** Linked HR record, or null for accounts without one. */
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'employee_number' => $employee->employee_number,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
