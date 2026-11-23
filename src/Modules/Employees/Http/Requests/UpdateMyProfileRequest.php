<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * W-4: PATCH me/profile: the caller's own phone and address ONLY. Every other key is ignored (never applied); the login
 * email changes only through the confirmation flow (G-41).
 */
final class UpdateMyProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $this->ownEmployee();

        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array{phone?: string|null, address?: string|null} */
    public function changes(): array
    {
        /** @var array{phone?: string|null, address?: string|null} $changes */
        $changes = array_intersect_key($this->validated(), array_flip(['phone', 'address']));

        return $changes;
    }

    /** The caller's own employee record; 404 for an account without one (e.g. the system admin). */
    public function ownEmployee(): Employee
    {
        $user = $this->user();
        $employee = $user instanceof User ? $user->employee : null;

        return $employee instanceof Employee ? $employee : throw new NotFoundHttpException(__('employees.no_employee_record'));
    }
}
