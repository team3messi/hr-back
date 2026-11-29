<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Identity\Services\SecurityNotice;

/**
 * The logged-in user (login and GET auth/me).
 *
 * @mixin User
 */
final class AuthUserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $employee = $this->employee;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            /** Language of emails and notifications (`ar` or `en`). Saved at login from Accept-Language; change with PATCH auth/me/locale. */
            'locale' => $this->preferredLocale(),
            /**
             * Deprecated (V36): always false. There is no forced password change any more.
             *
             * @var bool
             */
            'must_change_password' => false,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            /** @var list<string> */
            'roles' => $this->getRoleNames()->values()->all(),
            /** @var list<string> */
            'permissions' => $this->getAllPermissions()->pluck('name')->sort()->values()->all(),
            /** Linked HR record, or null for accounts without one. */
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'full_name_ar' => $employee->full_name_ar,
                'full_name_en' => $employee->full_name_en,
                /** Whether the account's employee has a photo: get its signed link from `GET employees/{id}/photo`. */
                'has_photo' => $employee->photo_path !== null,
                'department' => [
                    'id' => $employee->department->id,
                    'name' => $employee->department->name,
                ],
                'job_title' => [
                    'id' => $employee->jobTitle->id,
                    'name' => $employee->jobTitle->name,
                ],
            ],
            /**
             * IDs of every department the user has department-manager rights over (managed departments and their subtrees).
             *
             * @var list<string>
             */
            'managed_department_ids' => $employee?->managedDepartmentSubtreeIds() ?? [],
            /**
             * H-01: after a reset approved for an account without an email, until the password is changed: who asked,
             * who approved and the recent logins (newest first, last 10); null otherwise.
             */
            'security_notice' => SecurityNotice::for($this->resource),
        ];
    }
}
