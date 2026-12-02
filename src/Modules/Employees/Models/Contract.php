<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Modules\Employees\Enums\EmploymentType;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * Employment contract record. Contracts of one employee never overlap (P6).
 * The 30-day expiry alert and the renewal workflow live in the Contracts module.
 *
 * @property string $id
 * @property string $employee_id
 * @property EmploymentType $type
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $file_path
 * @property string|null $file_original_name
 * @property string|null $notes
 * @property string|null $salary F6: IQD, numeric(12,2), as a string decimal
 * @property string|null $created_by_user_id
 */
#[Fillable(['employee_id', 'type', 'starts_on', 'ends_on', 'file_path', 'file_original_name', 'notes', 'salary', 'created_by_user_id'])]
#[UseFactory(ContractFactory::class)]
final class Contract extends Model
{
    use Auditable;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    /** What the summaries of ContractResource need (eager-loaded by every contract list and detail). */
    public const array SUMMARY = ['employee.department', 'createdBy.employee', 'photos'];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return HasMany<ContractPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ContractPhoto::class)->orderBy('position');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'type' => EmploymentType::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'salary' => 'decimal:2',
        ];
    }
}
