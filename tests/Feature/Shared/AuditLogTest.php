<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Contract;
use Modules\Identity\Models\User;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\AuditLogger;

function auditFor(object $model, AuditAction $action): ?AuditLog
{
    return AuditLog::query()
        ->where('subject_id', $model->getKey())
        ->where('action', $action)
        ->latest('occurred_at')
        ->first();
}

it('records model creation with new values', function () {
    $title = JobTitle::factory()->create(['name_ar' => 'محاسب']);

    $entry = auditFor($title, AuditAction::Created);

    expect($entry)->not->toBeNull()
        ->and($entry->subject_type)->toBe($title->getMorphClass())
        ->and($entry->old_values)->toBeNull()
        ->and($entry->new_values['name_ar'])->toBe('محاسب');
});

it('records only the changed attributes with old and new values on update', function () {
    $title = JobTitle::factory()->create(['name_ar' => 'قديم', 'name_en' => 'Old']);

    $title->update(['name_ar' => 'جديد']);

    $entry = auditFor($title, AuditAction::Updated);

    expect($entry->old_values)->toBe(['name_ar' => 'قديم'])
        ->and($entry->new_values)->toBe(['name_ar' => 'جديد']);
});

it('does not record an update when only timestamps change', function () {
    $title = JobTitle::factory()->create();

    $title->touch();

    expect(auditFor($title, AuditAction::Updated))->toBeNull();
});

it('records deletion and restore of soft-deleting models', function () {
    $contract = Contract::factory()->create();

    $contract->delete();
    $contract->restore();

    expect(auditFor($contract, AuditAction::Deleted))->not->toBeNull()
        ->and(auditFor($contract, AuditAction::Restored))->not->toBeNull();
});

it('never writes passwords to the audit log', function () {
    $user = User::factory()->create();
    $user->update(['password' => 'another-secret1']);

    $entries = AuditLog::query()->where('subject_id', $user->id)->get();

    expect($entries)->not->toBeEmpty();
    $entries->each(function (AuditLog $entry) {
        expect($entry->new_values ?? [])->not->toHaveKey('password')
            ->and($entry->old_values ?? [])->not->toHaveKey('password');
    });
});

it('records the acting user, IP address and user agent', function () {
    $actor = User::factory()->create();
    $this->actingAs($actor);

    $entry = app(AuditLogger::class)->record(AuditAction::LoginSucceeded, $actor, meta: ['via' => 'test']);

    expect($entry->actor_user_id)->toBe($actor->id)
        ->and($entry->ip_address)->toBe('127.0.0.1')
        ->and($entry->meta)->toBe(['via' => 'test']);
});

it('rejects updating an audit entry at database level', function () {
    $entry = app(AuditLogger::class)->record(AuditAction::LoginFailed);

    DB::table('audit_logs')->where('id', $entry->id)->update(['action' => 'tampered']);
})->throws(QueryException::class, 'append-only');

it('rejects deleting an audit entry at database level', function () {
    $entry = app(AuditLogger::class)->record(AuditAction::LoginFailed);

    DB::table('audit_logs')->where('id', $entry->id)->delete();
})->throws(QueryException::class, 'append-only');
