<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** W-3: POST me/photo: the caller's OWN photo (any body field naming another employee is ignored). */
final class MyPhotoRequest extends FormRequest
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
            /** JPG or PNG (content-checked), max 2 MB (P11). Replaces your current photo. */
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:min_width=1,min_height=1'],
        ];
    }

    /** The caller's own employee record; 404 for an account without one (e.g. the system admin). */
    public function ownEmployee(): Employee
    {
        $user = $this->user();
        $employee = $user instanceof User ? $user->employee : null;

        return $employee instanceof Employee ? $employee : throw new NotFoundHttpException(__('employees.no_employee_record'));
    }
}
