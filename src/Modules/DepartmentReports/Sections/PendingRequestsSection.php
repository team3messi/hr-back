<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Models\ApprovalInstance;

/** Requests of the direct staff still pending approval at compile time: count and oldest per request type. */
final class PendingRequestsSection implements ReportSection
{
    public function key(): string
    {
        return 'pending_requests';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        $staffIds = DirectStaff::of($department, $year, $month)->modelKeys();

        $rows = ApprovalInstance::query()
            ->toBase()
            ->whereIn('requester_employee_id', $staffIds)
            ->where('status', InstanceStatus::Pending->value)
            ->groupBy('request_type')
            ->selectRaw('request_type, count(*) as count, min(submitted_at) as oldest_submitted_at')
            ->orderBy('request_type')
            ->get();

        $types = [];

        foreach ($rows as $row) {
            $types[] = [
                'request_type' => is_string($row->request_type) ? $row->request_type : '',
                'count' => is_numeric($row->count) ? (int) $row->count : 0,
                'oldest_submitted_at' => is_string($row->oldest_submitted_at) ? $row->oldest_submitted_at : null,
            ];
        }

        return ['by_type' => $types, 'total' => array_sum(array_column($types, 'count'))];
    }
}
