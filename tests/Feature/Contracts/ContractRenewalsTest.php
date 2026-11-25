<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Modules\Contracts\Actions\DecideRenewal;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Documents\Actions\UploadEmployeeDocument;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Contract;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;
use Modules\Workflow\Models\Delegation;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/../Requests/needs_helpers.php';

beforeEach(function (): void {
    $this->travelTo('2026-12-01 06:00:00'); // Tuesday
    $this->w = needsWorld();
    $this->contract = Contract::factory()->create([
        'employee_id' => $this->w->employee->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
    ]);
});

function openRenewalCase(): ContractRenewalCase
{
    app(ProcessContractRenewals::class)->handle();

    return ContractRenewalCase::query()->firstOrFail();
}

describe('the daily job', function (): void {
    it('opens one case 30 days before the end, due 5 working days later, and notifies HR + Administration', function (): void {
        $this->travelTo('2026-11-30 06:00:00'); // 31 days before: nothing yet
        expect(app(ProcessContractRenewals::class)->handle()['opened'])->toBe(0);

        $this->travelTo('2026-12-01 06:00:00');
        $this->artisan('contracts:renewal-alerts')->assertSuccessful();
        $this->artisan('contracts:renewal-alerts')->assertSuccessful();

        $case = ContractRenewalCase::query()->sole();
        expect($case->status->value)->toBe('awaiting_recommendation')
            ->and($case->decision_due_on->toDateString())->toBe('2026-12-07') // Wed, Thu, Sat, Sun, Mon (Friday off)
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.opened')->whereIn('notifiable_id', [$this->w->hr->id, $this->w->admin->id, $this->w->deputy->id])->count())->toBe(3) // HR (both) + the Deputy CEO
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.opened')->where('notifiable_id', $this->w->manager->id)->exists())->toBeFalse();
    });

    it('skips permanent contracts, inactive employees and contracts already followed by a new one', function (): void {
        $this->contract->delete();
        Contract::factory()->permanent()->create(['employee_id' => $this->w->colleague->employee_id]);
        $old = Contract::factory()->create(['employee_id' => $this->w->manager->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-20']);
        Contract::factory()->create(['employee_id' => $this->w->manager->employee_id, 'starts_on' => '2026-12-21', 'ends_on' => '2027-12-20']);
        $this->w->hr->employee->update(['status' => EmployeeStatus::Terminated]);
        Contract::factory()->create(['employee_id' => $this->w->hr->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-15']);

        expect(app(ProcessContractRenewals::class)->handle()['opened'])->toBe(0)
            ->and($old->exists)->toBeTrue();
    });

    it('reminds HR daily from 2 working days until it recommends (also when overdue), then the Deputy CEO once overdue', function (): void {
        $case = openRenewalCase();
        $job = app(ProcessContractRenewals::class);

        $this->travelTo('2026-12-02 06:00:00');
        expect($job->handle()['reminded'])->toBe(0);
        $this->travelTo('2026-12-03 06:00:00');
        expect($job->handle()['reminded'])->toBe(1)
            ->and($job->handle()['reminded'])->toBe(0); // once a day

        $this->travelTo('2026-12-08 06:00:00'); // overdue, still no recommendation: HR is the blocker
        $job->handle();
        $case->update(['status' => 'awaiting_decision']);
        $this->travelTo('2026-12-09 06:00:00');
        $job->handle();
        $this->travelTo('2026-12-10 06:00:00');
        $job->handle();

        expect(DatabaseNotification::query()->where('type', 'contract_renewal.remind_hr')->where('notifiable_id', $this->w->hr->id)->count())->toBe(2)
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.remind_administration')->where('notifiable_id', $this->w->deputy->id)->count())->toBe(2);
    });

    it('cancels open cases that no longer need a decision, and stops reminding', function (string $why): void {
        $case = openRenewalCase();
        match ($why) {
            'terminated' => $this->w->employee->employee->update(['status' => EmployeeStatus::Terminated]),
            'renewed' => Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']),
            'deleted' => $this->contract->delete(),
        };

        $this->travelTo('2026-12-10 06:00:00');
        $result = app(ProcessContractRenewals::class)->handle();

        expect($result['cancelled'])->toBe(1)->and($result['reminded'])->toBe(0)
            ->and($case->refresh()->status->value)->toBe('cancelled');
    })->with(['terminated', 'renewed', 'deleted']);

    it('leaves decided cases alone', function (): void {
        $case = openRenewalCase();
        $case->update(['status' => 'decided']);
        $this->w->employee->employee->update(['status' => EmployeeStatus::Terminated]);

        expect(app(ProcessContractRenewals::class)->handle()['cancelled'])->toBe(0);
    });
});

describe('the decision flow', function (): void {
    beforeEach(function (): void {
        $this->case = openRenewalCase();
        $this->url = "/api/v1/contract-renewals/{$this->case->id}";
    });

    it('keeps managers and employees out', function (): void {
        foreach ([$this->w->manager, $this->w->employee] as $user) {
            actingAsUser($user);
            $this->getJson('/api/v1/contract-renewals')->assertForbidden();
            $this->getJson($this->url)->assertNotFound(); // a case you may not see doesn't exist for you
            $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew'])->assertNotFound();
        }
        actingAsUser($this->w->deputy); // decides, never prepares
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew'])->assertForbidden();
        $this->postJson("{$this->url}/inform")->assertForbidden();
        actingAsUser($this->w->hr); // prepares, never decides (V3)
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertForbidden();
    });

    it('filters the list by case status, narrowing only within what the viewer may see', function (): void {
        Contract::factory()->create(['employee_id' => $this->w->hr->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        app(ProcessContractRenewals::class)->handle();
        $own = ContractRenewalCase::query()->where('employee_id', $this->w->hr->employee_id)->sole();

        actingAsUser($this->w->hr);
        $ids = fn (string $query): array => collect($this->getJson("/api/v1/contract-renewals{$query}")->assertOk()->json('data'))->pluck('id')->all();
        expect($ids('?status=awaiting_recommendation'))->toBe([$this->case->id]) // never HR's own case
            ->and($ids('?status=awaiting_decision'))->toBe([]);
        $this->getJson('/api/v1/contract-renewals?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew'])->assertOk();
        expect($ids('?status=awaiting_decision'))->toBe([$this->case->id])
            ->and($ids('?status=awaiting_recommendation'))->toBe([]);

        actingAsUser($this->w->deputy);
        expect($ids('?status=awaiting_recommendation'))->toBe([$own->id])
            ->and($ids(''))->toEqualCanonicalizing([$this->case->id, $own->id]);
    });

    it('runs recommend → decide → inform, linking the new contract and notifying the employee', function (): void {
        actingAsUser($this->w->deputy);
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertUnprocessable(); // no recommendation yet

        actingAsUser($this->w->hr);
        $this->getJson('/api/v1/contract-renewals?status=awaiting_recommendation')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'bogus'])->assertUnprocessable();
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew', 'notes' => 'أداء جيد'])->assertOk()->assertJsonPath('data.status', 'awaiting_decision');
        $this->postJson("{$this->url}/inform")->assertUnprocessable(); // not decided

        expect(DatabaseNotification::query()->where('type', 'contract_renewal.recommended')->where('notifiable_id', $this->w->deputy->id)->exists())->toBeTrue();

        actingAsUser($this->w->deputy);
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertOk()->assertJsonPath('data.status', 'decided')
            ->assertJsonPath('data.inform_due_on', '2026-12-03'); // decision + 2 working days (V13)
        $this->postJson("{$this->url}/decide", ['decision' => 'not_renew'])->assertUnprocessable();
        expect(DatabaseNotification::query()->where('type', 'contract_renewal.decided')->where('notifiable_id', $this->w->hr->id)->exists())->toBeTrue();

        $new = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $foreign = Contract::factory()->create(['employee_id' => $this->w->colleague->employee_id]);
        actingAsUser($this->w->hr);
        $this->postJson("{$this->url}/inform", ['new_contract_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('new_contract_id');
        $this->postJson("{$this->url}/inform", ['new_contract_id' => $this->contract->id])->assertUnprocessable()->assertJsonValidationErrors('new_contract_id');
        $this->postJson("{$this->url}/inform", ['new_contract_id' => $new->id, 'note' => 'تم الإبلاغ'])
            ->assertOk()->assertJsonPath('data.status', 'informed')->assertJsonPath('data.new_contract_id', $new->id);

        expect(DatabaseNotification::query()->where('type', 'contract_renewal.informed')->where('notifiable_id', $this->w->employee->id)->exists())->toBeTrue();
    });

    it('forbids recommending, deciding or informing on one\'s own renewal case', function (): void {
        $hrContract = Contract::factory()->create(['employee_id' => $this->w->hr->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-20']);
        $adminContract = Contract::factory()->create(['employee_id' => $this->w->admin->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-20']);
        app(ProcessContractRenewals::class)->handle();
        $hrCase = ContractRenewalCase::query()->where('contract_id', $hrContract->id)->sole();
        $adminCase = ContractRenewalCase::query()->where('contract_id', $adminContract->id)->sole();

        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/contract-renewals/{$hrCase->id}/recommend", [])->assertNotFound(); // before validation; the subject can't even learn it exists
        $this->postJson("/api/v1/contract-renewals/{$adminCase->id}/recommend", ['recommendation' => 'renew'])->assertOk();
        $this->getJson("/api/v1/contract-renewals/{$hrCase->id}")->assertNotFound(); // never sees their own case

        $hrCase->update(['status' => 'decided', 'decision' => 'renew']);
        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/contract-renewals/{$hrCase->id}/inform")->assertNotFound();
    });

    it('generates and archives a numbered non-renewal letter into the employee file', function (): void {
        Storage::fake(UploadEmployeeDocument::DISK);
        $this->seed(HrContentSeeder::class);
        actingAsUser($this->w->hr);
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'not_renew'])->assertOk();
        actingAsUser($this->w->deputy);
        $this->postJson("{$this->url}/decide", ['decision' => 'not_renew', 'note' => 'انتهاء المشروع'])->assertOk();
        actingAsUser($this->w->hr);
        $documentId = $this->postJson("{$this->url}/inform", ['generate_letter' => true])->assertOk()->json('data.letter_document_id');

        $document = EmployeeDocument::query()->findOrFail($documentId);
        expect($document->employee_id)->toBe($this->w->employee->employee_id)
            ->and($document->title)->toContain('CL-2026-0001')
            ->and(Storage::disk(UploadEmployeeDocument::DISK)->get($document->file_path))->toStartWith('%PDF');
    });

    it('never lets the decider be the subject: the CEO decides the Deputy CEO\'s case, the Deputy CEO the CEO\'s', function (): void {
        $ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops);
        $ceoContract = Contract::factory()->create(['employee_id' => $ceo->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-20']);
        $deputyContract = Contract::factory()->create(['employee_id' => $this->w->deputy->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-20']);
        app(ProcessContractRenewals::class)->handle();
        $ceoCase = ContractRenewalCase::query()->where('contract_id', $ceoContract->id)->sole();
        $deputyCase = ContractRenewalCase::query()->where('contract_id', $deputyContract->id)->sole();
        $ceoCase->update(['status' => 'awaiting_decision', 'hr_recommendation' => 'renew']);
        $deputyCase->update(['status' => 'awaiting_decision', 'hr_recommendation' => 'renew']);

        // The deputy's case: only the CEO (the deputy is the subject; HR never decides).
        actingAsUser($this->w->deputy); // the subject: the case doesn't exist for them
        $this->postJson("/api/v1/contract-renewals/{$deputyCase->id}/decide", [])->assertNotFound(); // before validation
        $this->getJson("/api/v1/contract-renewals/{$deputyCase->id}")->assertNotFound();
        actingAsUser($this->w->hr); // sees it, never decides
        $this->postJson("/api/v1/contract-renewals/{$deputyCase->id}/decide", [])->assertForbidden();
        actingAsUser($this->w->deputy);
        expect(collect($this->getJson('/api/v1/contract-renewals')->assertOk()->json('data.*.id')))->not->toContain($deputyCase->id)->toContain($ceoCase->id);

        actingAsUser($ceo);
        expect($this->getJson('/api/v1/contract-renewals')->assertOk()->json('data.*.id'))->toBe([$deputyCase->id]); // only what the CEO decides
        $this->postJson("/api/v1/contract-renewals/{$deputyCase->id}/decide", ['decision' => 'renew'])->assertOk();

        // The CEO's case: the CEO is the subject → 403; the Deputy CEO decides.
        $this->postJson("/api/v1/contract-renewals/{$ceoCase->id}/decide", ['decision' => 'renew'])->assertNotFound();
        $this->getJson("/api/v1/contract-renewals/{$ceoCase->id}")->assertNotFound();
        actingAsUser($this->w->deputy);
        $this->postJson("/api/v1/contract-renewals/{$ceoCase->id}/decide", ['decision' => 'not_renew'])->assertOk();

        // Notifications follow the same rule: the deputy's case went to the CEO, never to the deputy.
        expect(DatabaseNotification::query()->where('type', 'contract_renewal.opened')->where('data->subject_id', $deputyCase->id)->pluck('notifiable_id')->all())
            ->toContain($ceo->id)->not->toContain($this->w->deputy->id)
            ->and(DatabaseNotification::query()->where('data->subject_id', $ceoCase->id)->pluck('notifiable_id')->all())->not->toContain($ceo->id);
    });

    it('re-checks the decider on the locked case (the action refuses the subject too)', function (): void {
        $this->case->update(['status' => 'awaiting_decision', 'hr_recommendation' => 'renew', 'employee_id' => $this->w->deputy->employee_id]);

        expect(fn () => app(DecideRenewal::class)->handle($this->case, $this->w->deputy, 'renew', null))->toThrow(AuthorizationException::class)
            ->and(fn () => app(DecideRenewal::class)->handle($this->case, $this->w->hr, 'renew', null))->toThrow(AuthorizationException::class)
            ->and($this->case->refresh()->status->value)->toBe('awaiting_decision');
    });

    it('audits every decision with actor, case and decision, never the note text', function (): void {
        actingAsUser($this->w->hr);
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew', 'notes' => 'سري: وضع صحي'])->assertOk();
        actingAsUser($this->w->deputy);
        $this->postJson("{$this->url}/decide", ['decision' => 'not_renew', 'note' => 'سري: سبب خاص'])->assertOk();

        $entry = AuditLog::query()->where('subject_type', 'contract_renewal_case')->where('subject_id', $this->case->id)
            ->where('actor_user_id', $this->w->deputy->id)->orderByDesc('occurred_at')->orderByDesc('id')->firstOrFail();

        expect($entry->new_values)->toMatchArray(['decision' => 'not_renew', 'status' => 'decided', 'decided_by_user_id' => $this->w->deputy->id])
            ->and(json_encode(AuditLog::query()->where('subject_id', $this->case->id)->get()->toArray(), JSON_UNESCAPED_UNICODE))->not->toContain('سري');
    });

    it('reminds HR daily once informing is late (V13) and tells the Deputy CEO once', function (): void {
        $this->case->update(['status' => 'decided', 'decision' => 'renew', 'decided_at' => '2026-12-01 10:00:00', 'decided_by_user_id' => $this->w->deputy->id]);
        $job = app(ProcessContractRenewals::class);

        $this->travelTo('2026-12-03 06:00:00'); // = due date (Wed + Thu)
        expect($job->handle()['reminded'])->toBe(0);
        foreach (['2026-12-05', '2026-12-06'] as $day) { // Saturday, Sunday (Friday off)
            $this->travelTo("{$day} 06:00:00");
            expect($job->handle()['reminded'])->toBe(1);
        }

        expect(DatabaseNotification::query()->where('type', 'contract_renewal.remind_inform')->where('notifiable_id', $this->w->hr->id)->count())->toBe(2)
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.inform_overdue')->where('notifiable_id', $this->w->deputy->id)->count())->toBe(1)
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.remind_inform')->where('notifiable_id', $this->w->deputy->id)->exists())->toBeFalse();

        app(Settings::class)->set('contract_renewal_inform_working_days', 5);
        expect(app(ProcessContractRenewals::class)->informDueOn($this->case->refresh())->toDateString())->toBe('2026-12-07');
    });
});

describe('V20: a vacant decision seat', function (): void {
    beforeEach(function (): void {
        $this->case = openRenewalCase();
        $this->case->update(['status' => 'awaiting_decision', 'hr_recommendation' => 'renew']);
        $this->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops);
    });

    it('keeps an ordinary case pending when no Deputy CEO is active: the CEO can\'t take it, HR is told the seat is vacant', function (): void {
        $this->w->deputy->forceFill(['is_active' => false])->save();

        actingAsUser($this->ceo); // not their seat: the case doesn't exist for them
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertNotFound();
        $this->getJson("/api/v1/contract-renewals/{$this->case->id}")->assertNotFound();

        foreach (['2026-12-08', '2026-12-09'] as $day) {
            $this->travelTo("{$day} 06:00:00");
            app(ProcessContractRenewals::class)->handle();
        }

        expect($this->case->refresh()->status->value)->toBe('awaiting_decision')
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.decision_seat_vacant')->where('notifiable_id', $this->w->hr->id)->count())->toBe(2)
            ->and(DatabaseNotification::query()->where('notifiable_id', $this->ceo->id)->where('data->subject_id', $this->case->id)->exists())->toBeFalse();
    });

    it('keeps a Deputy CEO\'s case pending when no CEO is active: the deputy (subject) can never take it', function (): void {
        $this->case->update(['employee_id' => $this->w->deputy->employee_id]);
        $this->ceo->forceFill(['is_active' => false])->save();

        actingAsUser($this->w->deputy);
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertNotFound();
        $this->travelTo('2026-12-08 06:00:00');
        app(ProcessContractRenewals::class)->handle();

        expect($this->case->refresh()->status->value)->toBe('awaiting_decision')
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.decision_seat_vacant')->where('notifiable_id', $this->w->hr->id)->exists())->toBeTrue();
    });

    it('never lets a delegate decide a renewal', function (): void {
        Delegation::factory()->create([
            'delegator_employee_id' => $this->w->deputy->employee_id,
            'delegate_employee_id' => $this->w->colleague->employee_id,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-12-31',
        ]);

        actingAsUser($this->w->colleague);
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertNotFound();
        expect($this->case->refresh()->status->value)->toBe('awaiting_decision');
    });

    it('tells the new holder once, content-free, about the cases waiting when the seat is filled', function (): void {
        $this->w->deputy->removeRole('deputy_ceo'); // the seat becomes vacant
        $newDeputy = moveUserToDepartment(userWithRoleList(Role::DeputyCeo), $this->w->ops);

        event(new ProtectedRolesChanged($newDeputy->id, ['deputy_ceo'], [], null));
        event(new ProtectedRolesChanged($newDeputy->id, ['deputy_ceo'], [], null)); // idempotent

        $told = DatabaseNotification::query()->where('notifiable_id', $newDeputy->id)->where('type', 'contract_renewal.seat_waiting')->get();
        expect($told)->toHaveCount(1)
            ->and($told[0]->data['body'])->not->toContain($this->w->employee->employee->full_name_ar)
            ->and($told[0]->data['url_path'])->toBe('/contract-renewals?status=awaiting_decision');

        // A CEO filled while a Deputy CEO's case waits; a role that decides nothing gets nothing.
        $this->case->update(['employee_id' => $newDeputy->employee_id]);
        event(new ProtectedRolesChanged($this->ceo->id, ['ceo'], [], null));
        event(new ProtectedRolesChanged($this->w->hr->id, ['hr'], [], null));

        expect(DatabaseNotification::query()->where('notifiable_id', $this->ceo->id)->where('type', 'contract_renewal.seat_waiting')->count())->toBe(1)
            ->and(DatabaseNotification::query()->where('notifiable_id', $this->w->hr->id)->where('type', 'contract_renewal.seat_waiting')->exists())->toBeFalse();
    });

    it('never lets HR decide, even if the hr role were given contracts.renewals.decide (V18)', function (): void {
        Spatie\Permission\Models\Role::findByName('hr')->givePermissionTo('contracts.renewals.decide');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertForbidden();
        expect($this->case->refresh()->status->value)->toBe('awaiting_decision');
    });

    it('lets only the Deputy CEO seat holder decide a case about the CEO, not another decide-permission holder', function (): void {
        $this->case->update(['employee_id' => $this->ceo->employee_id]);
        $other = moveUserToDepartment(userWithRoleList(), $this->w->ops);
        $other->givePermissionTo('contracts.renewals.decide');

        actingAsUser($other);
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertNotFound();
        expect($this->getJson('/api/v1/contract-renewals')->assertOk()->json('data'))->toBe([]);

        actingAsUser($this->w->deputy);
        $this->postJson("/api/v1/contract-renewals/{$this->case->id}/decide", ['decision' => 'renew'])->assertOk();
    });
});
