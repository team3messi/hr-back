<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Actions\AssignComplaint;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\DiscloseComplaint;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Shared\Models\AuditLog;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('lets the manager forward a normal complaint to Administration, losing access', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    expect($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::None);

    $c = app(ForwardComplaint::class)->handle($c, $this->w->itManager);

    expect($c->channel)->toBe(ComplaintChannel::Administration)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::Handler)
        ->and($c->levelChanges()->pluck('reason')->all())->toBe(['filed', 'forwarded']);

    expect(fn () => app(ForwardComplaint::class)->handle($c, $this->w->hr))->toThrow(ValidationException::class);
});

it('lets the complainant raise the level; earlier handlers lose access at once; never lower', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    $c = app(RaiseComplaintLevel::class)->handle($c, $this->w->employee, ComplaintLevel::Confidential);

    expect($c->level)->toBe(ComplaintLevel::Confidential)
        ->and($c->channel)->toBe(ComplaintChannel::Administration)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->employee, $c))->toBe(ViewerRole::Complainant);

    expect(fn () => app(RaiseComplaintLevel::class)->handle($c, $this->w->employee, ComplaintLevel::Confidential))
        ->toThrow(ValidationException::class, __('complaints.raise_only'));
});

it('lets a handler raise; refuses the owner channel without the CEO accused', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]); // CF

    expect(fn () => app(RaiseComplaintLevel::class)->handle($c, $this->w->hr, ComplaintLevel::Owner))
        ->toThrow(ValidationException::class, __('complaints.owner_only_ceo'));

    $c = app(RaiseComplaintLevel::class)->handle($c, $this->w->hr, ComplaintLevel::VeryConfidential);

    expect($c->channel)->toBe(ComplaintChannel::Ceo)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::Handler);
});

it('takes, assigns and closes with a required note; a closed complaint never changes again', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]); // CF → hr + admin

    $c = app(TakeComplaint::class)->handle($c, $this->w->hr);
    expect($c->status)->toBe(ComplaintStatus::InProgress)->and($c->handler_user_id)->toBe($this->w->hr->id);

    $c = app(AssignComplaint::class)->handle($c, $this->w->hr, $this->w->admin);
    expect($c->handler_user_id)->toBe($this->w->admin->id);

    expect(fn () => app(AssignComplaint::class)->handle($c, $this->w->admin, $this->w->ceo))
        ->toThrow(ValidationException::class, __('complaints.assignee_not_handler'));
    expect(fn () => app(CloseComplaint::class)->handle($c, $this->w->admin, '  '))
        ->toThrow(ValidationException::class, __('complaints.closing_note_required'));

    $c = app(CloseComplaint::class)->handle($c, $this->w->admin, 'Resolved with both parties');

    expect($c->status)->toBe(ComplaintStatus::Closed)
        ->and($c->closing_note)->toBe('Resolved with both parties')
        ->and($c->closed_by_user_id)->toBe($this->w->admin->id)
        ->and($c->assignments()->whereNull('ended_at')->count())->toBe(0);

    foreach ([
        fn () => app(TakeComplaint::class)->handle($c, $this->w->hr),
        fn () => app(RaiseComplaintLevel::class)->handle($c, $this->w->employee, ComplaintLevel::VeryConfidential),
        fn () => app(CloseComplaint::class)->handle($c, $this->w->hr, 'again'),
    ] as $action) {
        expect($action)->toThrow(ValidationException::class, __('complaints.closed'));
    }
});

it('discloses the outcome only to accused people or the accused\'s manager, after closing', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // N → itManager handles

    expect(fn () => app(DiscloseComplaint::class)->handle($c, $this->w->itManager, [$this->w->colleague->employee_id]))
        ->toThrow(ValidationException::class, __('complaints.disclose_after_closing'));

    $c = app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Talked to both', [$this->w->colleague->employee_id]);

    expect($this->vis->viewerRole($this->w->colleague, $c))->toBe(ViewerRole::Disclosed)
        ->and($this->vis->viewerRole($this->w->opsWorker, $c))->toBe(ViewerRole::None);

    expect(fn () => app(DiscloseComplaint::class)->handle($c, $this->w->itManager, [$this->w->opsWorker->employee_id]))
        ->toThrow(ValidationException::class, __('complaints.disclose_not_allowed'));
});

it('refuses actions to people who can\'t see the complaint (404) or have the wrong role (403)', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    expect(fn () => app(TakeComplaint::class)->handle($c, $this->w->ceo))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(TakeComplaint::class)->handle($c, $this->w->colleague))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(TakeComplaint::class)->handle($c, $this->w->employee))->toThrow(AuthorizationException::class);
});

it('logs every action in the complaint access log and nothing in the general audit log', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    app(TakeComplaint::class)->handle($c, $this->w->itManager);
    app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Done');

    expect(ComplaintAccessLog::query()->where('complaint_id', $c->id)->orderBy('occurred_at')->pluck('action')->map->value->all())
        ->toBe(['filed', 'taken', 'closed'])
        ->and(AuditLog::query()->where('subject_type', 'like', '%Complaint%')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('meta', 'like', '%'.$c->id.'%')->exists())->toBeFalse();
});

it('stores the content encrypted', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Secret outcome');

    $raw = DB::table('complaints')->where('id', $c->id)->first();

    expect($raw->subject)->not->toContain('Subject text')
        ->and($raw->description)->not->toContain('Description text')
        ->and($raw->closing_note)->not->toContain('Secret outcome')
        ->and($c->refresh()->subject)->toBe('Subject text');
});
