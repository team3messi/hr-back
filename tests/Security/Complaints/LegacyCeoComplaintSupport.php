<?php

declare(strict_types=1);

/*
 * Test support (security review, 2026-11-24; owner decision V30 (4)). Not a test file.
 * Since V30 a complaint against the CEO can no longer be filed, but those filed before V30 stay with the Deputy until
 * closed. Guards that need "an open complaint accusing the CEO" build one here exactly as FileComplaint wrote it under
 * V2: the complaint (ceo_accused, Deputy channel, the complainant's head frozen as routing manager), the party row
 * (forced ceo_accused / ceo), the "filed" level change, the "filed" access-log row and the ComplaintFiled event.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintFiled;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;

if (! function_exists('secLegacyCeoComplaint')) {
    function secLegacyCeoComplaint(User $complainant, User $ceo): Complaint
    {
        $employee = $complainant->employee ?? throw new LogicException('setup: the complainant has no employee record');

        return DB::transaction(function () use ($complainant, $employee, $ceo): Complaint {
            $now = now()->toImmutable();
            $draft = new Complaint(['complainant_employee_id' => $employee->id, 'routing_department_id' => $employee->department_id]);
            $draft->setRelation('routingDepartment', $employee->department);
            $draft->setRelation('complainant', $employee);
            $routingManager = app(ComplaintVisibilityService::class)->walkRoutingManager($draft);

            $complaint = Complaint::query()->create([
                'number' => 'CMP-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)),
                'complainant_employee_id' => $employee->id,
                'submitted_by_user_id' => $complainant->id,
                'routing_department_id' => $employee->department_id,
                'routing_manager_employee_id' => $routingManager?->id,
                'level' => ComplaintLevel::CeoAccused,
                'minimum_level' => ComplaintLevel::CeoAccused,
                'channel' => ComplaintChannel::DeputyCeo,
                'status' => ComplaintStatus::Open,
                'subject' => 'Subject text',
                'description' => 'Description text',
                'submitted_at' => $now,
                'due_at' => $now->addDays(14),
            ]);
            $complaint->parties()->create([
                'party_type' => 'employee', 'employee_id' => $ceo->employee_id, 'department_id' => null,
                'forced_level' => ComplaintLevel::CeoAccused, 'forced_reason' => 'ceo', 'created_at' => $now,
            ]);
            $complaint->levelChanges()->create([
                'from_level' => null, 'to_level' => ComplaintLevel::CeoAccused, 'from_channel' => null, 'to_channel' => ComplaintChannel::DeputyCeo,
                'actor_user_id' => $complainant->id, 'reason' => 'filed', 'occurred_at' => $now,
            ]);
            app(ComplaintAccessLogger::class)->record($complaint, $complainant, ComplaintAccessAction::Filed);
            ComplaintFiled::dispatch($complaint->id, $complainant->id);

            return $complaint->refresh();
        });
    }
}
