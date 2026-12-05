<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Add a contract from the all-contracts page: the employee, the type and the contract's photos are all required.
 * Requires `contracts.manage`; never one's own contract (H-04). multipart/form-data.
 */
final class StoreContractWithPhotosRequest extends FormRequest
{
    public const int MAX_PHOTOS = 10;

    /** Max size of one photo, in kilobytes (10 MB). */
    public const int MAX_KB = 10_240;

    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from the rules. */
    public function authorize(): bool
    {
        $user = $this->user();
        $employeeId = $this->input('employee_id');

        if (! $user instanceof User || ! $user->can(Permission::ContractsManage->value)) {
            return false;
        }

        $employee = is_string($employeeId) && Str::isUuid($employeeId) ? Employee::query()->find(OwnRecordGuard::canonical($employeeId)) : null;

        // H-04: never one's own contract. A missing or unknown employee is answered by the rules (422).
        return ! $employee instanceof Employee || OwnRecordGuard::mayActOn($user, $employee, Permission::ContractsManage);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')->withoutTrashed()],
            /** Contract type = employment type (S3). */
            'type' => ['required', 'string', KnownEmploymentType::assignable()],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** Required for fixed_term and trainee; optional (open-ended) for permanent and part_time. */
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'salary' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            /** The contract's photos / scanned pages: 1 to 10, PDF, JPG or PNG, max 10 MB each. */
            'photos' => ['required', 'array', 'min:1', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::MAX_KB],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'photos.required' => __('employees.contract_photos_required'),
            'photos.min' => __('employees.contract_photos_required'),
        ];
    }

    /** @return list<UploadedFile> */
    public function photos(): array
    {
        $files = $this->file('photos');

        return is_array($files) ? array_values($files) : [];
    }
}
