<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

final class ShowSettingsRequest extends FormRequest
{
    /** settings.manage (system_admin, administration) or attendance.manage (HR, for the attendance settings). */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && ($user->can(Permission::SettingsManage->value) || $user->can(Permission::AttendanceManage->value));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }
}
