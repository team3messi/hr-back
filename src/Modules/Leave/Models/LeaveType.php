<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Database\Factories\LeaveTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Documents\Models\DocumentType;
use Modules\Employees\Enums\Gender;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveUnit;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * A leave type and its rules (R1, R2). System types (annual, sick, unpaid, maternity, hourly) have a
 * code; their code, unit and balance mode can never change.
 *
 * @property string $id
 * @property string|null $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property LeaveUnit $unit
 * @property LeaveCounting $counting
 * @property BalanceMode $balance_mode
 * @property bool $allows_half_day
 * @property float|null $carry_over_max
 * @property float|null $max_per_request
 * @property float|null $fixed_per_request
 * @property int|null $min_per_request_minutes
 * @property int|null $max_per_request_minutes
 * @property int|null $step_minutes
 * @property Gender|null $gender
 * @property float|null $attachment_required_over
 * @property string|null $attachment_document_type_id
 * @property bool $attachment_restricted
 * @property int|null $min_notice_working_days
 * @property int|null $late_submission_working_days
 * @property bool $same_day_only
 * @property bool $start_after_today
 * @property bool $is_active
 * @property bool $is_system
 */
#[Fillable([
    'code', 'name_ar', 'name_en', 'unit', 'counting', 'balance_mode', 'allows_half_day', 'carry_over_max',
    'max_per_request', 'fixed_per_request', 'min_per_request_minutes', 'max_per_request_minutes', 'step_minutes',
    'gender', 'attachment_required_over', 'attachment_document_type_id', 'attachment_restricted',
    'min_notice_working_days', 'late_submission_working_days', 'same_day_only', 'start_after_today',
    'is_active', 'is_system',
])]
#[UseFactory(LeaveTypeFactory::class)] final class LeaveType extends Model
{
    use Auditable;

    /** @use HasFactory<LeaveTypeFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** Hourly leave: counted in minutes against a monthly quota. */
    /**
     * D5: the document type approved attachments are copied into, or null. Never a system (coded) type (#14 / L-DOC1):
     * a type saved before that rule simply stops copying.
     */
    public function attachmentCopyTypeId(): ?string
    {
        $id = $this->attachment_document_type_id;

        return $id !== null && DocumentType::query()->whereKey($id)->whereNull('code')->exists() ? $id : null;
    }

    public function isHourly(): bool
    {
        return $this->unit === LeaveUnit::Minutes;
    }

    /** Types whose consumption is limited by a balance (everything except balance_mode none). */
    public function hasBalance(): bool
    {
        return $this->balance_mode !== BalanceMode::None;
    }

    /** @return HasMany<LeaveEntitlementDefault, $this> */
    public function entitlementDefaults(): HasMany
    {
        return $this->hasMany(LeaveEntitlementDefault::class);
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function attachmentDocumentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'attachment_document_type_id');
    }

    protected function casts(): array
    {
        return [
            'unit' => LeaveUnit::class,
            'counting' => LeaveCounting::class,
            'balance_mode' => BalanceMode::class,
            'gender' => Gender::class,
            'allows_half_day' => 'boolean',
            'carry_over_max' => 'float',
            'max_per_request' => 'float',
            'fixed_per_request' => 'float',
            'min_per_request_minutes' => 'integer',
            'max_per_request_minutes' => 'integer',
            'step_minutes' => 'integer',
            'attachment_required_over' => 'float',
            'attachment_restricted' => 'boolean',
            'min_notice_working_days' => 'integer',
            'late_submission_working_days' => 'integer',
            'same_day_only' => 'boolean',
            'start_after_today' => 'boolean',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    /**
     * H-17 / E5 / E8: who may see that an employee's leave is of this type. A restricted (medical) type is shown only
     * to the employee and leave.view_all (HR); everyone else, managers and approvers included, sees "leave".
     */
    public function visibleTo(?User $viewer, string $employeeId): bool
    {
        return ! $this->attachment_restricted
            || ($viewer instanceof User && ($viewer->employee_id === $employeeId || $viewer->can(Permission::LeaveViewAll->value)));
    }

    /**
     * B3-2: the ONE leave-type shape every endpoint shows. A type the viewer may not see (visibleTo() false) is
     * {id: null, code: null, name: "Leave", unit}; never null, never another shape.
     *
     * @return array{id: string|null, code: string|null, name: string, unit: string}
     */
    public function shapeFor(bool $visible): array
    {
        return [
            'id' => $visible ? $this->id : null,
            'code' => $visible ? $this->code : null,
            'name' => $visible ? $this->name : (string) __('leave.generic_type'),
            'unit' => $this->unit->value,
        ];
    }
}
