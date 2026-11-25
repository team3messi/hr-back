<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (final security review, part A, 2026-11-25; severity LOW). Rule A.18 / M-1 ("404 for records
 * the viewer may not see ... on every route (show, actions, sub-resources, files)"). Commit 9d2f75d moved the GETs to
 * 404, but the ACTIONS on the same hidden records still answer 403 for a hidden record and 404 for an unknown id, so
 * a refusal confirms the record exists. Probed with a colleague who cannot open the request (its show answers 404):
 *  - POST memos/{id}/withdraw (MemoController::withdraw, abort_unless(..., 403));
 *  - POST administrative-needs/{id}/withdraw (WithdrawAdministrativeNeedRequest::authorize → 403);
 *  - POST approval-steps/{id}/approve and /reject on the hidden request's step (ApproveStepRequest / RejectStepRequest
 *    authorize → 403).
 * Same shape (not probed here): leave-requests withdraw / cancel / shorten / attachments, attendance/corrections
 * withdraw, item-requests actions, handovers acknowledge.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Memos\Models\Memo;
use Modules\Workflow\Enums\StepStatus;

require_once dirname(__DIR__, 2).'/Feature/Requests/needs_helpers.php';

beforeEach(function (): void {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = needsWorld();
});

/** Status for the hidden record and for an unknown id on the same route (as $user). */
function ra2Pair(object $user, string $hiddenUrl, string $unknownUrl, array $body = []): array
{
    actingAsUser($user);
    $hidden = test()->postJson($hiddenUrl, $body);
    $unknown = test()->postJson($unknownUrl, $body);

    return [$hidden->status(), $unknown->status()];
}

it('RA-2: withdrawing a hidden memo answers 404 like an unknown id', function (): void {
    actingAsUser($this->w->employee);
    $r = test()->postJson('/api/v1/memos', ['subject' => 'مطالعة', 'body' => 'نص المطالعة', 'type' => 'problem']);
    expect($r->status())->toBe(201, 'setup: memo not created '.$r->status());
    $id = $r->json('data.id');

    actingAsUser($this->w->colleague);
    expect(test()->getJson("/api/v1/memos/{$id}")->status())->toBe(404, 'setup: the memo is not hidden from the colleague');

    [$hidden, $unknown] = ra2Pair($this->w->colleague, "/api/v1/memos/{$id}/withdraw", '/api/v1/memos/'.Str::uuid7()->toString().'/withdraw');
    expect($unknown)->toBe(404)
        ->and($hidden)->toBe(404, "RA-2: withdraw of a hidden memo answered {$hidden}, an unknown id 404: existence leaks");
    expect(Memo::query()->findOrFail($id)->status->value)->not->toBe('cancelled');
});

it('RA-2: withdrawing a hidden administrative need answers 404 like an unknown id', function (): void {
    $need = submitNeed($this->w->employee);

    actingAsUser($this->w->colleague);
    expect(test()->getJson("/api/v1/administrative-needs/{$need->id}")->status())->toBe(404, 'setup: the need is not hidden from the colleague');

    [$hidden, $unknown] = ra2Pair($this->w->colleague, "/api/v1/administrative-needs/{$need->id}/withdraw", '/api/v1/administrative-needs/'.Str::uuid7()->toString().'/withdraw');
    expect($unknown)->toBe(404)
        ->and($hidden)->toBe(404, "RA-2: withdraw of a hidden need answered {$hidden}, an unknown id 404: existence leaks");
    expect($need->refresh()->status->value)->toBe('pending');
});

it('RA-2: deciding a step of a hidden request answers 404 like an unknown step', function (string $action): void {
    $need = submitNeed($this->w->employee);
    $step = approvalInstanceOfNeed($need)->steps()->where('status', StepStatus::Pending)->firstOrFail();

    actingAsUser($this->w->colleague);
    expect(test()->getJson("/api/v1/administrative-needs/{$need->id}")->status())->toBe(404, 'setup: the need is not hidden from the colleague');

    [$hidden, $unknown] = ra2Pair($this->w->colleague, "/api/v1/approval-steps/{$step->id}/{$action}", '/api/v1/approval-steps/'.Str::uuid7()->toString()."/{$action}", ['reason' => 'x']);
    expect($unknown)->toBe(404)
        ->and($hidden)->toBe(404, "RA-2: {$action} on a step of a hidden request answered {$hidden}, an unknown step 404: existence leaks");
    expect($step->refresh()->status)->toBe(StepStatus::Pending);
})->with(['approve', 'reject']);
