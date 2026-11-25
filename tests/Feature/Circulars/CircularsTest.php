<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Testing\TestResponse;
use Modules\Circulars\Actions\SendAcknowledgmentReminders;
use Modules\Circulars\Contracts\AcknowledgmentStats;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/../Requests/needs_helpers.php';

beforeEach(function (): void {
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = needsWorld();
});

function publishCircular(array $payload): TestResponse
{
    return test()->postJson('/api/v1/circulars', ['title' => 'تعميم الدوام', 'body' => 'يبدأ الدوام الساعة الثامنة.', ...$payload]);
}

describe('publishing', function (): void {
    it('lets a manager publish to their department subtree, numbered, recipients frozen and notified', function (): void {
        actingAsUser($this->w->manager);
        $id = publishCircular(['scope' => 'department', 'department_id' => $this->w->it->id])
            ->assertCreated()
            ->assertJsonPath('data.number', 'CR-2026-0001')
            ->assertJsonPath('data.requires_acknowledgment', false)
            ->json('data.id');

        $recipients = CircularRecipient::query()->where('circular_id', $id)->pluck('employee_id')->all();
        expect($recipients)->toEqualCanonicalizing([$this->w->employee->employee_id, $this->w->colleague->employee_id])
            ->and(DatabaseNotification::query()->where('type', 'circular.published')->where('notifiable_id', $this->w->employee->id)->exists())->toBeTrue()
            ->and(DatabaseNotification::query()->where('type', 'circular.published')->where('notifiable_id', $this->w->admin->id)->exists())->toBeFalse();
    });

    it('forbids a manager from publishing to another department or organization-wide', function (): void {
        actingAsUser($this->w->manager);
        publishCircular(['scope' => 'department', 'department_id' => $this->w->ops->id])->assertForbidden();
        publishCircular(['scope' => 'all_employees'])->assertForbidden();
        actingAsUser($this->w->employee);
        publishCircular(['scope' => 'department', 'department_id' => $this->w->it->id])->assertForbidden();
    });

    it('sends Administration circulars to department heads with mandatory acknowledgment', function (): void {
        actingAsUser($this->w->admin);
        $id = publishCircular(['scope' => 'department_heads', 'requires_acknowledgment' => false])
            ->assertCreated()
            ->assertJsonPath('data.requires_acknowledgment', true)
            ->json('data.id');

        expect(CircularRecipient::query()->where('circular_id', $id)->pluck('employee_id')->all())
            ->toEqualCanonicalizing([$this->w->manager->employee_id, $this->w->topManager->employee_id]);
    });

    it('sends to all active employees except the author, and to chosen departments subtrees', function (): void {
        $this->w->colleague->employee->update(['status' => EmployeeStatus::Terminated]);
        actingAsUser($this->w->admin);
        $all = publishCircular(['scope' => 'all_employees'])->assertCreated()->json('data.id');
        $chosen = publishCircular(['scope' => 'departments', 'department_ids' => [$this->w->gm->id]])->assertCreated()->json('data.id');

        $allIds = CircularRecipient::query()->where('circular_id', $all)->pluck('employee_id')->all();
        expect($allIds)->not->toContain($this->w->admin->employee_id)
            ->not->toContain($this->w->colleague->employee_id)
            ->toContain($this->w->hr->employee_id)
            ->and(CircularRecipient::query()->where('circular_id', $chosen)->pluck('employee_id')->all())
            ->toEqualCanonicalizing([$this->w->topManager->employee_id, $this->w->manager->employee_id, $this->w->employee->employee_id]);
    });

    it('validates the payload for an organizational publisher', function (): void {
        actingAsUser($this->w->admin);
        publishCircular(['scope' => 'departments'])->assertUnprocessable()->assertJsonValidationErrors('department_ids');
        publishCircular(['scope' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('scope');
    });
});

describe('reading and acknowledging', function (): void {
    beforeEach(function (): void {
        actingAsUser($this->w->admin);
        $this->circular = Circular::query()->findOrFail(publishCircular(['scope' => 'departments', 'department_ids' => [$this->w->it->id], 'requires_acknowledgment' => true])->json('data.id'));
    });

    it('records the first read and the acknowledgment, idempotently', function (): void {
        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/circulars/{$this->circular->id}")->assertOk()->assertJsonPath('data.my_receipt.acknowledged_at', null);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        $first = CircularRecipient::query()->where('employee_id', $this->w->employee->employee_id)->firstOrFail();
        $this->travel(1)->hours();
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();

        expect($first->read_at)->not->toBeNull()
            ->and($first->refresh()->acknowledged_at?->toIso8601String())->toBe($first->acknowledged_at?->toIso8601String());
    });

    it('hides a circular from non-recipients', function (): void {
        actingAsUser($this->w->hr); // circulars.view_all
        $this->getJson("/api/v1/circulars/{$this->circular->id}")->assertOk();
        actingAsUser($this->w->topManager); // not a recipient (GM is not under IT)
        $this->getJson("/api/v1/circulars/{$this->circular->id}")->assertForbidden();
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertForbidden();
        $this->getJson("/api/v1/circulars/{$this->circular->id}/recipients")->assertForbidden();
    });

    it('lists received circulars pending my acknowledgment', function (): void {
        actingAsUser($this->w->employee);
        $this->getJson('/api/v1/circulars?pending_acknowledgment=1')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        $this->getJson('/api/v1/circulars?pending_acknowledgment=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/circulars')->assertOk()->assertJsonCount(1, 'data');
    });

    it('shows the recipients view to the author with an acknowledged filter', function (): void {
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        actingAsUser($this->w->admin);
        $this->getJson("/api/v1/circulars/{$this->circular->id}/recipients?acknowledged=0")->assertOk()->assertJsonCount(2, 'data'); // manager + colleague
        $this->getJson("/api/v1/circulars/{$this->circular->id}/recipients?acknowledged=1")->assertOk()->assertJsonCount(1, 'data');
    });

    it('gives each recipient row its department at publication and circular-wide counts (W-8)', function (): void {
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        $this->w->colleague->employee->update(['department_id' => $this->w->ops->id]); // moved after publication
        $frozen = CircularRecipient::query()->where('circular_id', $this->circular->id)->where('employee_id', $this->w->colleague->employee_id)->firstOrFail();

        actingAsUser($this->w->admin);
        $response = $this->getJson("/api/v1/circulars/{$this->circular->id}/recipients?acknowledged=0")->assertOk()
            ->assertJsonPath('meta.total', 2) // Laravel's row count for the filter
            ->assertJsonPath('meta.acknowledged', 1) // the whole circular, filter ignored
            ->assertJsonPath('meta.recipients', 3);
        $row = collect($response->json('data'))->firstWhere('employee.id', $this->w->colleague->employee_id);
        $department = Department::query()->findOrFail($frozen->department_id);
        expect($row['department'])->toBe(['id' => $department->id, 'name' => $department->name])
            ->and($row['department_id'])->toBe($department->id)
            ->and($department->id)->not->toBe($this->w->ops->id);
    });

    it('withdraws with a reason, notifies recipients, and blocks acknowledgment', function (): void {
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/withdraw", ['reason' => 'x'])->assertForbidden();
        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/withdraw")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/circulars/{$this->circular->id}/withdraw", ['reason' => 'صدر خطأ'])->assertOk()->assertJsonPath('data.withdraw_reason', 'صدر خطأ');
        $this->postJson("/api/v1/circulars/{$this->circular->id}/withdraw", ['reason' => 'again'])->assertUnprocessable();

        expect(DatabaseNotification::query()->where('type', 'circular.withdrawn')->where('notifiable_id', $this->w->employee->id)->exists())->toBeTrue();
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertUnprocessable();
    });

    it('reminds pending recipients after 2 working days, then every 2 working days', function (): void {
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        $action = app(SendAcknowledgmentReminders::class);

        $this->travelTo('2026-12-02 09:00:00');
        expect($action->handle())->toBe(0);
        $this->travelTo('2026-12-03 09:00:00'); // Thursday = published + 2 WD
        expect($action->handle())->toBe(2) // manager + colleague, not the employee
            ->and($action->handle())->toBe(0);
        $this->travelTo('2026-12-05 09:00:00'); // Saturday: only 1 WD after Thursday (Friday off)
        expect($action->handle())->toBe(0);
        $this->travelTo('2026-12-06 09:00:00'); // Sunday = Thursday + 2 WD
        expect($action->handle())->toBe(2)
            ->and(DatabaseNotification::query()->where('type', 'circular.ack_reminder')->where('notifiable_id', $this->w->colleague->id)->count())->toBe(2);
    });

    it('uses the circular_reminder_interval_working_days setting (V14)', function (): void {
        app(Settings::class)->set('circular_reminder_interval_working_days', 3);
        $action = app(SendAcknowledgmentReminders::class);

        $this->travelTo('2026-12-03 09:00:00'); // published + 2 WD
        expect($action->handle())->toBe(0);
        $this->travelTo('2026-12-05 09:00:00'); // + 3 WD (Friday off)
        expect($action->handle())->toBe(3);
    });

    it('neither reminds nor counts as pending a recipient terminated without acknowledging', function (): void {
        $this->w->colleague->employee->update(['status' => EmployeeStatus::Terminated]);
        $this->travelTo('2026-12-03 09:00:00');

        expect(app(SendAcknowledgmentReminders::class)->handle())->toBe(2) // manager + employee
            ->and(app(AcknowledgmentStats::class)->forDepartment($this->w->it, 2026, 12)->sent)->toBe(2);
    });

    it('feeds the monthly acknowledgment stats per department', function (): void {
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/circulars/{$this->circular->id}/acknowledge")->assertOk();
        $stats = app(AcknowledgmentStats::class)->forDepartment($this->w->it, 2026, 12);

        expect([$stats->circulars, $stats->sent, $stats->acknowledged, $stats->pending])->toBe([1, 3, 1, 2])
            ->and(app(AcknowledgmentStats::class)->forDepartment($this->w->it, 2026, 11)->sent)->toBe(0);
    });
});

it('names the author in the request language (their employee name), on create, show and list', function (): void {
    $this->w->manager->employee->update(['full_name_ar' => 'حيدر الزبيدي', 'full_name_en' => 'Haidar Al-Zubaidi']);
    actingAsUser($this->w->manager);
    $id = $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/circulars', ['scope' => 'department', 'department_id' => $this->w->it->id, 'title' => 'Hours', 'body' => 'From 8.'])
        ->assertCreated()->assertJsonPath('data.author.name', 'Haidar Al-Zubaidi')->json('data.id');

    actingAsUser($this->w->employee);
    $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/circulars/{$id}")->assertOk()->assertJsonPath('data.author.name', 'Haidar Al-Zubaidi');
    $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/circulars')->assertOk()->assertJsonPath('data.0.author.name', 'حيدر الزبيدي');
});
