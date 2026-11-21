<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Workflow\Models\ApprovalChain;

require_once __DIR__.'/../Letters/LetterHelpers.php';

/*
| Coverage part 2 (worker 2): missing 422 cases on circulars, memos, approval chains, warnings and thank-you letters.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $this->u = ltrOrg();
});

it('validates a circular', function () {
    ltrAs($this->u['H']);

    $this->postJson('/api/v1/circulars', [])->assertUnprocessable()->assertJsonValidationErrors(['scope', 'title', 'body']);
    $this->postJson('/api/v1/circulars', ['scope' => 'everyone', 'title' => 'x', 'body' => 'y'])->assertUnprocessable()->assertJsonValidationErrors('scope');
    $this->postJson('/api/v1/circulars', ['scope' => 'departments', 'title' => str_repeat('x', 256), 'body' => 'y', 'requires_acknowledgment' => 'maybe'])
        ->assertUnprocessable()->assertJsonValidationErrors(['department_ids', 'title', 'requires_acknowledgment']);
    $this->postJson('/api/v1/circulars', ['scope' => 'departments', 'department_ids' => ['01a1f3cc-0000-7000-8000-000000000000', 'x'], 'title' => 't', 'body' => 'b'])
        ->assertUnprocessable()->assertJsonValidationErrors(['department_ids.0', 'department_ids.1']);
    $this->post('/api/v1/circulars', ['scope' => 'all_employees', 'title' => 't', 'body' => 'b', 'attachments' => [UploadedFile::fake()->create('x.exe', 10)]], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
});

it('validates a memo', function () {
    ltrAs($this->u['E']);

    $this->postJson('/api/v1/memos', [])->assertUnprocessable()->assertJsonValidationErrors(['type', 'subject', 'body']);
    $this->postJson('/api/v1/memos', ['type' => 'complaint', 'subject' => str_repeat('x', 256), 'body' => 'y'])
        ->assertUnprocessable()->assertJsonValidationErrors(['type', 'subject']);
    $this->postJson('/api/v1/memos', ['type' => 'leave', 'subject' => 's', 'body' => 'b'])
        ->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id', 'starts_on']);
    $this->postJson('/api/v1/memos', ['type' => 'leave', 'subject' => 's', 'body' => 'b', 'leave_type_id' => 'x', 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-24', 'starts_at' => '8am'])
        ->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id', 'ends_on', 'starts_at']);
});

it('validates an approval-chain update', function () {
    $this->seed(LeaveSetupSeeder::class);
    $chain = ApprovalChain::query()->firstOrFail();
    ltrAs($this->u['H']);

    $this->patchJson("/api/v1/approval-chains/{$chain->id}", ['name_ar' => '', 'name_en' => str_repeat('x', 256), 'is_active' => 'often'])
        ->assertUnprocessable()->assertJsonValidationErrors(['name_ar', 'name_en', 'is_active']);
    $this->patchJson('/api/v1/approval-chains/01a1f3cc-0000-7000-8000-000000000000', ['is_active' => true])->assertNotFound();

    ltrAs($this->u['A']); // the Deputy CEO
    $this->patchJson("/api/v1/approval-chains/{$chain->id}", ['is_active' => false])->assertForbidden();
});

it('refuses to record a warning case twice (422)', function () {
    ltrAs($this->u['M']);
    $id = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->assertCreated()->json('data.id');

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertOk();
    $this->postJson("/api/v1/warnings/{$id}/record")->assertUnprocessable()->assertJsonValidationErrors('warning');
});

it('refuses to cancel a thank-you letter that is already issued or cancelled (422)', function () {
    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['E']->employee_id, 'subject' => 'شكر', 'reason' => 'x'])->assertCreated()->json('data.id');
    $cancelled = $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['Q']->employee_id, 'subject' => 'شكر', 'reason' => 'y'])->json('data.id');
    $this->postJson("/api/v1/thank-you-letters/{$cancelled}/cancel")->assertOk();
    $this->postJson("/api/v1/thank-you-letters/{$cancelled}/cancel")->assertUnprocessable()->assertJsonValidationErrors('letter');

    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertOk();

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/cancel")->assertUnprocessable()->assertJsonValidationErrors('letter');
});
