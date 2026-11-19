<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Events\InstanceRejected;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepDecided;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Services\ApprovalEngine;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = World::build();
    $this->instance = World::submit($this->w->employee);
    $this->managerUser = World::user($this->w->manager);
});

it('approves step by step, calls onFinalApproval once and dispatches the events', function () {
    Event::fake([StepDecided::class, StepActivated::class, InstanceApproved::class]);

    $after = World::engine()->approve($this->instance->steps[0], $this->managerUser, 'OK from me');

    expect($after->status)->toBe(InstanceStatus::Pending)
        ->and($after->current_position)->toBe(2)
        ->and($after->steps[0]->status)->toBe(StepStatus::Approved)
        ->and($after->steps[0]->decided_by_user_id)->toBe($this->managerUser->id)
        ->and($after->steps[0]->note)->toBe('OK from me')
        ->and($after->steps[1]->status)->toBe(StepStatus::Pending)
        ->and(TestRequest::$hooks)->toBe([]);

    $final = World::engine()->approve($after->steps[1], $this->w->admin);

    expect($final->status)->toBe(InstanceStatus::Approved)
        ->and($final->finished_at)->not->toBeNull()
        ->and($final->current_position)->toBeNull()
        ->and(TestRequest::$hooks)->toBe([['hook' => 'approved', 'instance_id' => $final->id]])
        ->and(TestRequest::query()->sole()->status)->toBe('approved');

    Event::assertDispatchedTimes(StepDecided::class, 2);
    Event::assertDispatched(InstanceApproved::class, fn (InstanceApproved $e) => $e->instanceId === $final->id);
});

it('writes every decision to the audit log', function () {
    World::engine()->approve($this->instance->steps[0], $this->managerUser);

    $entry = AuditLog::query()->where('action', AuditAction::ApprovalDecided)->sole();
    expect($entry->actor_user_id)->toBe($this->managerUser->id)
        ->and($entry->subject_id)->toBe($this->instance->id)
        ->and($entry->meta)->toMatchArray(['position' => 1, 'decision' => 'approved', 'request_type' => 'administrative_need']);
});

it('rejects with a required reason and ends the request (D2)', function () {
    Event::fake([InstanceRejected::class]);

    expect(fn () => World::engine()->reject($this->instance->steps[0], $this->managerUser, '  '))->toThrow(ValidationException::class);

    $after = World::engine()->reject($this->instance->steps[0], $this->managerUser, 'Not now');

    expect($after->status)->toBe(InstanceStatus::Rejected)
        ->and($after->steps[0]->status)->toBe(StepStatus::Rejected)
        ->and($after->steps[0]->note)->toBe('Not now')
        ->and($after->steps[1]->status)->toBe(StepStatus::Skipped)
        ->and($after->steps[1]->skip_reason)->toBe('rejected')
        ->and(TestRequest::$hooks[0]['hook'])->toBe('rejected');

    Event::assertDispatched(InstanceRejected::class);
});

it('refuses a second decision on the same step (422)', function () {
    World::engine()->approve($this->instance->steps[0], $this->managerUser);

    expect(fn () => World::engine()->approve($this->instance->steps[0], $this->managerUser))
        ->toThrow(ValidationException::class, __('workflow.step_not_pending'));
    expect(fn () => World::engine()->reject($this->instance->steps[0], $this->managerUser, 'late'))
        ->toThrow(ValidationException::class, __('workflow.step_not_pending'));
});

it('lets only the assigned manager decide a manager step: not HR, Administration, other managers or the requester', function (string $who) {
    $user = match ($who) {
        'hr' => $this->w->hr,
        'administration' => $this->w->admin,
        'top manager' => World::user($this->w->topManager),
        'requester' => World::user($this->w->employee),
    };

    expect(fn () => World::engine()->approve($this->instance->steps[0], $user))->toThrow(AuthorizationException::class);
})->with(['hr', 'administration', 'top manager', 'requester']);

it('never lets the requester decide their own request, even with the step role (D3)', function () {
    World::user($this->w->employee)->assignRole('administration');
    $after = World::engine()->approve($this->instance->steps[0], $this->managerUser);

    expect(fn () => World::engine()->approve($after->steps[1], World::user($this->w->employee)))->toThrow(AuthorizationException::class);
});

it('lets the delegate decide on behalf of the manager, and the manager can still act (R18)', function () {
    $delegate = World::employee($this->w->it);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-20',
    ]);

    $after = World::engine()->approve($this->instance->steps[0], World::user($delegate));

    expect($after->steps[0]->decided_by_user_id)->toBe(World::user($delegate)->id)
        ->and($after->steps[0]->on_behalf_of_employee_id)->toBe($this->w->manager->id)
        ->and(ApprovalEvent::query()->where('type', 'approved')->sole()->on_behalf_of_employee_id)->toBe($this->w->manager->id);

    $second = World::submit($this->w->employee);
    expect(World::engine()->approve($second->steps[0], $this->managerUser)->steps[0]->on_behalf_of_employee_id)->toBeNull();
});

it('refuses a delegate outside the delegation dates or after revocation', function (string $case) {
    $delegate = World::employee($this->w->it);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => $case === 'future' ? '2026-11-22' : '2026-11-10',
        'ends_on' => $case === 'ended' ? '2026-11-18' : '2026-11-30',
        'revoked_at' => $case === 'revoked' ? now() : null,
    ]);

    expect(fn () => World::engine()->approve($this->instance->steps[0], World::user($delegate)))->toThrow(AuthorizationException::class);
})->with(['future', 'ended', 'revoked']);

it('cancels a pending or approved request and calls onCancelled; not a finished one', function () {
    Event::fake([InstanceCancelled::class]);

    $cancelled = World::engine()->cancel($this->instance, World::user($this->w->employee), 'Changed my mind');

    expect($cancelled->status)->toBe(InstanceStatus::Cancelled)
        ->and($cancelled->cancel_reason)->toBe('Changed my mind')
        ->and($cancelled->cancelled_by_user_id)->toBe(World::user($this->w->employee)->id)
        ->and($cancelled->steps->pluck('status')->all())->toBe([StepStatus::Skipped, StepStatus::Skipped])
        ->and($cancelled->steps->pluck('skip_reason')->all())->toBe(['cancelled', 'cancelled'])
        ->and(TestRequest::$hooks[0]['hook'])->toBe('cancelled');
    Event::assertDispatched(InstanceCancelled::class);

    expect(fn () => World::engine()->cancel($cancelled, null))->toThrow(ValidationException::class, __('workflow.not_cancellable'));

    $approved = World::submit($this->w->employee);
    $approved = World::engine()->approve($approved->steps[0], $this->managerUser);
    $approved = World::engine()->approve($approved->steps[1], $this->w->admin);
    expect(World::engine()->cancel($approved, $this->w->hr)->status)->toBe(InstanceStatus::Cancelled);
});

it('dispatches events only after the transaction commits, never after a rollback', function () {
    Event::fake([StepDecided::class]);

    try {
        DB::transaction(function () {
            World::engine()->approve($this->instance->steps[0], $this->managerUser);
            Event::assertNotDispatched(StepDecided::class);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(StepDecided::class);
    expect($this->instance->steps()->first()?->status)->toBe(StepStatus::Pending);
});

it('keeps the timeline append-only', function () {
    $event = ApprovalEvent::query()->firstOrFail();

    expect(fn () => DB::table('approval_events')->where('id', $event->id)->update(['note' => 'x']))
        ->toThrow(QueryException::class);
});

describe('withdraw()', function () {
    it('withdraws a pending request: cancelled, open steps skipped, onCancelled called, event marked withdrawn', function () {
        Event::fake([InstanceCancelled::class]);

        $withdrawn = World::engine()->withdraw($this->instance, World::user($this->w->employee), 'No longer needed');

        expect($withdrawn->status)->toBe(InstanceStatus::Cancelled)
            ->and($withdrawn->cancel_reason)->toBe('No longer needed')
            ->and($withdrawn->steps->pluck('status')->all())->toBe([StepStatus::Skipped, StepStatus::Skipped])
            ->and(TestRequest::$hooks)->toBe([['hook' => 'cancelled', 'instance_id' => $withdrawn->id]])
            ->and(ApprovalEvent::query()->where('type', 'cancelled')->sole()->meta)->toBe(['mode' => 'withdrawn']);
        Event::assertDispatched(InstanceCancelled::class);
    });

    it('refuses (422) once the request was approved meanwhile, and changes nothing (race with the final approval)', function () {
        $stale = $this->instance; // loaded while pending, as a withdraw request would hold it

        $after = World::engine()->approve($this->instance->steps[0], $this->managerUser);
        World::engine()->approve($after->steps[1], $this->w->admin);

        expect(fn () => World::engine()->withdraw($stale, World::user($this->w->employee)))
            ->toThrow(ValidationException::class, __('workflow.not_withdrawable'));

        $fresh = $stale->fresh();
        expect($fresh?->status)->toBe(InstanceStatus::Approved)
            ->and($fresh?->cancelled_by_user_id)->toBeNull()
            ->and(TestRequest::$hooks)->toBe([['hook' => 'approved', 'instance_id' => $stale->id]])
            ->and(TestRequest::query()->sole()->status)->toBe('approved')
            ->and(ApprovalEvent::query()->where('type', 'cancelled')->exists())->toBeFalse();
    });

    it('refuses (422) a rejected or already cancelled request', function (string $state) {
        $state === 'rejected'
            ? World::engine()->reject($this->instance->steps[0], $this->managerUser, 'No')
            : World::engine()->withdraw($this->instance, null);

        expect(fn () => World::engine()->withdraw($this->instance, null))
            ->toThrow(ValidationException::class, __('workflow.not_withdrawable'));
    })->with(['rejected', 'cancelled']);

    it('leaves cancel() able to cancel an approved request (R16) and marks it as a cancellation', function () {
        $after = World::engine()->approve($this->instance->steps[0], $this->managerUser);
        $approved = World::engine()->approve($after->steps[1], $this->w->admin);

        expect(World::engine()->cancel($approved, $this->w->hr)->status)->toBe(InstanceStatus::Cancelled)
            ->and(ApprovalEvent::query()->where('type', 'cancelled')->sole()->meta)->toBe(['mode' => 'cancelled']);
    });
});

it('refuses to submit for an inactive (terminated) requester, even on behalf (422)', function () {
    $this->w->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-18']);

    expect(fn () => World::submit($this->w->employee, World::user($this->w->manager)))
        ->toThrow(ValidationException::class, __('workflow.requester_inactive'));

    expect(ApprovalInstance::query()->count())->toBe(1); // only the one from beforeEach
});

describe('complete()', function () {
    it('moves an approved request to completed with a timeline event, once', function () {
        $after = World::engine()->approve($this->instance->steps[0], $this->managerUser);
        $approved = World::engine()->approve($after->steps[1], $this->w->admin);

        World::engine()->complete($approved);
        World::engine()->complete($approved); // no-op

        expect($approved->fresh()?->status)->toBe(InstanceStatus::Completed)
            ->and(ApprovalEvent::query()->where('type', 'completed')->count())->toBe(1)
            ->and(ApprovalEvent::query()->where('type', 'completed')->sole()->actor_user_id)->toBeNull();
    });

    it('refuses (422) a request that is not approved', function (string $state) {
        match ($state) {
            'pending' => null,
            'rejected' => World::engine()->reject($this->instance->steps[0], $this->managerUser, 'No'),
            'cancelled' => World::engine()->withdraw($this->instance, null),
        };

        expect(fn () => World::engine()->complete($this->instance))
            ->toThrow(ValidationException::class, __('workflow.not_completable'));
        expect(ApprovalEvent::query()->where('type', 'completed')->exists())->toBeFalse();
    })->with(['pending', 'rejected', 'cancelled']);
});

describe('recordEvent()', function () {
    it('appends a shortened or refunded event without changing any status', function () {
        $after = World::engine()->approve($this->instance->steps[0], $this->managerUser);
        $approved = World::engine()->approve($after->steps[1], $this->w->admin);

        World::engine()->recordEvent($approved, ApprovalEventType::Shortened, $this->w->hr, 'Back early', ['old_end' => '2026-11-30', 'new_end' => '2026-11-25']);
        World::engine()->recordEvent($approved, ApprovalEventType::Refunded, null, meta: ['dates' => ['2026-11-24'], 'amount' => 1]);

        $shortened = ApprovalEvent::query()->where('type', 'shortened')->sole();
        $refunded = ApprovalEvent::query()->where('type', 'refunded')->sole();

        expect($approved->fresh()?->status)->toBe(InstanceStatus::Approved)
            ->and($shortened->actor_user_id)->toBe($this->w->hr->id)
            ->and($shortened->note)->toBe('Back early')
            ->and($shortened->meta)->toEqual(['old_end' => '2026-11-30', 'new_end' => '2026-11-25'])
            ->and($shortened->approval_instance_step_id)->toBeNull()
            ->and($refunded->actor_user_id)->toBeNull()
            ->and($refunded->meta)->toBe(['dates' => ['2026-11-24'], 'amount' => 1]);
    });

    it('refuses event types the engine records itself', function (ApprovalEventType $type) {
        $before = ApprovalEvent::query()->count();

        expect(fn () => World::engine()->recordEvent($this->instance, $type, null))->toThrow(LogicException::class);
        expect(ApprovalEvent::query()->count())->toBe($before);
    })->with(fn () => array_values(array_filter(
        ApprovalEventType::cases(),
        fn ($type) => ! in_array($type, ApprovalEngine::EXTERNAL_EVENT_TYPES, true),
    )));
});
