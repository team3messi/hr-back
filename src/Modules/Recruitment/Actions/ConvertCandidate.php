<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAudit;
use Modules\Shared\Enums\AuditAction;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * R6: HR converts an ACCEPTED candidate ONCE through the existing employee creation (CreateEmployee: the employee,
 * its first job period and its login account), pre-filled with the candidate's Arabic name, hiring department, phone
 * and (when not sent) job title. The candidate row is locked, so a second or racing convert gets 409 and creates
 * nothing; the candidate then links to the employee and is read-only. Nothing onboarding-related starts.
 */
final readonly class ConvertCandidate
{
    public function __construct(private CreateEmployee $createEmployee, private CandidateAudit $audit) {}

    /**
     * @param  array<string, mixed>  $fields  validated ConvertCandidateRequest fields
     * @return array{employee: Employee, user: User, temporary_password: string}
     */
    public function handle(Candidate $candidate, array $fields, User $actor): array
    {
        return DB::transaction(function () use ($candidate, $fields, $actor): array {
            $locked = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);

            if ($locked->converted_employee_id !== null) {
                throw new ConflictHttpException(__('recruitment.already_converted'));
            }

            if ($locked->purged_at !== null || $locked->stage !== CandidateStage::Accepted) {
                throw ValidationException::withMessages(['candidate' => __('recruitment.convert_accepted_only')]);
            }

            $jobTitle = $fields['job_title_id'] ?? $locked->job_title_id;

            if ($jobTitle === null) {
                throw ValidationException::withMessages(['job_title_id' => __('validation.required', ['attribute' => 'job_title_id'])]);
            }

            $result = $this->createEmployee->handle([
                ...$fields,
                'full_name_ar' => (string) $locked->full_name,
                'department_id' => $locked->department_id,
                'job_title_id' => $jobTitle,
                'phone' => $locked->phone,
            ]);

            $original = $locked->getAttributes();
            $locked->update(['converted_employee_id' => $result['employee']->id]);
            $this->audit->updated($locked, $original, $actor->id, AuditAction::CandidateConverted);

            return ['employee' => $result['employee'], 'user' => $result['user'], 'temporary_password' => $result['temporary_password']];
        });
    }
}
