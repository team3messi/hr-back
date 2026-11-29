<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Circulars\Contracts\AcknowledgmentStats;
use Modules\Circulars\Contracts\DepartmentAcknowledgments;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\DepartmentReports\Sections\CircularsSection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Performance\Models\PerformanceCycle;

require_once __DIR__.'/DepartmentReportsHelpers.php';

beforeEach(function () {
    Event::fake([MonthEndAlertDue::class]);
    $this->s = drSetup();

    // A sub-department with its own manager: the parent manager sees its report (M7).
    $this->sub = Department::factory()->create(['parent_id' => $this->s['department']->id]);
    $this->subManager = Employee::factory()->inDepartment($this->sub)->create(['hire_date' => '2020-01-01']);
    makeDepartmentManager($this->subManager, $this->sub);
    $this->subManagerUser = userWithRoles(employee: $this->subManager);
    Employee::factory()->inDepartment($this->sub)->create(['hire_date' => '2020-01-01']);

    $this->travelTo('2026-12-01 00:30:00');
    $this->cycle = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $this->report = DepartmentReport::query()->where('department_id', $this->s['department']->id)->sole();
    $this->subReport = DepartmentReport::query()->where('department_id', $this->sub->id)->sole();
});

it('lists reports by visibility: view_all, a manager\'s subtree, nothing for staff', function () {
    $this->actingAs($this->s['hr'])->getJson('/api/v1/department-reports')->assertOk()->assertJsonCount(2, 'data');
    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/department-reports')->assertOk()->assertJsonCount(2, 'data');
    $this->actingAs($this->subManagerUser)->getJson('/api/v1/department-reports')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->subReport->id);
    $this->actingAs($this->s['user'])->getJson('/api/v1/department-reports')->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->s['hr'])->getJson('/api/v1/department-reports?department_id='.$this->sub->id)->assertJsonCount(1, 'data');
});

it('shows a report to view_all and managers above it, never to staff or a sub-manager for the parent', function () {
    $this->actingAs($this->s['admin'])->getJson("/api/v1/department-reports/{$this->report->id}")->assertOk()->assertJsonPath('status', 'draft');
    $this->actingAs($this->s['managerUser'])->getJson("/api/v1/department-reports/{$this->subReport->id}")->assertOk();
    $this->actingAs($this->subManagerUser)->getJson("/api/v1/department-reports/{$this->report->id}")->assertForbidden();
    $this->actingAs($this->s['user'])->getJson("/api/v1/department-reports/{$this->report->id}")->assertForbidden();
});

it('tells each viewer whether they may work on a report: only its own manager, only while it is a draft', function () {
    $url = "/api/v1/department-reports/{$this->report->id}";
    $subUrl = "/api/v1/department-reports/{$this->subReport->id}";

    $this->actingAs($this->s['managerUser'])->getJson($url)->assertJsonPath('abilities.work', true);
    $this->actingAs($this->s['managerUser'])->getJson($subUrl)->assertOk()->assertJsonPath('abilities.work', false);
    $this->actingAs($this->s['hr'])->getJson($url)->assertJsonPath('abilities.work', false);
    $this->actingAs($this->subManagerUser)->getJson($subUrl)->assertJsonPath('abilities.work', true);

    $this->actingAs($this->s['managerUser'])->postJson("$url/submit")->assertOk();
    $this->actingAs($this->s['managerUser'])->getJson($url)->assertJsonPath('abilities.work', false);
});

it('lets only the department\'s own manager save notes, refresh and submit; a submitted report is frozen', function () {
    $url = "/api/v1/department-reports/{$this->report->id}";

    // The parent manager sees the sub-report but cannot work on it; HR neither.
    $this->actingAs($this->s['managerUser'])->patchJson("/api/v1/department-reports/{$this->subReport->id}", ['manager_notes' => 'x'])->assertForbidden();
    $this->actingAs($this->s['hr'])->postJson("$url/submit")->assertForbidden();

    $this->actingAs($this->s['managerUser'])->patchJson($url, ['manager_notes' => 'Quiet month'])->assertOk()->assertJsonPath('manager_notes', 'Quiet month');

    $this->travelTo('2026-12-02 08:00:00');
    $this->actingAs($this->s['managerUser'])->postJson("$url/refresh")->assertOk()->assertJsonPath('compiled_at', '2026-12-02T08:00:00+03:00');

    $this->actingAs($this->s['managerUser'])->postJson("$url/submit")->assertOk()
        ->assertJsonPath('status', 'submitted')->assertJsonPath('manager_notes', 'Quiet month');

    $this->actingAs($this->s['managerUser'])->postJson("$url/refresh")->assertUnprocessable()->assertJsonValidationErrors('report');
    $this->actingAs($this->s['managerUser'])->patchJson($url, ['manager_notes' => 'late edit'])->assertUnprocessable();
    $this->actingAs($this->s['managerUser'])->postJson("$url/submit")->assertUnprocessable();

    expect($this->report->refresh()->manager_notes)->toBe('Quiet month');
});

it('shows cycles and per-department status to performance.monitor (the Deputy CEO) only', function () {
    $deputy = userWithRoles([Role::DeputyCeo]);
    $this->actingAs($deputy)->getJson('/api/v1/performance/cycles')->assertOk()
        ->assertJsonPath('data.0.year', 2026)->assertJsonPath('data.0.month', 11)->assertJsonPath('data.0.deadline_on', '2026-12-03');

    // H-10: HR no longer holds performance.monitor.
    $this->actingAs($this->s['hr'])->getJson('/api/v1/performance/cycles')->assertForbidden();

    $this->actingAs($deputy)->getJson("/api/v1/performance/cycles/{$this->cycle->id}")->assertOk()
        ->assertJsonCount(2, 'departments')
        ->assertJsonPath('departments.0.is_late', false)
        ->assertJsonPath('departments.0.completed_at', null);

    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/performance/cycles')->assertForbidden();
    $this->actingAs($this->s['user'])->getJson("/api/v1/performance/cycles/{$this->cycle->id}")->assertForbidden();
});

it('reads circular acknowledgments when Circulars provides them, and says unavailable otherwise', function () {
    app()->instance(AcknowledgmentStats::class, new class implements AcknowledgmentStats
    {
        public function forDepartment(Department $department, int $year, int $month): DepartmentAcknowledgments
        {
            return new DepartmentAcknowledgments($department->id, $year, $month, 2, 6, 4, 2);
        }
    });

    $section = app(CircularsSection::class);
    expect($section->compile($this->s['department'], 2026, 11, $this->cycle->id))
        ->toBe(['available' => true, 'circulars' => 2, 'sent' => 6, 'acknowledged' => 4, 'pending' => 2]);

    app()->offsetUnset(AcknowledgmentStats::class);
    expect($section->compile($this->s['department'], 2026, 11, $this->cycle->id))->toBe(['available' => false]);
});

it('creates no department cycle for a department whose manager is inactive or absent', function () {
    $empty = Department::factory()->create();
    $this->travelTo('2027-01-01 00:30:00');
    $cycle = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());

    expect($cycle)->toBeInstanceOf(PerformanceCycle::class)
        ->and(DepartmentReport::query()->where('cycle_id', $cycle?->id)->where('department_id', $empty->id)->exists())->toBeFalse();
});
