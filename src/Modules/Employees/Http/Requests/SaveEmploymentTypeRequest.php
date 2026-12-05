<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;

/** V52: the employment types list is a setting (`settings.manage`). Authorized before validation. */
final class SaveEmploymentTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::SettingsManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $type = $this->route('employmentType');
        $creating = ! $type instanceof EmploymentTypeRecord;
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $ignore = $creating ? null : $type->id;

        return [
            'name_ar' => [...$presence, 'string', 'max:100', Rule::unique('employment_types', 'name_ar')->ignore($ignore)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'requires_end_date' => ['sometimes', 'boolean'],
            /** false cancels the type; true brings it back. */
            'is_active' => ['sometimes', 'boolean'],
            /** New types only: the type whose leave entitlements the new one starts with. */
            'copy_leave_from' => $creating ? ['required', 'string', new KnownEmploymentType] : ['prohibited'],
        ];
    }

    /** @return array{name_ar?: string, name_en?: string|null, requires_end_date?: bool, is_active?: bool} */
    public function typeAttributes(): array
    {
        $attributes = [];

        if ($this->has('name_ar')) {
            $attributes['name_ar'] = $this->string('name_ar')->trim()->toString();
        }

        if ($this->exists('name_en')) {
            $attributes['name_en'] = $this->filled('name_en') ? $this->string('name_en')->trim()->toString() : null;
        }

        foreach (['requires_end_date', 'is_active'] as $flag) {
            if ($this->has($flag)) {
                $attributes[$flag] = $this->boolean($flag);
            }
        }

        return $attributes;
    }

    public function copyLeaveFrom(): ?string
    {
        return $this->filled('copy_leave_from') ? $this->string('copy_leave_from')->toString() : null;
    }
}
