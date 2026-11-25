<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->employee = Employee::factory()->create();
});

describe('GET employees/{id}/contracts', function () {
    it('lists contracts newest first, without deleted ones, for contracts.view_all roles', function (Role $role) {
        $old = Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2023-01-01', 'ends_on' => '2023-12-31']);
        $new = Contract::factory()->permanent()->create(['employee_id' => $this->employee->id, 'starts_on' => '2024-01-01']);
        Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2022-01-01', 'ends_on' => '2022-12-31'])->delete();
        Contract::factory()->create(); // someone else's
        Sanctum::actingAs(userWithRoles([$role]));

        $this->getJson("/api/v1/employees/{$this->employee->id}/contracts")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.ends_on', null)
            ->assertJsonPath('data.0.type', 'permanent')
            ->assertJsonPath('data.1.id', $old->id);
    })->with([Role::Hr]);

    it('lets the employee see their own contracts', function () {
        Contract::factory()->create(['employee_id' => $this->employee->id]);
        Sanctum::actingAs(userWithRoles(employee: $this->employee));

        $this->getJson("/api/v1/employees/{$this->employee->id}/contracts")->assertOk()->assertJsonCount(1, 'data');
    });

    it('gives department managers no access to their staff\'s contracts', function () {
        $department = Department::factory()->create();
        $this->employee->update(['department_id' => $department->id]);
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);
        Sanctum::actingAs(userWithRoles(employee: $manager));

        $this->getJson("/api/v1/employees/{$this->employee->id}/contracts")->assertForbidden();
    });

    it('forbids every other role', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->getJson("/api/v1/employees/{$this->employee->id}/contracts")->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $this->getJson("/api/v1/employees/{$this->employee->id}/contracts")->assertUnauthorized();
    });
});

describe('POST employees/{id}/contracts', function () {
    it('creates a contract with a signed file on the private disk', function () {
        $hr = userWithRoles([Role::Hr]);
        Sanctum::actingAs($hr);

        $id = $this->post("/api/v1/employees/{$this->employee->id}/contracts", [
            'type' => 'fixed_term',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
            'notes' => 'First contract',
            'file' => UploadedFile::fake()->create('signed.pdf', 500, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'fixed_term')
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.file_original_name', 'signed.pdf')
            ->assertJsonPath('data.created_by_user_id', $hr->id)
            ->json('data.id');

        $contract = Contract::query()->findOrFail($id);
        expect($contract->file_path)->toStartWith("contracts/{$this->employee->id}/");
        Storage::disk('local')->assertExists((string) $contract->file_path);
    });

    it('allows an open-ended permanent or part-time contract without a file', function (string $type) {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", ['type' => $type, 'starts_on' => '2026-01-01'])
            ->assertCreated()
            ->assertJsonPath('data.ends_on', null)
            ->assertJsonPath('data.has_file', false);
    })->with(['permanent', 'part_time']);

    it('requires an end date for fixed-term and trainee contracts (S3)', function (string $type) {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", ['type' => $type, 'starts_on' => '2026-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_on' => __('employees.contract_end_required')]);
    })->with(['fixed_term', 'trainee']);

    it('validates fields, end before start and the file', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'starts_on']);
        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", ['type' => 'x', 'starts_on' => '2026-02-01', 'ends_on' => '2026-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'ends_on']);
        $this->post("/api/v1/employees/{$this->employee->id}/contracts", [
            'type' => 'permanent', 'starts_on' => '2026-01-01', 'file' => UploadedFile::fake()->create('a.docx', 10, 'application/msword'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post("/api/v1/employees/{$this->employee->id}/contracts", [
            'type' => 'permanent', 'starts_on' => '2026-01-01', 'file' => UploadedFile::fake()->create('a.pdf', 10241, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    });

    it('rejects overlapping contracts for the same employee (P6), including open-ended ones', function (array $existing, array $new) {
        Contract::factory()->create(['employee_id' => $this->employee->id, ...$existing]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", $new)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_on');
    })->with([
        'inside' => [['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], ['type' => 'fixed_term', 'starts_on' => '2026-03-01', 'ends_on' => '2026-04-01']],
        'same last day' => [['starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'], ['type' => 'fixed_term', 'starts_on' => '2026-06-30', 'ends_on' => '2026-12-31']],
        'new open-ended over old' => [['starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'], ['type' => 'permanent', 'starts_on' => '2025-01-01']],
        'old open-ended' => [['starts_on' => '2025-01-01', 'ends_on' => null, 'type' => 'permanent'], ['type' => 'fixed_term', 'starts_on' => '2030-01-01', 'ends_on' => '2030-12-31']],
    ]);

    it('accepts adjacent contracts, other employees\' contracts and deleted contracts', function () {
        Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30']);
        Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->delete();
        Contract::factory()->permanent()->create(['starts_on' => '2020-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-07-01'])->assertCreated();
    });

    it('allows contracts for terminated employees (corrections)', function () {
        $terminated = Employee::factory()->terminated()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$terminated->id}/contracts", ['type' => 'permanent', 'starts_on' => '2020-01-01'])->assertCreated();
    });

    it('forbids every role without contracts.manage, and the employee themself', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-01-01'])->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $this->postJson("/api/v1/employees/{$this->employee->id}/contracts", [])->assertUnauthorized();
    });
});

describe('PATCH and DELETE contracts/{id}', function () {
    it('updates the sent fields, checking the rules on the result', function () {
        $contract = Contract::factory()->permanent()->create(['employee_id' => $this->employee->id, 'starts_on' => '2026-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/contracts/{$contract->id}", ['notes' => 'Updated'])->assertOk()->assertJsonPath('data.notes', 'Updated');
        $this->patchJson("/api/v1/contracts/{$contract->id}", ['type' => 'fixed_term'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_on' => __('employees.contract_end_required')]);
        $this->patchJson("/api/v1/contracts/{$contract->id}", ['ends_on' => '2025-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_on' => __('employees.contract_end_before_start')]);
        $this->patchJson("/api/v1/contracts/{$contract->id}", ['type' => 'fixed_term', 'ends_on' => '2026-12-31'])
            ->assertOk()->assertJsonPath('data.type', 'fixed_term')->assertJsonPath('data.ends_on', '2026-12-31');
    });

    it('does not count the contract itself as an overlap, but rejects overlapping another one', function () {
        $contract = Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30']);
        Contract::factory()->create(['employee_id' => $this->employee->id, 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/contracts/{$contract->id}", ['starts_on' => '2025-12-01'])->assertOk();
        $this->patchJson("/api/v1/contracts/{$contract->id}", ['ends_on' => '2026-07-15'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    });

    it('rejects a file whose name does not match its content, and stores the content-detected extension', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $png = UploadedFile::fake()->image('x.png')->getContent();
        $url = "/api/v1/employees/{$this->employee->id}/contracts";

        $this->post($url, ['type' => 'permanent', 'starts_on' => '2030-01-01', 'file' => UploadedFile::fake()->createWithContent('page.html', $png)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $id = $this->post($url, ['type' => 'permanent', 'starts_on' => '2030-01-01', 'file' => UploadedFile::fake()->createWithContent('SCAN.PNG', $png)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        expect(Contract::query()->findOrFail($id)->file_path)->toEndWith('.png');
    });

    it('replaces the file via POST with _method=PATCH', function () {
        $contract = Contract::factory()->permanent()->create(['employee_id' => $this->employee->id]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->post("/api/v1/contracts/{$contract->id}", ['_method' => 'PATCH', 'file' => UploadedFile::fake()->image('scan.png')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.file_original_name', 'scan.png');
    });

    it('soft-deletes a contract (logged) and then returns 404 for it', function () {
        $contract = Contract::factory()->create(['employee_id' => $this->employee->id]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->deleteJson("/api/v1/contracts/{$contract->id}")->assertNoContent();

        $this->assertSoftDeleted($contract);
        $this->assertDatabaseHas('audit_logs', ['action' => 'deleted', 'subject_id' => $contract->id]);
        $this->patchJson("/api/v1/contracts/{$contract->id}", ['notes' => 'x'])->assertNotFound();
    });

    it('forbids every role without contracts.manage', function (Role $role) {
        $contract = Contract::factory()->create(['employee_id' => $this->employee->id]);
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->patchJson("/api/v1/contracts/{$contract->id}", ['notes' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/contracts/{$contract->id}")->assertForbidden();
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $contract = Contract::factory()->create(['employee_id' => $this->employee->id]);

        $this->patchJson("/api/v1/contracts/{$contract->id}", ['notes' => 'x'])->assertUnauthorized();
        $this->deleteJson("/api/v1/contracts/{$contract->id}")->assertUnauthorized();
    });
});

describe('GET contracts/{id}/file', function () {
    beforeEach(function () {
        $this->contract = Contract::factory()->create([
            'employee_id' => $this->employee->id,
            'file_path' => 'contracts/x/c.pdf',
            'file_original_name' => 'contract.pdf',
        ]);
        Storage::disk('local')->put('contracts/x/c.pdf', 'PDFDATA');
    });

    it('returns a 5-minute signed URL; the download streams the file and is audited against the requester', function () {
        $viewer = userWithRoles([Role::Hr]);
        Sanctum::actingAs($viewer);

        $response = $this->getJson("/api/v1/contracts/{$this->contract->id}/file")
            ->assertOk()
            ->assertJsonPath('data.expires_at', now()->addMinutes(5)->toIso8601String());

        expect(AuditLog::query()->where('action', 'document_downloaded')->count())->toBe(0);

        $this->app['auth']->forgetGuards();
        $download = $this->get($response->json('data.url'))->assertOk()->assertDownload('contract.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $download->headers->get('Cache-Control'))->toContain('no-store'); // RC-02
        expect($download->streamedContent())->toBe('PDFDATA');

        $log = AuditLog::query()->where('action', 'document_downloaded')->sole();
        expect($log)->subject_id->toBe($this->contract->id)->actor_user_id->toBe($viewer->id);
    });

    it('lets the employee download their own contract file', function () {
        Sanctum::actingAs(userWithRoles(employee: $this->employee));

        $this->getJson("/api/v1/contracts/{$this->contract->id}/file")->assertOk();
    });

    it('rejects a tampered requester or expired URL', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = $this->getJson("/api/v1/contracts/{$this->contract->id}/file")->json('data.url');

        $this->get(preg_replace('/user=[^&]+/', 'user=someone-else', $url))->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
        expect(AuditLog::query()->where('action', 'document_downloaded')->count())->toBe(0);
    });

    it('returns 404 when the contract has no file', function () {
        $noFile = Contract::factory()->permanent()->create(['employee_id' => $this->employee->id, 'starts_on' => '2030-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->getJson("/api/v1/contracts/{$noFile->id}/file")->assertNotFound();
    });

    it('forbids department managers and every role without contracts.view_all', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->getJson("/api/v1/contracts/{$this->contract->id}/file")->assertNotFound();
    })->with(rolesExcept([Role::Hr]));

    it('forbids the employee\'s department manager', function () {
        $manager = Employee::factory()->inDepartment($this->employee->department)->create();
        makeDepartmentManager($manager, $this->employee->department);
        Sanctum::actingAs(userWithRoles(employee: $manager));

        $this->getJson("/api/v1/contracts/{$this->contract->id}/file")->assertNotFound();
    });

    it('requires authentication', function () {
        $this->getJson("/api/v1/contracts/{$this->contract->id}/file")->assertUnauthorized();
        $this->getJson("/api/v1/files/contracts/{$this->contract->id}")->assertForbidden();
    });
});
