<?php

declare(strict_types=1);

namespace Modules\Circulars\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Circulars\Enums\CircularScope;
use Modules\Circulars\Models\Circular;
use Modules\Identity\Enums\Permission;
use Modules\Organization\Models\Department;
use Modules\Requests\Services\AttachmentStore;

/** Publish a circular (multipart when attachments are sent). Authorized before validation (scope + department). */
final class PublishCircularRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Before validation: the raw input may be anything (an array must reach the rules and answer 422, L-ARR1).
        $raw = $this->input('scope');
        $scope = is_string($raw) ? CircularScope::tryFrom($raw) : null;

        // An unknown scope is a validation error (422) for an organizational publisher, a 403 for anyone else.
        if ($scope === null) {
            return $this->user()?->can(Permission::CircularsPublishOrg->value) ?? false;
        }

        return Gate::allows('publish', [Circular::class, $scope, $this->targetDepartment()]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** department | department_heads | all_employees | departments */
            'scope' => ['required', Rule::enum(CircularScope::class)],
            /** scope department: the department (a manager: one they manage). */
            'department_id' => ['required_if:scope,department', 'nullable', 'uuid'],
            /** scope departments: the chosen departments (their subtrees receive it). */
            'department_ids' => ['required_if:scope,departments', 'array', 'min:1', 'max:1000'],
            'department_ids.*' => $this->elementRules('department_ids', ['uuid', 'distinct', Rule::exists('departments', 'id')]),
            /** Ask recipients to acknowledge receipt (always required for department_heads). */
            'requires_acknowledgment' => ['sometimes', 'boolean'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => AttachmentStore::rules(),
        ];
    }

    public function scope(): CircularScope
    {
        return CircularScope::from($this->string('scope')->toString());
    }

    public function targetDepartment(): ?Department
    {
        $id = $this->input('department_id');

        return is_string($id) && Str::isUuid($id) ? Department::query()->find($id) : null;
    }

    /** @return list<string> */
    public function departmentIds(): array
    {
        return array_values(array_filter($this->array('department_ids'), is_string(...)));
    }

    /** @return list<UploadedFile> */
    public function files(): array
    {
        return array_values(array_filter((array) $this->file('attachments', []), fn ($f): bool => $f instanceof UploadedFile));
    }

    /**
     * P-A05: an id array is capped at 1000 elements; past the cap the per-element rules (one `exists` query each,
     * a quadratic `distinct`) are not run at all: the size error on the array key is the answer.
     *
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    private function elementRules(string $key, array $rules): array
    {
        $value = $this->input($key);

        return is_array($value) && count($value) > 1000 ? [] : $rules;
    }
}
