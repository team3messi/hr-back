<?php

declare(strict_types=1);

namespace Modules\Clearance\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Events\ClearanceOpened;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * The one way clearance items are written (Phase 11 §3). Every write locks the clearance row, so the certificate
 * (which takes the same lock) never sees a half-written checklist (race invariant).
 *
 * Cross-module contract (Q-CL2): a module that cancels a terminated employee's own pending request calls
 * recordDone() after the cancel; safe before the clearance exists (it is opened then), idempotent per subject,
 * a no-op when the employee is not terminated.
 */
final readonly class ClearanceItems
{
    /** Q-CL2: a request of the terminated employee was cancelled at the end of service → a DONE item. */
    public function recordDone(string $employeeId, ClearanceItemKind $kind, Model $subject): void
    {
        DB::transaction(function () use ($employeeId, $kind, $subject): void {
            $clearance = $this->openLocked($employeeId);

            if ($clearance === null || $this->find($clearance, $subject) !== null) {
                return;
            }

            ClearanceItem::query()->create([
                'clearance_id' => $clearance->id,
                'kind' => $kind,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => (string) $subject->getKey(),
                'status' => ClearanceItemStatus::Done,
                'resolved_at' => now(),
                'note' => __('clearance.end_of_service'),
            ]);
        });
    }

    /**
     * Opens the clearance of the employee's current termination (once) with a pending item per open personal custody,
     * custody follow-up role and draft evaluation they must fill.
     * Null when the employee is not terminated.
     */
    public function open(string $employeeId): ?Clearance
    {
        return DB::transaction(fn (): ?Clearance => $this->openLocked($employeeId));
    }

    /** A personal custody opened for a terminated employee with a clearance (found later, Q-CL3) → a pending item; reopens. */
    public function custodyOpened(CustodyRecord $record): void
    {
        if ($record->holder_type !== HolderType::Employee || $record->holder_employee_id === null || $record->status !== CustodyStatus::Open) {
            return;
        }

        DB::transaction(function () use ($record): void {
            $clearance = $this->currentLocked((string) $record->holder_employee_id);

            if ($clearance !== null && $this->find($clearance, $record) === null) {
                $this->addPending($clearance, ClearanceItemKind::CustodyRecord, $record, null, null);
            }
        });
    }

    /** The custody flows closed a record: return / transfer → done, write-off → written off (C3). */
    public function custodyClosed(CustodyRecord $record, ?string $userId): void
    {
        $status = match ($record->status) {
            CustodyStatus::Returned, CustodyStatus::Transferred => ClearanceItemStatus::Done,
            CustodyStatus::WrittenOff => ClearanceItemStatus::WrittenOff,
            CustodyStatus::Open => null,
        };

        if ($status === null) {
            return;
        }

        $items = ClearanceItem::query()->where('kind', ClearanceItemKind::CustodyRecord)
            ->where('subject_type', $record->getMorphClass())->where('subject_id', $record->id)
            ->where('status', ClearanceItemStatus::Pending)->get();

        foreach ($items as $item) {
            DB::transaction(function () use ($item, $status, $userId): void {
                Clearance::query()->whereKey($item->clearance_id)->lockForUpdate()->first();
                $item->refresh();

                if ($item->status === ClearanceItemStatus::Pending) {
                    $item->forceFill(['status' => $status, 'resolved_by_user_id' => $userId, 'resolved_at' => now()])->save();
                }
            });
        }
    }

    /**
     * The subject of a custody-follower / evaluator item no longer involves the former employee (another follower was
     * appointed, the evaluation was reassigned or left the draft state) → its pending items are done.
     */
    public function released(Model $subject, ?string $userId): void
    {
        $items = ClearanceItem::query()->whereIn('kind', [ClearanceItemKind::CustodyFollower, ClearanceItemKind::EvaluationAsEvaluator])
            ->where('subject_type', $subject->getMorphClass())->where('subject_id', (string) $subject->getKey())
            ->where('status', ClearanceItemStatus::Pending)->get();

        foreach ($items as $item) {
            DB::transaction(function () use ($item, $userId): void {
                Clearance::query()->whereKey($item->clearance_id)->lockForUpdate()->first();
                $item->refresh();

                if ($item->status === ClearanceItemStatus::Pending) {
                    $item->forceFill(['status' => ClearanceItemStatus::Done, 'resolved_by_user_id' => $userId, 'resolved_at' => now()])->save();
                }
            });
        }
    }

    /** Adds a pending item to a LOCKED clearance; a complete clearance becomes reopened (Q-CL3). */
    public function addPending(Clearance $clearance, ClearanceItemKind $kind, ?Model $subject, ?string $title, ?string $note): ClearanceItem
    {
        $item = ClearanceItem::query()->create([
            'clearance_id' => $clearance->id,
            'kind' => $kind,
            'title' => $title,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject === null ? null : (string) $subject->getKey(),
            'status' => ClearanceItemStatus::Pending,
            'note' => $note,
        ]);

        if ($clearance->status === ClearanceStatus::Complete) {
            $clearance->forceFill(['status' => ClearanceStatus::Reopened, 'completed_at' => null, 'completed_by_user_id' => null])->save();
        }

        return $item;
    }

    /** The clearance row, locked (callers are inside a transaction). */
    public function lock(Clearance $clearance): Clearance
    {
        return Clearance::query()->whereKey($clearance->id)->lockForUpdate()->firstOrFail();
    }

    /** Marks an item resolved by hand (callers hold the clearance lock). */
    public function resolve(ClearanceItem $item, ClearanceItemStatus $status, ?string $note, User $actor): void
    {
        $item->forceFill(['status' => $status, 'note' => $note, 'resolved_by_user_id' => $actor->id, 'resolved_at' => now()])->save();
    }

    private function openLocked(string $employeeId): ?Clearance
    {
        $employee = Employee::query()->withTrashed()->find($employeeId);

        if (! $employee instanceof Employee || $employee->status !== EmployeeStatus::Terminated || $employee->terminated_at === null) {
            return null;
        }

        $day = $employee->terminated_at->toDateString();
        $now = now();
        $created = DB::table('clearances')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'employee_id' => $employeeId, 'terminated_at' => $day, 'status' => ClearanceStatus::Open->value,
            'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]) === 1;

        $clearance = Clearance::query()->where('employee_id', $employeeId)->whereDate('terminated_at', $day)->lockForUpdate()->firstOrFail();

        if ($created) {
            CustodyRecord::query()->where('holder_type', HolderType::Employee)->where('holder_employee_id', $employeeId)
                ->where('status', CustodyStatus::Open)->orderBy('opened_at')->orderBy('id')->get()
                ->each(fn (CustodyRecord $record) => $this->addPending($clearance, ClearanceItemKind::CustodyRecord, $record, null, null));

            // Not managers (P4 blocks them): the custody follow-up role of a department, and draft evaluations
            // reassigned to them (H-08). Closed when someone else is appointed / the evaluation is reassigned.
            DepartmentCustodyFollower::query()->where('employee_id', $employeeId)->orderBy('id')->get()
                ->each(fn (DepartmentCustodyFollower $follower) => $this->addPending($clearance, ClearanceItemKind::CustodyFollower, $follower, null, null));
            EmployeeEvaluation::query()->where('evaluator_employee_id', $employeeId)->where('status', EvaluationStatus::Draft)
                ->orderBy('id')->get()
                ->each(fn (EmployeeEvaluation $evaluation) => $this->addPending($clearance, ClearanceItemKind::EvaluationAsEvaluator, $evaluation, null, null));

            $id = $clearance->id;
            DB::afterCommit(fn () => Event::dispatch(new ClearanceOpened($id)));
        }

        return $clearance;
    }

    /** The existing clearance of the employee's current termination, locked; null when none (never opens one). */
    private function currentLocked(string $employeeId): ?Clearance
    {
        $employee = Employee::query()->withTrashed()->find($employeeId);

        if (! $employee instanceof Employee || $employee->status !== EmployeeStatus::Terminated || $employee->terminated_at === null) {
            return null;
        }

        return Clearance::query()->where('employee_id', $employeeId)->whereDate('terminated_at', $employee->terminated_at->toDateString())
            ->lockForUpdate()->first();
    }

    private function find(Clearance $clearance, Model $subject): ?ClearanceItem
    {
        return ClearanceItem::query()->where('clearance_id', $clearance->id)
            ->where('subject_type', $subject->getMorphClass())->where('subject_id', (string) $subject->getKey())->first();
    }
}
