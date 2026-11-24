<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner request "summary objects", FULL tier, security review, 2026-11-24).
 * DECIDED (owner): list / detail resources gain small summary objects next to bare ids, e.g. contracts get
 * employee {id, name, employee_number, department {id, name}} and created_by {id, name}; job_title {id, name}
 * everywhere it appears; similar for user_id / department_id / approver / decided_by / room_id / item_id.
 * Pins:
 *  (S1) a summary holds ONLY display fields. Concretely: contracts' employee is exactly {id, name, employee_number,
 *       department: {id, name} | null} and created_by exactly {id, name}; job_title is exactly {id, name} wherever it
 *       appears (employees, employee detail, job history). Generically (untagged guard), on the endpoints walked below, a
 *       summary object (keys employee, created_by, user, department, approver, decided_by, changed_by, room, item,
 *       job_title, delegate, delegator, requester, submitted_by) never holds a non-display field (salary, email,
 *       phone, national id, address, birth date, bank, roles, permissions, abilities, is_active, status, notes, ...);
 *  (S2) a summary's id equals the bare id next to it (employee.id == employee_id, created_by.id == created_by_user_id,
 *       job_title.id == job_title_id); the name follows Accept-Language;
 *  (S3) a related record the viewer cannot see comes back as null (never its name): concretely the creator of a
 *       contract (an HR user) is null for the employee reading its own contracts (the employee cannot open that
 *       account), and {id, name} for HR;
 *  (S4) N+1 safety: GET contracts costs the same number of queries for 3 and for 30 contracts (± 2).
 * Tagged: fails today (the summaries do not exist yet).
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

const SUM_KEYS = ['employee', 'created_by', 'user', 'department', 'approver', 'decided_by', 'changed_by', 'room', 'item', 'job_title', 'delegate', 'delegator', 'requester', 'submitted_by'];
const SUM_DISPLAY = ['id', 'name', 'name_ar', 'name_en', 'code', 'employee_number', 'department'];
const SUM_FORBIDDEN = '/salary|email|phone|mobile|national|passport|address|birth|iban|bank|role|permission|abilit|is_active|status|note|password|token|fingerprint|termination|hire|contract|leave|balance/i';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->w = CoreWorld::build();
    $this->title = JobTitle::query()->first() ?? JobTitle::factory()->create();
    Employee::query()->whereKey($this->w->employee->employee_id)->update(['job_title_id' => $this->title->id]);
    $employee = Employee::query()->findOrFail($this->w->employee->employee_id);
    if (! $employee->jobHistory()->exists()) {
        $employee->jobHistory()->create(['department_id' => $employee->department_id, 'job_title_id' => $this->title->id, 'employment_type' => $employee->employment_type, 'started_on' => '2026-01-01']);
    }
    $this->contract = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'created_by_user_id' => $this->w->hr->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
});

function sumGet(User $u, string $path, string $locale = 'en'): array
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
    $r = test()->getJson('/api/v1/'.$path, ['Accept-Language' => $locale]);
    expect($r->status())->toBe(200, "setup: GET {$path} answered {$r->status()}");

    return (array) $r->json();
}

/** @return list<array<string, mixed>> the rows of a list / detail response */
function sumRows(array $json): array
{
    $data = $json['data'] ?? [];

    return is_array($data) && array_is_list($data) ? $data : [$data];
}

/**
 * Every summary object in the payload with its path: [path, key, value].
 *
 * @return list<array{0: string, 1: string, 2: mixed}>
 */
function sumWalk(mixed $node, string $path = ''): array
{
    $found = [];
    if (! is_array($node)) {
        return $found;
    }
    foreach ($node as $k => $v) {
        if (is_string($k) && in_array($k, SUM_KEYS, true) && (is_array($v) || $v === null)) {
            $found[] = ["{$path}.{$k}", $k, $v];
        }
        if (is_array($v)) {
            $found = [...$found, ...sumWalk($v, "{$path}.{$k}")];
        }
    }

    return $found;
}

/** Problems with summary objects in the payload (S1). */
function sumProblems(array $json): array
{
    $problems = [];
    foreach (sumWalk($json) as [$path, $key, $value]) {
        if ($value === null || array_is_list($value)) {
            continue;
        }
        if ($key === 'job_title') {
            $keys = array_keys($value);
            sort($keys);
            if ($keys !== ['id', 'name']) {
                $problems[] = "{$path} is not exactly {id, name}: ".implode(',', $keys);
            }

            continue;
        }
        foreach ($value as $field => $inner) {
            if (! in_array($field, SUM_DISPLAY, true) || preg_match(SUM_FORBIDDEN, (string) $field)) {
                $problems[] = "{$path}.{$field} is not a display field";
            }
            if ($field === 'department' && is_array($inner)) {
                foreach (array_keys($inner) as $d) {
                    if (! in_array($d, ['id', 'name', 'name_ar', 'name_en', 'code'], true)) {
                        $problems[] = "{$path}.department.{$d} is not a display field";
                    }
                }
            }
        }
    }

    return $problems;
}

describe('S1/S2: contracts carry exact employee and created_by summaries', function () {
    it('GET contracts and GET employees/{id}/contracts (HR): employee {id,name,employee_number,department{id,name}}, created_by {id,name}', function (string $path) {
        $path = str_replace('{employee}', (string) $this->w->employee->employee_id, $path);
        $json = sumGet($this->w->hr, $path);
        $row = collect(sumRows($json))->firstWhere('id', $this->contract->id);
        expect($row)->not->toBeNull("setup: the contract is not in {$path}");
        $employee = $row['employee'] ?? null;
        expect(is_array($employee))->toBeTrue("S1 {$path}: no employee summary");
        $keys = array_keys($employee);
        sort($keys);
        $e = Employee::query()->with('department')->findOrFail($this->w->employee->employee_id);
        expect($keys)->toBe(['department', 'employee_number', 'id', 'name'], "S1 {$path}: employee summary keys")
            ->and($employee['id'])->toBe($row['employee_id'] ?? $e->id, 'S2: employee.id is not employee_id')
            ->and($employee['employee_number'])->toBe($e->employee_number)
            ->and($employee['name'])->toBe($e->full_name_en ?? $e->full_name_ar, 'S2: the employee name is not localized (en)')
            ->and(array_keys((array) $employee['department']))->toBe(['id', 'name'], "S1 {$path}: department summary keys")
            ->and($employee['department']['id'])->toBe($e->department_id);
        $creator = $row['created_by'] ?? null;
        expect(is_array($creator) ? array_keys($creator) : $creator)->toBe(['id', 'name'], "S1 {$path}: created_by summary")
            ->and($creator['id'])->toBe($this->w->hr->id, 'S2: created_by.id is not created_by_user_id');
        expect(sumProblems($json))->toBe([]);
        $ar = collect(sumRows(sumGet($this->w->hr, $path, 'ar')))->firstWhere('id', $this->contract->id);
        expect($ar['employee']['name'] ?? null)->toBe($e->full_name_ar, 'S2: the employee name is not localized (ar)');
    })->with(['contracts', 'employees/{employee}/contracts']);
});

describe('S1: job_title is exactly {id, name} wherever it appears', function () {
    it('on employees, employee detail and job history', function (string $path) {
        $path = str_replace('{employee}', (string) $this->w->employee->employee_id, $path);
        $json = sumGet($this->w->hr, $path);
        $titles = collect(sumWalk($json))->filter(fn (array $f): bool => $f[1] === 'job_title' && is_array($f[2]))->values();
        expect($titles->count())->toBeGreaterThan(0, "S1 {$path}: no job_title summary at all");
        expect(sumProblems($json))->toBe([], "S1 {$path}");
        foreach (sumRows($json) as $row) {
            if (isset($row['job_title_id'], $row['job_title']) && is_array($row['job_title'])) {
                expect($row['job_title']['id'])->toBe($row['job_title_id'], 'S2: job_title.id is not job_title_id');
            }
        }
    })->with(['employees', 'employees/{employee}', 'employees/{employee}/job-history']);
});

describe('S1: no summary object carries a non-display field (generic walk)', function () {
    it('holds on list / detail endpoints for HR, a manager and the employee', function (string $who, string $path) {
        $viewer = match ($who) {
            'hr' => $this->w->hr,
            'it manager' => $this->w->itManager,
            'employee' => $this->w->employee,
        };
        $path = str_replace('{employee}', (string) $this->w->employee->employee_id, $path);
        app('auth')->forgetGuards();
        Sanctum::actingAs($viewer->fresh());
        $r = $this->getJson('/api/v1/'.$path);
        if ($r->status() !== 200) {
            expect($r->status())->toBeIn([403, 404]);

            return;
        }
        expect(sumProblems((array) $r->json()))->toBe([], "S1 {$who} {$path}");
    })->with(['hr', 'it manager', 'employee'])->with([
        'employees', 'employees/{employee}', 'employees/{employee}/contracts', 'employees/{employee}/job-history', 'contracts',
        'leave-requests', 'item-requests', 'administrative-needs', 'memos', 'approvals/inbox', 'delegations', 'requests/feed?scope=mine',
    ]); // guard: holds today, keeps holding as summaries are added
});

describe('S3: a related record the viewer cannot see is null', function () {
    it('the contract creator: null for the employee (cannot open the account), {id, name} for HR', function () {
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->w->employee->fresh());
        expect($this->getJson("/api/v1/users/{$this->w->hr->id}")->status())->toBeIn([403, 404], 'setup: the employee can open the HR account');
        $own = collect(sumRows(sumGet($this->w->employee, "employees/{$this->w->employee->employee_id}/contracts")))->firstWhere('id', $this->contract->id);
        expect($own)->not->toBeNull('setup: the employee does not see its own contract')
            ->and(array_key_exists('created_by', $own))->toBeTrue('S3: created_by is missing (it must be present and null)')
            ->and($own['created_by'])->toBeNull('S3: the employee sees the creator\'s name')
            ->and(str_contains(json_encode($own, JSON_UNESCAPED_UNICODE), (string) $this->w->hr->name))->toBeFalse('S3: the creator\'s name leaks elsewhere in the row');
        $hr = collect(sumRows(sumGet($this->w->hr, "employees/{$this->w->employee->employee_id}/contracts")))->firstWhere('id', $this->contract->id);
        expect($hr['created_by']['name'] ?? null)->not->toBeNull('S3: HR does not see the creator');
    });
});

describe('S4: no N+1 on the contracts list', function () {
    it('GET contracts costs the same number of queries for 3 and 30 contracts', function () {
        $count = function (): int {
            app('auth')->forgetGuards();
            Sanctum::actingAs($this->w->hr->fresh());
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/contracts?per_page=100')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        foreach ([2] as $_) {
            Contract::factory()->count(2)->create(['created_by_user_id' => $this->w->admin->id]);
        }
        $small = $count();
        foreach (range(1, 27) as $_) {
            $e = CoreWorld::user($this->w->ops);
            Contract::factory()->create(['employee_id' => $e->employee_id, 'created_by_user_id' => CoreWorld::user($this->w->hrd, ['hr'])->id]);
        }
        $large = $count();
        expect($large - $small)->toBeLessThanOrEqual(2, "S4: {$small} queries for 3 contracts, {$large} for 30 (N+1)");
    });
});
