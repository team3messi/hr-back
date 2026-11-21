<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintFiled;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintParty;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintNumber;
use Modules\Complaints\Services\ComplaintRouter;
use Modules\Complaints\Services\ComplaintSettings;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * Files a complaint for the user's own employee record (CP1: no anonymity, no filing on behalf of someone else).
 * The level is the strictest of the chosen level and the levels forced by the 1–5 accused (frozen at filing, with
 * the routing department = the complainant's department). Numbered with a random reference (CMP-XXXX-XXXX, H-19), due after N working days.
 */
final readonly class FileComplaint
{
    public function __construct(
        private PreviewComplaintLevel $preview,
        private ComplaintRouter $router,
        private ComplaintSettings $settings,
        private WorkCalendar $calendar,
        private ComplaintNumber $numbers,
        private ComplaintAccessLogger $log,
        private ComplaintVisibilityService $visibility,
    ) {}

    /** @param  list<array{type: ComplaintPartyType, id: string}>  $accused */
    public function handle(User $complainant, ComplaintLevel $level, array $accused, string $subject, string $description, ?string $relatedComplaintId = null): Complaint
    {
        $employee = $complainant->employee;

        if ($employee === null || ! $employee->isActive()) {
            throw ValidationException::withMessages(['complainant' => __('complaints.complainant_not_employee')]);
        }

        if ($relatedComplaintId !== null
            && ! Complaint::query()->whereKey($relatedComplaintId)->where('complainant_employee_id', $employee->id)->exists()) {
            throw ValidationException::withMessages(['related_complaint_id' => __('complaints.related_not_own')]);
        }

        $resolved = $this->preview->resolve($employee, $accused);
        $effective = ComplaintLevel::strictest($level, $resolved['minimum_level']);

        $complaint = DB::transaction(function () use ($complainant, $employee, $effective, $resolved, $subject, $description, $relatedComplaintId): Complaint {
            $now = CarbonImmutable::now();

            // Route on an unsaved draft first: the department manager handling it is FROZEN at insert (G-07 / G-40:
            // someone appointed manager later never gains access; the database refuses any later change).
            $draft = new Complaint([
                'complainant_employee_id' => $employee->id,
                'routing_department_id' => $employee->department_id,
                'level' => $effective,
                'minimum_level' => $resolved['minimum_level'],
            ]);
            $draft->setRelation('parties', new EloquentCollection(array_map(function (array $party): ComplaintParty {
                $model = new ComplaintParty($party);
                $model->setRelation('department', $party['department_id'] === null ? null : Department::query()->find($party['department_id']));

                return $model;
            }, $resolved['parties'])));
            $draft->setRelation('routingDepartment', $employee->department);
            $draft->setRelation('complainant', $employee);
            $channel = $this->router->channelFor($draft, $effective);
            $draft->channel = $channel;
            // The department-manager handler (DM channel), or for every other channel the complainant's head at filing
            // (H-27: a confidential complaint stays hidden from that head even after a transfer).
            $routingManager = $channel === ComplaintChannel::DepartmentManager
                ? $this->visibility->routingManager($draft)
                : $this->visibility->walkRoutingManager($draft);

            $complaint = Complaint::query()->create([
                'number' => $this->numbers->next(),
                'complainant_employee_id' => $employee->id,
                'submitted_by_user_id' => $complainant->id,
                'routing_department_id' => $employee->department_id,
                'routing_manager_employee_id' => $routingManager?->id,
                'level' => $effective,
                'minimum_level' => $resolved['minimum_level'],
                'channel' => $channel,
                'status' => ComplaintStatus::Open,
                'subject' => $subject,
                'description' => $description,
                'related_complaint_id' => $relatedComplaintId,
                'submitted_at' => $now,
                'due_at' => $this->dueAt($now),
            ]);

            foreach ($resolved['parties'] as $party) {
                $complaint->parties()->create([...$party, 'created_at' => $now]);
            }

            $complaint->load(['parties.department', 'routingDepartment', 'complainant']);

            $complaint->levelChanges()->create([
                'from_level' => null, 'to_level' => $effective, 'from_channel' => null, 'to_channel' => $channel,
                'actor_user_id' => $complainant->id, 'reason' => 'filed', 'occurred_at' => $now,
            ]);

            $this->log->record($complaint, $complainant, ComplaintAccessAction::Filed);
            ComplaintFiled::dispatch($complaint->id, $complainant->id);

            return $complaint;
        });

        return $complaint;
    }

    private function dueAt(CarbonImmutable $from): CarbonImmutable
    {
        $days = $this->settings->overdueWorkingDays();

        try {
            return $this->calendar->addWorkingDays($from, $days)->setTimeFrom($from);
        } catch (NoWorkingDayFound $e) {
            report($e);

            return $from->addDays($days);
        }
    }
}
