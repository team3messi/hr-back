<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). G-47 CANONICAL UUIDs (owner rule, systemic). Re-verification found the same bug in
 * G-07, G-10, G-11 and P-A01: self-checks compared the actor's id with the RAW request string, while the uuid rule,
 * Rule::exists and PostgreSQL accept an UPPER-CASE uuid; strtoupper(own id) passed validation, missed the check and
 * still landed on the actor's own record. Owner fix: normalize every UUID to lower-case at the BOUNDARY (route binding +
 * request validation), once; "never yourself" / "is a party" checks compare loaded models or normalized keys.
 *
 * This sweep sends the actor's OWN id (or own record id) in UPPER-CASE to every self / party check we know of across
 * approvals (delegations), complaints, warnings, thank-you letters, terminations, evaluations, custody, store,
 * organization, attendance, calendar and identity, and asserts the SAME refusal as the lower-case form. Each request
 * runs inside its own savepoint, rolled back afterwards, so the two forms see the same state.
 * A case whose lower-case form is not a refusal is reported (it has no self-check to bypass) and does not count.
 * Tagged: FAILS on the current tree while any upper-case form gets a different outcome.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Models\User;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Store\Models\StoreItem;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';
require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

it('G-47: an upper-case form of one\'s own id never changes the outcome of a self / party check', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $keeper = CoreWorld::user($w->ops, ['storekeeper']);
    $paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($paper, '10');
    $custody = w3Custody($w->opsWorker->employee, '2');
    $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
    AttendancePunch::factory()->create(['employee_id' => null, 'fingerprint_id' => '7777', 'source' => 'import']);
    $form = EmployeeEvaluation::factory()->create(['employee_id' => $w->employee->employee_id, 'department_id' => $w->it->id]);

    $self = fn (User $u): string => (string) $u->employee_id;

    /** @var array<string, array{0: User, 1: string, 2: callable(callable): string, 3: callable(callable): array<string, mixed>}> */
    $cases = [
        'delegation to oneself' => [$w->itManager, 'POST', fn ($id) => '/api/v1/delegations', fn ($id) => ['delegate_employee_id' => $id($self($w->itManager)), 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-30']],
        'CEO complaint delegation to oneself' => [$w->ceo, 'POST', fn ($id) => '/api/v1/complaint-delegations', fn ($id) => ['channel' => 'ceo', 'delegate_user_id' => $id($w->ceo->id), 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-30']],
        'complaint accusing oneself' => [$w->employee, 'POST', fn ($id) => '/api/v1/complaints', fn ($id) => ['level' => 'normal', 'accused' => [['type' => 'employee', 'id' => $id($self($w->employee))]], 'subject' => 'S', 'description' => 'D']],
        'warning recommended against oneself' => [$w->itManager, 'POST', fn ($id) => '/api/v1/warnings', fn ($id) => ['employee_id' => $id($self($w->itManager)), 'incident_date' => '2026-11-20', 'description' => 'x']],
        'thank-you letter drafted for oneself' => [$w->hr, 'POST', fn ($id) => '/api/v1/thank-you-letters', fn ($id) => ['employee_id' => $id($self($w->hr)), 'subject' => 'S', 'reason' => 'R']],
        'evaluation reassigned to the evaluated employee' => [$w->hr, 'POST', fn ($id) => "/api/v1/evaluations/{$form->id}/reassign", fn ($id) => ['evaluator_employee_id' => $id($self($w->employee))]],
        'termination of oneself (route id)' => [$w->hr, 'POST', fn ($id) => '/api/v1/employees/'.$id($self($w->hr)).'/terminate', fn ($id) => ['terminated_at' => '2026-11-22', 'termination_reason' => 'x']],
        'own roles (route id)' => [$w->hr, 'PUT', fn ($id) => '/api/v1/users/'.$id($w->hr->id).'/roles', fn ($id) => ['roles' => ['employee', 'hr', 'storekeeper']]],
        'own temporary password (route id)' => [$w->hr, 'POST', fn ($id) => '/api/v1/users/'.$id($w->hr->id).'/temporary-password', fn ($id) => []],
        'own employee record (route id)' => [$w->hr, 'PATCH', fn ($id) => '/api/v1/employees/'.$id($self($w->hr)), fn ($id) => ['hire_date' => '2015-01-01']],
        'manager of a department: oneself' => [$w->admin, 'PATCH', fn ($id) => "/api/v1/departments/{$w->it->id}", fn ($id) => ['manager_employee_id' => $id($self($w->admin))]],
        'new department headed by oneself' => [$w->admin, 'POST', fn ($id) => '/api/v1/departments', fn ($id) => ['code' => 'SELF1', 'name_ar' => 'قسم', 'manager_employee_id' => $id($self($w->admin))]],
        'manual punch for oneself' => [$w->admin, 'POST', fn ($id) => '/api/v1/attendance/punches', fn ($id) => ['employee_id' => $id($self($w->admin)), 'punched_at' => '2026-11-22 08:00', 'reason' => 'x']],
        'unmatched punches linked to oneself' => [$w->admin, 'POST', fn ($id) => '/api/v1/attendance/unmatched-punches/link', fn ($id) => ['fingerprint_id' => '7777', 'employee_id' => $id($self($w->admin))]],
        'schedule override targeting oneself' => [$w->admin, 'PATCH', fn ($id) => "/api/v1/schedule-overrides/{$override->id}", fn ($id) => ['employee_ids' => [$id($self($w->admin))]]],
        'handover to oneself' => [$keeper, 'POST', fn ($id) => '/api/v1/handovers', fn ($id) => ['recipient_type' => 'employee', 'recipient_id' => $id($self($keeper)), 'reason' => 'kit', 'lines' => [['item_id' => $paper->id, 'quantity' => 1]]]],
        'custody transferred to oneself' => [$keeper, 'POST', fn ($id) => "/api/v1/custody/{$custody->id}/transfer", fn ($id) => ['to_type' => 'employee', 'to_id' => $id($self($keeper))]],
    ];

    $lower = fn (string $v): string => strtolower($v);
    $upper = fn (string $v): string => strtoupper($v);
    $send = function (User $actor, string $method, callable $uri, callable $body, callable $form): int {
        DB::beginTransaction();
        try {
            app('auth')->forgetGuards();
            Sanctum::actingAs($actor->fresh());

            return $this->json($method, $uri($form), $body($form))->status();
        } finally {
            DB::rollBack();
        }
    };

    $mismatches = [];
    $effective = 0;
    $notChecks = [];
    foreach ($cases as $name => [$actor, $method, $uri, $body]) {
        $l = $send($actor, $method, $uri, $body, $lower);
        if (! in_array($l, [403, 404, 409, 422], true)) {
            $notChecks[] = "{$name} (lower-case answered {$l})";

            continue;
        }
        $effective++;
        $u = $send($actor, $method, $uri, $body, $upper);
        if ($u !== $l) {
            $mismatches[] = "{$name}: lower-case {$l}, UPPER-case {$u}";
        }
    }

    fwrite(STDERR, "\nG-47 sweep: {$effective} self/party checks exercised; not a refusal in lower-case: ".implode('; ', $notChecks)."\n");
    expect($effective)->toBeGreaterThanOrEqual(10, 'G-47: too few self-checks exercised: '.implode('; ', $notChecks))
        ->and($mismatches)->toBe([], 'G-47: upper-case ids change the outcome: '.implode(' | ', $mismatches));
});
