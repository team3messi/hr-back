<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Documents\Actions\UploadEmployeeDocument;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Contract;

require_once __DIR__.'/../Requests/w3_needs_helpers.php';

beforeEach(function (): void {
    $this->travelTo('2026-12-01 06:00:00'); // Tuesday
    $this->w = w3NeedsWorld();
    $this->contract = Contract::factory()->create([
        'employee_id' => $this->w->employee->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
    ]);
});

function w3OpenCase(): ContractRenewalCase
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
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.opened')->whereIn('notifiable_id', [$this->w->hr->id, $this->w->admin->id])->count())->toBe(2)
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

    it('reminds HR daily from 2 working days until it recommends (also when overdue), then Administration once overdue', function (): void {
        $case = w3OpenCase();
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
            ->and(DatabaseNotification::query()->where('type', 'contract_renewal.remind_administration')->where('notifiable_id', $this->w->admin->id)->count())->toBe(2);
    });

    it('cancels open cases that no longer need a decision, and stops reminding', function (string $why): void {
        $case = w3OpenCase();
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
        $case = w3OpenCase();
        $case->update(['status' => 'decided']);
        $this->w->employee->employee->update(['status' => EmployeeStatus::Terminated]);

        expect(app(ProcessContractRenewals::class)->handle()['cancelled'])->toBe(0);
    });
});

describe('the decision flow', function (): void {
    beforeEach(function (): void {
        $this->case = w3OpenCase();
        $this->url = "/api/v1/contract-renewals/{$this->case->id}";
    });

    it('keeps managers and employees out', function (): void {
        foreach ([$this->w->manager, $this->w->employee] as $user) {
            w3ActingAs($user);
            $this->getJson('/api/v1/contract-renewals')->assertForbidden();
            $this->getJson($this->url)->assertForbidden();
            $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew'])->assertForbidden();
        }
        w3ActingAs($this->w->admin);
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew'])->assertForbidden();
        w3ActingAs($this->w->hr);
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertForbidden();
    });

    it('runs recommend → decide → inform, linking the new contract and notifying the employee', function (): void {
        w3ActingAs($this->w->admin);
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertUnprocessable(); // no recommendation yet

        w3ActingAs($this->w->hr);
        $this->getJson('/api/v1/contract-renewals?status=awaiting_recommendation')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'bogus'])->assertUnprocessable();
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'renew', 'notes' => 'أداء جيد'])->assertOk()->assertJsonPath('data.status', 'awaiting_decision');
        $this->postJson("{$this->url}/inform")->assertUnprocessable(); // not decided

        w3ActingAs($this->w->admin);
        $this->postJson("{$this->url}/decide", ['decision' => 'renew'])->assertOk()->assertJsonPath('data.status', 'decided');
        $this->postJson("{$this->url}/decide", ['decision' => 'not_renew'])->assertUnprocessable();
        expect(DatabaseNotification::query()->where('type', 'contract_renewal.decided')->where('notifiable_id', $this->w->hr->id)->exists())->toBeTrue();

        $new = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $foreign = Contract::factory()->create(['employee_id' => $this->w->colleague->employee_id]);
        w3ActingAs($this->w->hr);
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

        w3ActingAs($this->w->hr);
        $this->postJson("/api/v1/contract-renewals/{$hrCase->id}/recommend", [])->assertForbidden(); // 403 before validation
        $this->postJson("/api/v1/contract-renewals/{$adminCase->id}/recommend", ['recommendation' => 'renew'])->assertOk();
        w3ActingAs($this->w->admin);
        $this->postJson("/api/v1/contract-renewals/{$adminCase->id}/decide", ['decision' => 'renew'])->assertForbidden();

        $hrCase->update(['status' => 'decided', 'decision' => 'renew']);
        w3ActingAs($this->w->hr);
        $this->postJson("/api/v1/contract-renewals/{$hrCase->id}/inform")->assertForbidden();
    });

    it('generates and archives a numbered non-renewal letter into the employee file', function (): void {
        Storage::fake(UploadEmployeeDocument::DISK);
        $this->seed(HrContentSeeder::class);
        w3ActingAs($this->w->hr);
        $this->postJson("{$this->url}/recommend", ['recommendation' => 'not_renew'])->assertOk();
        w3ActingAs($this->w->admin);
        $this->postJson("{$this->url}/decide", ['decision' => 'not_renew', 'note' => 'انتهاء المشروع'])->assertOk();
        w3ActingAs($this->w->hr);
        $documentId = $this->postJson("{$this->url}/inform", ['generate_letter' => true])->assertOk()->json('data.letter_document_id');

        $document = EmployeeDocument::query()->findOrFail($documentId);
        expect($document->employee_id)->toBe($this->w->employee->employee_id)
            ->and($document->title)->toContain('CL-2026-0001')
            ->and(Storage::disk(UploadEmployeeDocument::DISK)->get($document->file_path))->toStartWith('%PDF');
    });
});
