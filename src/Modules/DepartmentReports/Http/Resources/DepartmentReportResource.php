<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin DepartmentReport */
final class DepartmentReportResource extends JsonResource
{
    /**
     * One report is answered UNWRAPPED ({id, status, data: sections, …}): its own `data` key already stops Laravel's
     * `data` wrapper. Declared here so the OpenAPI document says so too; the output is unchanged. Lists stay wrapped
     * (the collection's own wrapper). The owner may still choose a wrapped shape (breaking for the frontend).
     *
     * @var string|null
     */
    public static $wrap = null;

    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['submittedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $report = $this->resource;

        return [
            'id' => $report->id,
            'cycle' => $this->whenLoaded('cycle', fn (): array => ['id' => $report->cycle->id, 'year' => $report->cycle->year, 'month' => $report->cycle->month]),
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $report->department->id, 'code' => $report->department->code, 'name' => $report->department->name]),
            /** draft | submitted */
            'status' => $report->status,
            /**
             * F3: what the viewer may do now. Only the department's CURRENT manager works on a draft (notes, refresh,
             * submit); a parent manager or HR only reads.
             *
             * @var array{work: bool}
             */
            'abilities' => ['work' => $request->user() instanceof User && $request->user()->can('update', $report) && $report->status === 'draft'],
            /**
             * Sections: attendance, leave, pending_requests, evaluations, custody, circulars (snapshot at compile; `order`
             * lists them in report order). Restricted leave types appear as one plain "leave" entry (leave_type_id null).
             *
             * @var array{year: int, month: int, department_id: string, order: list<string>, sections: array{attendance?: array{employees: list<array{employee: array{id: string, employee_number: string|null, name_ar: string|null, name_en: string|null}, present_days: int, unexcused_absent_days: int, incomplete_days: int, on_leave_days: int, late_minutes: int, early_leave_minutes: int, overtime_minutes: int, worked_minutes: int}>, totals: array{present_days: int, unexcused_absent_days: int, incomplete_days: int, on_leave_days: int, late_minutes: int, early_leave_minutes: int, overtime_minutes: int, worked_minutes: int}}, leave?: array{employees: list<array{employee: array{id: string, employee_number: string|null, name_ar: string|null, name_en: string|null}, by_type: list<array{leave_type_id: string|null, amount: float}>}>, totals: list<array{leave_type_id: string|null, code: string|null, name_ar: string, name_en: string|null, unit: string, amount: float}>}, pending_requests?: array{by_type: list<array{request_type: string, count: int, oldest_submitted_at: string|null}>, total: int}, evaluations?: array{total: int, submitted: int, excluded: int, remaining: int}, custody?: array{open_records: int, items: list<array{item_id: string, name_ar: string, name_en: string|null, records: int}>, last_count: array{id: string, due_on: string, status: string, submitted_at: string|null, reviewed_at: string|null}|null}, circulars?: array{available: bool, circulars?: int, sent?: int, acknowledged?: int, pending?: int}}}|null
             */
            'data' => $report->data,
            'compiled_at' => $report->compiled_at?->toIso8601String(),
            'manager_notes' => $report->manager_notes,
            'submitted_by_user_id' => $report->submitted_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'submitted_by' => Summaries::user($this->resource->submittedBy, self::viewerOf($request)),
            'submitted_at' => $report->submitted_at?->toIso8601String(),
        ];
    }
}
