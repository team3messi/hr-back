<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Identity\Models\User;
use Modules\Performance\Actions\ListPerformanceFlags;
use Modules\Performance\Services\PerformanceFlags;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Performance
 */
final class PerformanceFlagController
{
    /**
     * Employees with a performance indicator.
     *
     * V46: from the monthly evaluation averages (out of 10): `low` = the latest evaluated month averaged 7 or less;
     * `repeated` = the month right before it did too. `evaluations.view_all` (HR) sees every employee, a department
     * manager the employees of their departments (an employee without either gets an empty list); never yourself.
     * Filter `level` = low | repeated. Repeated first, then the lowest average.
     *
     * @response array{data: list<array{employee: array{id: string, employee_number: string, name: string, department: array{id: string, name: string}}, level: 'low'|'repeated', latest_average: float, months: list<array{year: int, month: int, average: float}>}>, links: array{first: string, last: string, prev: string|null, next: string|null}, meta: array{current_page: int, from: int|null, last_page: int, links: list<array{url: string|null, label: string, active: bool}>, path: string, per_page: int, to: int|null, total: int}}
     */
    public function index(Request $request, ListPerformanceFlags $action): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        $level = $request->query('level');
        $level = is_string($level) && in_array($level, [PerformanceFlags::LOW, PerformanceFlags::REPEATED], true) ? $level : null;
        $perPage = max(1, min(100, (int) $request->query('per_page', 15)));
        $page = max(1, (int) $request->query('page', 1));

        $result = $action->handle($user, $level, $page, $perPage);

        $rows = array_map(fn (array $row): array => [
            'employee' => [
                'id' => $row['employee']->id,
                'employee_number' => $row['employee']->employee_number,
                'name' => $row['employee']->translatedName(),
                'department' => ['id' => $row['employee']->department->id, 'name' => $row['employee']->department->name],
            ],
            'level' => $row['flag']['level'],
            'latest_average' => $row['flag']['latest_average'],
            'months' => $row['flag']['months'],
        ], $result->items());

        // The standard list shape (data, links, meta), like every other list of the API.
        $paginated = (new LengthAwarePaginator($rows, $result->total(), $result->perPage(), $result->currentPage(), ['path' => $request->url()]))->withQueryString();
        $array = $paginated->toArray();

        return response()->json([
            'data' => $rows,
            'links' => ['first' => $array['first_page_url'], 'last' => $array['last_page_url'], 'prev' => $array['prev_page_url'], 'next' => $array['next_page_url']],
            'meta' => ['current_page' => $array['current_page'], 'from' => $array['from'], 'last_page' => $array['last_page'], 'links' => $array['links'], 'path' => $array['path'], 'per_page' => $array['per_page'], 'to' => $array['to'], 'total' => $array['total']],
        ]);
    }
}
