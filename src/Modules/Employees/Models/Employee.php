<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Custody\Models\Room;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Support\FingerprintId;

/**
 * HR record of an employee.
 *
 * @property string $id
 * @property string $employee_number
 * @property string|null $room_id R8: the employee's room (optional; HR sets it)
 * @property-read Room|null $room
 * @property string|null $fingerprint_id
 * @property string $full_name_ar
 * @property string|null $full_name_en
 * @property Gender $gender
 * @property Carbon|null $date_of_birth
 * @property string|null $national_id_number
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string|null $photo_path
 * @property string $department_id
 * @property string $job_title_id
 * @property Carbon $hire_date
 * @property EmploymentType $employment_type
 * @property EmployeeStatus $status
 * @property Carbon|null $terminated_at
 * @property string|null $termination_reason
 * @property-read Department $department
 * @property-read JobTitle $jobTitle
 * @property-read User|null $user
 */
#[Fillable([
    'employee_number', 'fingerprint_id', 'full_name_ar', 'full_name_en', 'gender', 'date_of_birth',
    'national_id_number', 'phone', 'email', 'address', 'photo_path', 'department_id', 'job_title_id',
    'hire_date', 'employment_type', 'status', 'terminated_at', 'termination_reason', 'room_id',
])]
#[UseFactory(EmployeeFactory::class)]
final class Employee extends Model
{
    use Auditable;

    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    /**
     * Financial attributes: shown only to the employee themself and to users with `employees.view_financial` (HR);
     * for every other viewer the keys are ABSENT. F6: `current_salary` = the salary of the active contract.
     *
     * @var list<string>
     */
    public const array FINANCIAL_ATTRIBUTES = ['current_salary'];

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<JobTitle, $this> */
    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    /** @return HasOne<User, $this> */
    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    /**
     * Departments this employee manages directly (manager rights extend to their subtrees).
     *
     * @return HasMany<Department, $this>
     */
    public function managedDepartments(): HasMany
    {
        return $this->hasMany(Department::class, 'manager_employee_id');
    }

    /** @return HasMany<EmployeeJobHistory, $this> */
    public function jobHistory(): HasMany
    {
        return $this->hasMany(EmployeeJobHistory::class)->orderByDesc('started_on');
    }

    /** @return HasMany<Contract, $this> */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class)->orderByDesc('starts_on');
    }

    /**
     * F6: the contract in force today (started, not ended, not deleted); the latest start wins.
     *
     * @return HasOne<Contract, $this>
     */
    public function activeContract(): HasOne
    {
        $today = now()->toDateString();

        // Contracts of one employee never overlap (P6); the ordering is only a tie-breaker.
        return $this->hasOne(Contract::class)
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (Builder $inner) => $inner->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->orderByDesc('starts_on');
    }

    /** @return HasMany<EmployeeDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /**
     * IDs of every department in which this employee has department-manager rights
     * (the departments they manage and all their descendants).
     *
     * @return list<string>
     */
    public function managedDepartmentSubtreeIds(): array
    {
        /** @var list<string> $roots */
        $roots = $this->managedDepartments()->pluck('id')->all();

        return Department::subtreeIdsOf($roots);
    }

    /** True if this employee has department-manager rights over $other (never over themselves). */
    public function isManagerOf(self $other): bool
    {
        if ($other->id === $this->id) {
            return false;
        }

        return in_array($other->department_id, $this->managedDepartmentSubtreeIds(), true);
    }

    /** Full name in the current locale (English when requested and filled, otherwise Arabic). */
    public function translatedName(): string
    {
        if (app()->getLocale() === 'en' && is_string($this->full_name_en) && $this->full_name_en !== '') {
            return $this->full_name_en;
        }

        return $this->full_name_ar;
    }

    /** The current (open) job-history period, if any. */
    public function currentJobHistory(): ?EmployeeJobHistory
    {
        return $this->hasMany(EmployeeJobHistory::class)
            ->whereNull('ended_on')
            ->orderByDesc('started_on')
            ->first();
    }

    public function isActive(): bool
    {
        return $this->status === EmployeeStatus::Active;
    }

    /**
     * G-24: emails are stored trimmed and lower-cased (logins compare them case-insensitively; a case variant is the
     * same address).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : Str::lower(trim($value)));
    }

    /**
     * Fingerprint IDs are normalized on EVERY write (requests, seeders, scripts, imports), so device punches always
     * match (owner decision 2026-11-20: leading zeros and Arabic/Persian digits ignored).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function fingerprintId(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => FingerprintId::normalizeNullable($value));
    }

    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'date_of_birth' => 'date',
            'hire_date' => 'date',
            'employment_type' => EmploymentType::class,
            'status' => EmployeeStatus::class,
            'terminated_at' => 'date',
        ];
    }
}
