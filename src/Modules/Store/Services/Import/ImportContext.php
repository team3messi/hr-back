<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;

/**
 * The current database as one import sees it, loaded once per validation: items, categories, employees and departments
 * keyed by their exact (ImportText::key) and letter-folded (ImportText::folded) names. The matching scope is every
 * employee record (the storekeeper hands over to anyone in the company); a candidate carries {id, employee_number,
 * name} only.
 */
final class ImportContext
{
    /** @var array<string, list<StoreItem>> */
    private array $itemsByKey = [];

    /** @var array<string, StoreItem> */
    private array $itemsById = [];

    /** @var array<string, string> item id → first stock date (Y-m-d) */
    private array $openedOn = [];

    /** @var array<string, StoreCategory> */
    private array $categoriesByKey = [];

    /** @var array<string, Employee> */
    private array $employees = [];

    /** @var array<string, list<string>> */
    private array $employeesByNumber = [];

    /** @var array<string, list<string>> */
    private array $employeesByKey = [];

    /** @var array<string, list<string>> */
    private array $employeesByFolded = [];

    /** @var array<string, Department> */
    private array $departments = [];

    /** @var array<string, list<string>> */
    private array $departmentsByKey = [];

    /** @var array<string, string> department id → its follow-up person */
    private array $followers = [];

    public readonly CarbonImmutable $today;

    public function __construct(public readonly ?string $importerEmployeeId)
    {
        $this->today = CarbonImmutable::now()->startOfDay();

        $items = StoreItem::query()->with('category')->withCount('units')->withExists('movements')->get();

        foreach ($items as $item) {
            $this->itemsById[$item->id] = $item;

            foreach (array_unique(array_filter([ImportText::key($item->name_ar), ImportText::key($item->name_en)])) as $key) {
                $this->itemsByKey[$key][] = $item;
            }
        }

        $firsts = StockMovement::query()->toBase()
            ->selectRaw('item_id, min(occurred_at) as first_at, min(occurred_on) as first_on')
            ->groupBy('item_id')->get();

        foreach ($firsts as $first) {
            $dates = array_filter([
                is_string($first->first_at) ? CarbonImmutable::parse($first->first_at)->setTimezone(config()->string('app.timezone'))->toDateString() : null,
                is_string($first->first_on) ? substr($first->first_on, 0, 10) : null,
            ]);

            if ($dates !== [] && is_string($first->item_id)) {
                $this->openedOn[$first->item_id] = min($dates);
            }
        }

        foreach (StoreCategory::query()->get() as $category) {
            foreach (array_filter([ImportText::key($category->name_ar), ImportText::key($category->name_en)]) as $key) {
                $this->categoriesByKey[$key] ??= $category;
            }
        }

        $employees = Employee::query()->get(['id', 'employee_number', 'full_name_ar', 'full_name_en', 'department_id', 'status']);

        foreach ($employees as $employee) {
            $this->employees[$employee->id] = $employee;
            $this->employeesByNumber[ImportText::key($employee->employee_number)][] = $employee->id;

            foreach (array_unique(array_filter([ImportText::key($employee->full_name_ar), ImportText::key($employee->full_name_en)])) as $key) {
                $this->employeesByKey[$key][] = $employee->id;
            }

            foreach (array_unique(array_filter([ImportText::folded($employee->full_name_ar), ImportText::folded($employee->full_name_en)])) as $key) {
                $this->employeesByFolded[$key][] = $employee->id;
            }
        }

        foreach (Department::query()->where('is_active', true)->get(['id', 'code', 'name_ar', 'name_en', 'manager_employee_id']) as $department) {
            $this->departments[$department->id] = $department;

            foreach (array_unique(array_filter([ImportText::key($department->name_ar), ImportText::key($department->name_en), ImportText::key($department->code)])) as $key) {
                $this->departmentsByKey[$key][] = $department->id;
            }
        }

        foreach (DepartmentCustodyFollower::query()->get(['department_id', 'employee_id']) as $follower) {
            $this->followers[$follower->department_id] = $follower->employee_id;
        }
    }

    /** @return list<StoreItem> the items with this exact name */
    public function items(string $name): array
    {
        return $this->itemsByKey[ImportText::key($name)] ?? [];
    }

    public function item(string $id): ?StoreItem
    {
        return $this->itemsById[$id] ?? null;
    }

    /** The first day an item had stock (its real opening date). */
    public function openedOn(StoreItem $item): CarbonImmutable
    {
        $first = $this->openedOn[$item->id] ?? null;

        return $first !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $first) ?: $this->today
            : ($item->created_at?->toImmutable()->setTimezone(config()->string('app.timezone'))->startOfDay() ?? $this->today);
    }

    public function category(string $name): ?StoreCategory
    {
        return $this->categoriesByKey[ImportText::key($name)] ?? null;
    }

    public function employee(string $id): ?Employee
    {
        return $this->employees[strtolower($id)] ?? null;
    }

    /** @return list<string> */
    public function employeesByNumber(string $number): array
    {
        return $this->employeesByNumber[ImportText::key($number)] ?? [];
    }

    /** @return list<string> */
    public function employeesByName(string $name): array
    {
        return $this->employeesByKey[ImportText::key($name)] ?? [];
    }

    /** @return list<string> */
    public function employeesByFoldedName(string $name): array
    {
        return $this->employeesByFolded[ImportText::folded($name)] ?? [];
    }

    public function isTerminated(Employee $employee): bool
    {
        return $employee->status !== EmployeeStatus::Active;
    }

    public function department(string $id): ?Department
    {
        return $this->departments[strtolower($id)] ?? null;
    }

    /** @return list<string> active departments by exact Arabic / English name or code */
    public function departmentsByName(string $name): array
    {
        return $this->departmentsByKey[ImportText::key($name)] ?? [];
    }

    /** Who receives department custody: its active follow-up person, else its active manager (as on screen). */
    public function departmentReceiver(Department $department): ?string
    {
        foreach ([$this->followers[$department->id] ?? null, $department->manager_employee_id] as $candidate) {
            $employee = $candidate === null ? null : $this->employee($candidate);

            if ($employee !== null && ! $this->isTerminated($employee)) {
                return $employee->id;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, employee_number: string, name: string}>
     */
    public function candidates(array $ids): array
    {
        $candidates = [];

        foreach (array_values(array_unique($ids)) as $id) {
            $employee = $this->employee($id);

            if ($employee !== null) {
                $candidates[] = ['id' => $employee->id, 'employee_number' => $employee->employee_number, 'name' => $employee->full_name_ar];
            }
        }

        return $candidates;
    }
}
