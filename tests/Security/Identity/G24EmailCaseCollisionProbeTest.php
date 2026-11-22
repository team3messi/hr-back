<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-24). Target: tests/Security/Identity/.
 * Fix under review: StoreEmployeeRequest.php:43 / UpdateEmployeeRequest.php:68 add `not_regex:/@/` to employee_number.
 * Bypass: the same collision through the EMAIL column. Login::findUser (Login.php:106-112) matches
 * `lower(email) = lower(login)` + first() with no ORDER BY, but every email uniqueness rule is case-SENSITIVE on
 * PostgreSQL: StoreEmployeeRequest.php:54 (Rule::unique users/employees email), CreateUserRequest.php:25; the DB index
 * (create_users_table: ->unique()) is case-sensitive too. Only EmailChange::taken (EmailChange.php:124) uses lower().
 * HR creates a new employee whose email is the CEO's email in another case → two accounts answer the CEO's login;
 * which one first() returns depends on heap order (DoS of the CEO's login, or of the new account).
 * SAFE behaviour: an email equal to an existing login email ignoring case is refused (422 on `email`), on POST /employees
 * and on POST /users; equivalently the login lookup can never match two accounts.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('G-24 bypass: POST /employees with the CEO\'s email in upper case is refused', function () {
    $ceoEmail = (string) $this->w->ceo->email;
    expect($ceoEmail)->not->toBe('');

    Sanctum::actingAs($this->w->hr);
    $r = $this->postJson('/api/v1/employees', [
        'employee_number' => 'E-G24-CASE',
        'full_name_ar' => 'موظف',
        'department_id' => $this->w->ops->id,
        'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01',
        'employment_type' => 'permanent',
        'gender' => 'female',
        'email' => strtoupper($ceoEmail),
    ]);

    $twins = User::query()->whereRaw('lower(email) = ?', [strtolower($ceoEmail)])->count();
    expect($r->status())->toBe(422, 'G-24 bypass: an email differing only in case from the CEO\'s was accepted ('.$r->status().')')
        ->and(array_keys((array) $r->json('errors')))->toContain('email')
        ->and($twins)->toBe(1, 'G-24 bypass: two accounts now answer the CEO\'s login');
});

it('G-24 bypass: POST /users (CEO creates a system admin) with HR\'s email in upper case is refused', function () {
    Sanctum::actingAs($this->w->ceo);
    $r = $this->postJson('/api/v1/users', ['name' => 'Admin 2', 'email' => strtoupper((string) $this->w->hr->email), 'roles' => ['system_admin']]);

    expect($r->status())->toBe(422, 'G-24 bypass: a case-variant of an existing login email was accepted ('.$r->status().')')
        ->and(User::query()->whereRaw('lower(email) = ?', [strtolower((string) $this->w->hr->email)])->count())->toBe(1);
});
