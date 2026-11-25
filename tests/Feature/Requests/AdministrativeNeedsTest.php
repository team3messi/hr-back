<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Actions\WithdrawAdministrativeNeed;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/needs_helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->w = needsWorld();
});

describe('POST administrative-needs', function () {
    it('submits my own need into its chain: department manager first', function () {
        actingAsUser($this->w->employee);

        $response = $this->postJson('/api/v1/administrative-needs', ['title' => 'طلب قرطاسية', 'description' => 'أقلام'], ['Accept-Language' => 'en'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'طلب قرطاسية')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.status_label', 'Pending')
            ->assertJsonPath('data.awaiting', 'Awaiting department manager')
            ->assertJsonPath('data.employee.id', $this->w->employee->employee_id)
            ->assertJsonPath('data.submitted_by.id', $this->w->employee->id)
            ->assertJsonPath('data.approval.status', 'pending')
            ->assertJsonCount(2, 'data.approval.steps')
            ->assertJsonPath('data.approval.steps.0.status', 'pending')
            ->assertJsonPath('data.approval.steps.0.assigned_employee.id', $this->w->manager->employee_id)
            ->assertJsonPath('data.approval.steps.1.status', 'waiting')
            ->assertJsonPath('data.approval.timeline.0.type', 'submitted');

        expect(ApprovalInstance::query()->sole()->subject_type)->toBe('administrative_need')
            ->and($response->json('data.attachments'))->toBe([]);
    });

    it('stores an optional, non-restricted attachment', function () {
        actingAsUser($this->w->employee);

        $this->post('/api/v1/administrative-needs', [
            'title' => 'طلب', 'description' => 'وصف', 'attachment' => UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonCount(1, 'data.attachments')
            ->assertJsonPath('data.attachments.0.original_name', 'quote.pdf')
            ->assertJsonPath('data.attachments.0.restricted', false);
    });

    it('lets a manager submit on behalf of an employee in their subtree: the manager step is skipped', function (string $who) {
        $submitter = $who === 'direct manager' ? $this->w->manager : $this->w->topManager;
        actingAsUser($submitter);

        $this->postJson('/api/v1/administrative-needs', ['employee_id' => $this->w->employee->employee_id, 'title' => 'طلب', 'description' => 'وصف'], ['Accept-Language' => 'en'])
            ->assertCreated()
            ->assertJsonPath('data.employee.id', $this->w->employee->employee_id)
            ->assertJsonPath('data.submitted_by.id', $submitter->id)
            ->assertJsonPath('data.awaiting', 'Awaiting Administration & HR')
            ->assertJsonPath('data.approval.steps.0.status', 'skipped')
            ->assertJsonPath('data.approval.steps.0.skip_reason', 'submitted_on_behalf')
            ->assertJsonPath('data.approval.timeline.0.type', 'submitted_on_behalf');
    })->with(['direct manager', 'ancestor manager']);

    it('refuses an on-behalf submission without manager rights over the employee, or for an unknown id', function (string $case) {
        [$user, $employeeId] = match ($case) {
            'colleague' => [$this->w->colleague, $this->w->employee->employee_id],
            'hr' => [$this->w->hr, $this->w->employee->employee_id],
            'other manager' => [managerUserOf(Department::factory()->create()), $this->w->employee->employee_id],
            'sub-department manager for the parent staff' => [$this->w->manager, $this->w->topManager->employee_id],
            'unknown id' => [$this->w->manager, '0195f3b0-0000-7000-8000-000000000000'],
            'malformed id' => [$this->w->manager, 'abc'],
        };
        actingAsUser($user);

        $this->postJson('/api/v1/administrative-needs', ['employee_id' => $employeeId, 'title' => 'طلب', 'description' => 'وصف'])->assertForbidden();
        expect(AdministrativeNeed::query()->count())->toBe(0);
    })->with(['colleague', 'hr', 'other manager', 'sub-department manager for the parent staff', 'unknown id', 'malformed id']);

    it('refuses an account without an employee record', function () {
        actingAsUser(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

        $this->postJson('/api/v1/administrative-needs', ['title' => 'طلب', 'description' => 'وصف'])->assertForbidden();
    });

    it('validates the payload', function (array $payload, string $error) {
        actingAsUser($this->w->employee);

        $this->post('/api/v1/administrative-needs', ['title' => 'طلب', 'description' => 'وصف', ...$payload], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing title' => [['title' => ''], 'title'],
        'missing description' => [['description' => ''], 'description'],
        'text attachment' => [['attachment' => UploadedFile::fake()->create('a.txt', 1, 'text/plain')], 'attachment'],
    ]);

    it('rolls everything back, including the file, when the engine finds no approver', function () {
        // V29: no HR user and no Deputy CEO left (the CEO is never an approver).
        User::role([Role::Hr->value, Role::Ceo->value, Role::DeputyCeo->value])->get()->each(fn (User $u) => $u->update(['is_active' => false]));
        actingAsUser($this->w->employee);

        $this->post('/api/v1/administrative-needs', [
            'title' => 'طلب', 'description' => 'وصف', 'attachment' => UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('request');

        expect(AdministrativeNeed::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles('request-attachments'))->toBe([]);
    });

    it('refuses (422) a submission for a terminated employee, also on behalf', function () {
        $this->w->employee->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-18']);
        actingAsUser($this->w->manager);

        $this->postJson('/api/v1/administrative-needs', ['employee_id' => $this->w->employee->employee_id, 'title' => 'طلب', 'description' => 'وصف'])
            ->assertUnprocessable()->assertJsonValidationErrors('request');

        expect(AdministrativeNeed::query()->count())->toBe(0);
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/administrative-needs', ['title' => 'طلب', 'description' => 'وصف'])->assertUnauthorized();
    });
});

describe('deciding through the approval steps', function () {
    it('is completed by Administration, with the approval note as completion note', function () {
        $need = submitNeed($this->w->employee);

        actingAsUser($this->w->manager);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve')->assertOk();
        expect($need->refresh()->status->value)->toBe('pending');

        actingAsUser($this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve', ['note' => 'سُلّمت المواد'])->assertOk();

        $need->refresh();
        expect($need->status->value)->toBe('completed')
            ->and($need->completion_note)->toBe('سُلّمت المواد')
            ->and($need->completed_by_user_id)->toBe($this->w->admin->id)
            ->and($need->completed_at?->toIso8601String())->toBe('2026-11-19T10:00:00+03:00');

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/administrative-needs/{$need->id}", ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.status_label', 'Completed')
            ->assertJsonPath('data.awaiting', null)
            ->assertJsonPath('data.completion_note', 'سُلّمت المواد')
            ->assertJsonPath('data.completed_by.id', $this->w->admin->id)
            ->assertJsonPath('data.approval.steps.1.status', 'approved');
    });

    it('can be completed without a note', function () {
        $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);

        actingAsUser($this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve')->assertOk();

        expect($need->refresh()->status->value)->toBe('completed')->and($need->completion_note)->toBeNull();
    });

    it('is rejected (with the reason in the steps) by the manager or by Administration', function (string $by) {
        $need = submitNeed($this->w->employee);

        if ($by === 'administration') {
            actingAsUser($this->w->manager);
            $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve')->assertOk();
        }

        actingAsUser($by === 'manager' ? $this->w->manager : $this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/reject', ['reason' => 'غير متوفر'])->assertOk();

        expect($need->refresh()->status->value)->toBe('rejected')->and($need->completed_at)->toBeNull();

        actingAsUser($this->w->employee);
        $steps = $this->getJson("/api/v1/administrative-needs/{$need->id}")->json('data.approval.steps');
        expect(collect($steps)->firstWhere('status', 'rejected')['note'])->toBe('غير متوفر');
    })->with(['manager', 'administration']);
});

describe('POST administrative-needs/{id}/withdraw', function () {
    it('lets the requester withdraw a pending need', function () {
        $need = submitNeed($this->w->employee);

        $this->postJson("/api/v1/administrative-needs/{$need->id}/withdraw", ['reason' => 'لم يعد مطلوباً'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.approval.status', 'cancelled')
            ->assertJsonPath('data.approval.cancel_reason', 'لم يعد مطلوباً');

        expect(approvalInstanceOfNeed($need)->steps()->where('status', 'pending')->exists())->toBeFalse();
    });

    it('lets the manager who submitted on behalf withdraw it', function () {
        $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);

        $this->postJson("/api/v1/administrative-needs/{$need->id}/withdraw")->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('refuses anyone else, even a manager or Administration', function (string $who) {
        $need = submitNeed($this->w->employee);
        actingAsUser(match ($who) {
            'manager' => $this->w->manager,
            'administration' => $this->w->admin,
            'colleague' => $this->w->colleague,
        });

        // A.18 / RA-2: the manager and Administration see the need (403); the colleague does not (404, like an unknown id).
        $this->postJson("/api/v1/administrative-needs/{$need->id}/withdraw")->assertStatus($who === 'colleague' ? 404 : 403);
        expect($need->refresh()->status->value)->toBe('pending');
    })->with(['manager', 'administration', 'colleague']);

    it('answers 403 (not 404) to HR deciding the manager step of a need HR can see (A.18: see first, then act)', function () {
        $need = submitNeed($this->w->employee);
        actingAsUser($this->w->admin);
        $this->getJson("/api/v1/administrative-needs/{$need->id}")->assertOk();

        foreach (['approve', 'reject'] as $action) {
            $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id."/{$action}", ['reason' => 'x'])->assertForbidden();
        }
        expect($need->refresh()->status->value)->toBe('pending');
    });

    it('never cancels a need completed meanwhile (stale withdraw racing the final approval)', function () {
        $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
        $stale = AdministrativeNeed::query()->with('approvalInstance')->findOrFail($need->id); // loaded while pending
        actingAsUser($this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve', ['note' => 'تم'])->assertOk();

        expect(fn () => app(WithdrawAdministrativeNeed::class)->handle($stale, $this->w->manager, null))->toThrow(ValidationException::class);

        expect($need->refresh()->status->value)->toBe('completed')
            ->and(approvalInstanceOfNeed($need)->status->value)->toBe('approved');
    });

    it('rolls back an engine cancellation of a completed need (defence in depth in onCancelled)', function () {
        $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
        actingAsUser($this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve')->assertOk();

        expect(fn () => app(ApprovalEngine::class)->cancel(approvalInstanceOfNeed($need), $this->w->admin, 'x'))->toThrow(ValidationException::class);

        expect($need->refresh()->status->value)->toBe('completed')
            ->and(approvalInstanceOfNeed($need)->status->value)->toBe('approved');
    });

    it('cancels pending needs when the employee is terminated (E6), keeping completed ones', function () {
        $completed = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
        actingAsUser($this->w->admin);
        $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($completed)->id.'/approve')->assertOk();
        $pending = submitNeed($this->w->employee);

        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/terminate", ['terminated_at' => '2026-11-19', 'termination_reason' => 'استقالة'])->assertOk();

        expect($pending->refresh()->status->value)->toBe('cancelled')
            ->and(approvalInstanceOfNeed($pending)->cancel_reason)->toBe(__('requests.cancelled_terminated'))
            ->and($completed->refresh()->status->value)->toBe('completed');
    });

    it('refuses (422) a need that is no longer pending', function () {
        $need = submitNeed($this->w->employee);
        $this->postJson("/api/v1/administrative-needs/{$need->id}/withdraw")->assertOk();

        $this->postJson("/api/v1/administrative-needs/{$need->id}/withdraw")->assertUnprocessable()->assertJsonValidationErrors('request');
    });
});

describe('GET administrative-needs and GET administrative-needs/{id}', function () {
    it('shows each user what they may see', function () {
        $own = submitNeed($this->w->employee);
        $colleagues = submitNeed($this->w->colleague);
        submitNeed($this->w->hr); // OPS has no manager: straight to Administration

        $ids = function (User $as): array {
            actingAsUser($as);

            return collect($this->getJson('/api/v1/administrative-needs')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        };

        expect($ids($this->w->employee))->toBe([$own->id])
            ->and($ids($this->w->manager))->toBe(collect([$own->id, $colleagues->id])->sort()->values()->all())
            ->and($ids($this->w->topManager))->toBe(collect([$own->id, $colleagues->id])->sort()->values()->all())
            ->and($ids($this->w->hr))->toHaveCount(3)
            ->and($ids($this->w->admin))->toHaveCount(3)
            ->and($ids(managerUserOf(Department::factory()->create())))->toBe([]);
    });

    it('filters by status, employee and mine', function () {
        $pending = submitNeed($this->w->employee);
        $withdrawn = submitNeed($this->w->employee);
        $this->postJson("/api/v1/administrative-needs/{$withdrawn->id}/withdraw")->assertOk();
        submitNeed($this->w->colleague);
        actingAsUser($this->w->hr);

        $this->getJson('/api/v1/administrative-needs?status=cancelled')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $withdrawn->id);
        $this->getJson("/api/v1/administrative-needs?employee_id={$this->w->employee->employee_id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/administrative-needs?mine=1')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/administrative-needs?status=done')->assertUnprocessable()->assertJsonValidationErrors('status');
        expect($pending->exists)->toBeTrue();
    });

    it('shows the detail to the requester, managers, request viewers, the approver and their delegate', function () {
        $need = submitNeed($this->w->employee);
        $delegate = moveUserToDepartment(userWithRoleList(), $this->w->ops);
        Delegation::query()->create([
            'delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $delegate->employee_id,
            'starts_on' => '2026-11-19', 'ends_on' => '2026-11-20',
        ]);

        foreach ([$this->w->employee, $this->w->manager, $this->w->topManager, $this->w->hr, $this->w->admin, $delegate] as $viewer) {
            actingAsUser($viewer);
            $this->getJson("/api/v1/administrative-needs/{$need->id}")->assertOk()->assertJsonStructure(['data' => ['approval' => ['steps', 'timeline']]]);
        }

        foreach ([$this->w->colleague, managerUserOf(Department::factory()->create())] as $outsider) {
            actingAsUser($outsider);
            $this->getJson("/api/v1/administrative-needs/{$need->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
        }
    });

    it('lets whoever sees the need open its attachment', function () {
        actingAsUser($this->w->employee);
        $id = $this->post('/api/v1/administrative-needs', [
            'title' => 'طلب', 'description' => 'وصف', 'attachment' => UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.attachments.0.id');

        actingAsUser($this->w->manager);
        $this->getJson("/api/v1/attachments/{$id}/download")->assertOk();

        actingAsUser($this->w->colleague);
        $this->getJson("/api/v1/attachments/{$id}/download")->assertNotFound();
    });

    it('is refused for an account without an employee record and without requests.view_all', function () {
        actingAsUser(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

        $this->getJson('/api/v1/administrative-needs')->assertForbidden();
    });

    it('returns 404 for an unknown need and requires authentication', function () {
        actingAsUser($this->w->hr);
        $this->getJson('/api/v1/administrative-needs/0195f3b0-0000-7000-8000-000000000000')->assertNotFound();

        app('auth')->forgetGuards();
        $this->getJson('/api/v1/administrative-needs')->assertUnauthorized();
    });
});

describe('GET administrative-needs filters (B3-5)', function () {
    it('narrows by search (title, description, requester) and by submission day, never beyond the scope', function () {
        $this->w->employee->employee->update(['full_name_ar' => 'سارة الفلاني', 'employee_number' => 'E90001']);
        $this->w->hr->employee->update(['full_name_ar' => 'منى العلاني', 'employee_number' => 'E90002']);
        $this->travelTo('2026-11-17 09:00:00');
        $ink = submitNeed($this->w->employee, ['title' => 'Printer ink', 'description' => 'Black']);
        $this->travelTo('2026-11-19 23:30:00'); // late evening (Asia/Baghdad) still counts as the 19th
        $chair = submitNeed($this->w->colleague, ['title' => 'Chair', 'description' => 'For the printer room']);
        $paper = submitNeed($this->w->hr, ['title' => 'Printer paper']); // outside the IT head's scope

        $ids = function (User $as, array $query): array {
            actingAsUser($as);

            return collect($this->getJson('/api/v1/administrative-needs?'.http_build_query($query))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        };
        $sorted = fn (AdministrativeNeed ...$needs): array => collect($needs)->pluck('id')->sort()->values()->all();

        expect($ids($this->w->manager, ['search' => 'PRINTER']))->toBe($sorted($ink, $chair)) // title or description, any case
            ->and($ids($this->w->manager, ['search' => 'سارة']))->toBe($sorted($ink))
            ->and($ids($this->w->manager, ['search' => 'e90001']))->toBe($sorted($ink))
            ->and($ids($this->w->manager, ['search' => '%']))->toBe([]) // a literal %, not a wildcard
            ->and($ids($this->w->manager, ['from' => '2026-11-18']))->toBe($sorted($chair))
            ->and($ids($this->w->manager, ['to' => '2026-11-17']))->toBe($sorted($ink))
            ->and($ids($this->w->manager, ['from' => '2026-11-19', 'to' => '2026-11-19']))->toBe($sorted($chair))
            ->and($ids($this->w->manager, ['search' => 'منى']))->toBe([]) // out of scope stays out
            ->and($ids($this->w->hr, ['search' => 'printer']))->toBe($sorted($ink, $chair, $paper))
            ->and($ids($this->w->employee, ['search' => 'printer']))->toBe($sorted($ink));

        actingAsUser($this->w->manager);
        $this->getJson('/api/v1/administrative-needs?from=2026-11-19&to=2026-11-18')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/administrative-needs?from=19-11-2026')->assertUnprocessable()->assertJsonValidationErrors('from');
    });
});
