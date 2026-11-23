<?php

declare(strict_types=1);

namespace Modules\Correspondence\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Employees\Models\Employee;

/**
 * C4: a person a letter concerns; for a CONFIDENTIAL letter they never see it, whatever their role.
 *
 * @property string $id
 * @property string $correspondence_id
 * @property string $employee_id
 * @property-read Employee $employee
 */
#[Fillable(['correspondence_id', 'employee_id'])]
final class CorrespondenceConcern extends Model
{
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }
}
