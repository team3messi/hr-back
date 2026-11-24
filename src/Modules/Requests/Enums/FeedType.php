<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Http\Resources\FingerprintCorrectionResource;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Enums\Permission;
use Modules\Leave\Http\Resources\LeaveRequestResource;
use Modules\Leave\Models\LeaveRequest;
use Modules\Memos\Http\Resources\MemoResource;
use Modules\Memos\Models\Memo;
use Modules\Requests\Http\Resources\AdministrativeNeedResource;
use Modules\Requests\Http\Resources\FaultReportResource;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;
use Modules\Store\Http\Resources\ItemRequestResource;
use Modules\Store\Models\ItemRequest;

/** F2 (M-10): the request types of the unified feed (the request-history names; leave and hourly leave together). */
enum FeedType: string
{
    case LeaveRequest = 'leave_request';
    case AdministrativeNeed = 'administrative_need';
    case FingerprintCorrection = 'fingerprint_correction';
    case ItemRequest = 'item_request';
    case Memo = 'memo';
    case FaultReport = 'fault_report';

    public function table(): string
    {
        return match ($this) {
            self::LeaveRequest => 'leave_requests',
            self::AdministrativeNeed => 'administrative_needs',
            self::FingerprintCorrection => 'fingerprint_corrections',
            self::ItemRequest => 'item_requests',
            self::Memo => 'memos',
            self::FaultReport => 'fault_reports',
        };
    }

    /** The column naming the employee the request is about (the reporter for a fault report). */
    public function employeeColumn(): string
    {
        return $this === self::FaultReport ? 'reporter_employee_id' : 'employee_id';
    }

    /** The morph alias of the subject (approval instances); equal to the type name. */
    public function morphAlias(): string
    {
        return $this->value;
    }

    /** Fault reports are handled by status changes, never by approval steps. */
    public function hasApprovals(): bool
    {
        return $this !== self::FaultReport;
    }

    /** The type's own view-all permission (the same one its list and request history use). */
    public function viewAllPermission(): Permission
    {
        return match ($this) {
            self::LeaveRequest => Permission::LeaveViewAll,
            self::AdministrativeNeed => Permission::RequestsViewAll,
            self::FingerprintCorrection => Permission::AttendanceViewAll,
            self::ItemRequest => Permission::StoreViewAll,
            self::Memo => Permission::MemosViewAll,
            self::FaultReport => Permission::FaultReportsManage,
        };
    }

    /** @return class-string<Model> */
    public function model(): string
    {
        return match ($this) {
            self::LeaveRequest => LeaveRequest::class,
            self::AdministrativeNeed => AdministrativeNeed::class,
            self::FingerprintCorrection => FingerprintCorrection::class,
            self::ItemRequest => ItemRequest::class,
            self::Memo => Memo::class,
            self::FaultReport => FaultReport::class,
        };
    }

    /** The type's own API resource: the feed takes its `abilities` from it, so the flags never drift (F3). */
    public function resource(Model $model): JsonResource
    {
        return match ($this) {
            self::LeaveRequest => new LeaveRequestResource($model),
            self::AdministrativeNeed => new AdministrativeNeedResource($model),
            self::FingerprintCorrection => new FingerprintCorrectionResource($model),
            self::ItemRequest => new ItemRequestResource($model),
            self::Memo => new MemoResource($model),
            self::FaultReport => new FaultReportResource($model),
        };
    }

    /** @return list<string> the relations isVisibleTo() and the resource's abilities read */
    public function relations(): array
    {
        return match ($this) {
            // + the resources' summary relations (no N+1 in the feed).
            self::LeaveRequest => ['employee', 'leaveType', 'approvalInstance.steps', 'submittedBy.employee'],
            self::FaultReport => ['reporter'],
            self::ItemRequest, self::Memo => ['employee', 'approvalInstance.steps', 'submittedBy.employee'],
            default => ['employee', 'approvalInstance.steps'],
        };
    }
}
