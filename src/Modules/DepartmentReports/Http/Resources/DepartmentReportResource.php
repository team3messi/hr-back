<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\DepartmentReports\Models\DepartmentReport;

/** @mixin DepartmentReport */
final class DepartmentReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $report = $this->resource;

        return [
            'id' => $report->id,
            'cycle' => $this->whenLoaded('cycle', fn (): array => ['id' => $report->cycle->id, 'year' => $report->cycle->year, 'month' => $report->cycle->month]),
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $report->department->id, 'code' => $report->department->code, 'name' => $report->department->name]),
            /** draft | submitted */
            'status' => $report->status,
            /** Sections: attendance, leave, pending_requests, evaluations, custody, circulars (snapshot at compile). */
            'data' => $report->data,
            'compiled_at' => $report->compiled_at?->toIso8601String(),
            'manager_notes' => $report->manager_notes,
            'submitted_by_user_id' => $report->submitted_by_user_id,
            'submitted_at' => $report->submitted_at?->toIso8601String(),
        ];
    }
}
