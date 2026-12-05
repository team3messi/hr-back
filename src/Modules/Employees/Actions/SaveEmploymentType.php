<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Leave\Models\LeaveEntitlementDefault;

/**
 * V52: adds or edits a type of the list. A new type starts with the leave entitlements of the type named in
 * `copy_leave_from`, so its employees are not left without leave. The last active type cannot be cancelled.
 */
final class SaveEmploymentType
{
    /** @param  array{name_ar?: string, name_en?: string|null, requires_end_date?: bool, is_active?: bool}  $attributes */
    public function handle(?EmploymentTypeRecord $type, array $attributes, ?string $copyLeaveFrom = null): EmploymentTypeRecord
    {
        return DB::transaction(function () use ($type, $attributes, $copyLeaveFrom): EmploymentTypeRecord {
            if ($type instanceof EmploymentTypeRecord) {
                if (($attributes['is_active'] ?? true) === false && $type->is_active && $this->isLastActive($type)) {
                    throw ValidationException::withMessages(['is_active' => __('employees.employment_type_last_active')]);
                }

                $type->fill($attributes)->save();

                return $type;
            }

            $type = EmploymentTypeRecord::query()->create([
                'requires_end_date' => false,
                'is_active' => true,
                ...$attributes,
                'code' => 'type_'.Str::lower(Str::random(10)),
                'position' => (int) EmploymentTypeRecord::query()->max('position') + 1,
            ]);

            if ($copyLeaveFrom !== null) {
                foreach (LeaveEntitlementDefault::query()->where('employment_type', $copyLeaveFrom)->get() as $default) {
                    $copy = $default->replicate();
                    $copy->setAttribute('employment_type', $type->code);
                    $copy->save();
                }
            }

            return $type;
        });
    }

    public function isLastActive(EmploymentTypeRecord $type): bool
    {
        return ! EmploymentTypeRecord::query()->where('is_active', true)->whereKeyNot($type->id)->lockForUpdate()->exists();
    }
}
