<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Complaints\Actions\ListAccusedOptions;
use Modules\Complaints\Http\Requests\AccusedOptionsRequest;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * @tags Complaints
 */
final class AccusedPickerController extends Controller
{
    /**
     * Who can be complained against.
     *
     * For the complaint form: active employees (name, number, department only) and active departments matching
     * `search` (max 30 each). Employees only.
     *
     * @response array{data: array{employees: list<array{id: string, employee_number: string, name: string, department: array{id: string, name: string}}>, departments: list<array{id: string, name: string}>}}
     */
    public function index(AccusedOptionsRequest $request, ListAccusedOptions $action): JsonResponse
    {
        $options = $action->handle(
            $request->filled('search') ? $request->string('search')->toString() : null,
            $request->user()?->employee_id,
        );

        return response()->json(['data' => [
            'employees' => array_map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'name' => $employee->translatedName(),
                'department' => ['id' => $employee->department->id, 'name' => $employee->department->name],
            ], $options['employees']),
            'departments' => array_map(fn (Department $department): array => [
                'id' => $department->id,
                'name' => $department->name,
            ], $options['departments']),
        ]]);
    }
}
