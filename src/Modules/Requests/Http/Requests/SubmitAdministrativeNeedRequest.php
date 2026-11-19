<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Services\AttachmentStore;

/** Multipart when an attachment is sent. */
final class SubmitAdministrativeNeedRequest extends FormRequest
{
    private ?Employee $resolvedEmployee = null;

    public function authorize(): bool
    {
        $employee = $this->targetEmployee();

        return $employee instanceof Employee && Gate::allows('createFor', [AdministrativeNeed::class, $employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Submit on behalf of this employee (a manager with rights over them, D4). Default: myself. */
            'employee_id' => ['sometimes', 'uuid'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            /** Optional file: PDF, JPG or PNG, max 10 MB. */
            'attachment' => ['sometimes', 'nullable', ...AttachmentStore::rules()],
        ];
    }

    /** The requester: `employee_id`, or the user's own employee record. Null when it does not exist (→ 403). */
    public function targetEmployee(): ?Employee
    {
        if ($this->resolvedEmployee instanceof Employee) {
            return $this->resolvedEmployee;
        }

        $user = $this->user();
        $id = $this->input('employee_id');

        if ($id === null || $id === '') {
            $this->resolvedEmployee = $user instanceof User ? $user->employee : null;
        } else {
            // Unknown or malformed ids resolve to null, so authorize() answers 403 without revealing which ids exist.
            $this->resolvedEmployee = is_string($id) && Str::isUuid($id) ? Employee::query()->find($id) : null;
        }

        return $this->resolvedEmployee;
    }

    public function title(): string
    {
        return $this->string('title')->toString();
    }

    public function description(): string
    {
        return $this->string('description')->toString();
    }

    public function attachment(): ?UploadedFile
    {
        $file = $this->file('attachment');

        return $file instanceof UploadedFile ? $file : null;
    }
}
