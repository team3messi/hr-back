<?php

declare(strict_types=1);

/*
| Worker 4 (B1-2, frontend triage): POST auth/confirm-email answers a machine code and the new address masked, plus the
| localized message. ME-2: the employee summary carries the department.
*/

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Modules\Identity\Services\EmailChange;
use Modules\Identity\Services\EmailMask;
use Modules\Organization\Models\Department;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('B1-2: confirm-email answers {data: {code, email_masked}} and the message', function () {
    Notification::fake();
    $user = tap(User::factory()->forEmployee()->create(['email' => 'old.address@x.test']))->assignRole('employee');
    app(EmailChange::class)->request($user, 'new.address@company.test', 'api');
    $token = null;
    Notification::assertSentOnDemand(ConfirmEmailChange::class, function ($n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->postJson('/api/v1/auth/confirm-email', ['token' => $token], ['Accept-Language' => 'en'])
        ->assertOk()
        ->assertExactJson([
            'data' => ['code' => 'email_confirmed', 'email_masked' => 'n***@company.test'],
            'message' => __('identity.email_changed', [], 'en'),
        ]);
});

it('B1-2: the mask keeps only the first character and the domain', function (string $email, string $masked) {
    expect(EmailMask::mask($email))->toBe($masked);
})->with([
    ['a@x.com', 'a***@x.com'],
    ['alice.smith@example.org', 'a***@example.org'],
    ['عمر@شركة.test', 'ع***@شركة.test'],
    ['no-at-sign', '***'],
]);

it('ME-2: the employee summary carries the department (id + name in the request language)', function () {
    $department = Department::factory()->create(['name_ar' => 'المالية', 'name_en' => 'Finance']);
    $employee = Employee::factory()->inDepartment($department)->create();

    app()->setLocale('en');
    $data = (new EmployeeSummaryResource($employee))->toArray(Request::create('/'));

    expect($data['department'])->toBe(['id' => $department->id, 'name' => 'Finance']);
});
