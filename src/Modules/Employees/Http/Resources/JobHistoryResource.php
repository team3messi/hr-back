<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/**
 * One period of an employee in a department with a job title. The current period has `ended_on: null`.
 *
 * @mixin EmployeeJobHistory
 */
final class JobHistoryResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['changedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $period = $this->resource;

        return [
            'id' => $period->id,
            'department_id' => $period->department_id,
            /** @var array{id: string, code: string, name: string} */
            'department' => $this->whenLoaded('department', fn (): array => [
                'id' => $period->department->id,
                'code' => $period->department->code,
                'name' => $period->department->name,
            ]),
            'job_title_id' => $period->job_title_id,
            /** @var array{id: string, name: string} */
            'job_title' => $this->whenLoaded('jobTitle', fn (): array => [
                'id' => $period->jobTitle->id,
                'name' => $period->jobTitle->name,
            ]),
            /** permanent | fixed_term | part_time | trainee in effect during the period. */
            'employment_type' => $period->employment_type->value,
            'started_on' => $period->started_on->toDateString(),
            'ended_on' => $period->ended_on?->toDateString(),
            'changed_by_user_id' => $period->changed_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'changed_by' => Summaries::user($this->resource->changedBy, self::viewerOf($request)),
        ];
    }
}
