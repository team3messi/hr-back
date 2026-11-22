<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Employees\Policies\TerminationRequestAccess;
use Modules\Employees\Services\CaseSalary;
use Modules\Identity\Models\User;

/**
 * approve | reject | cancel on a termination request. Invisible requests (incl. one about the viewer) → 404;
 * visible but not the viewer's to act on → 403. Authorization runs before validation.
 */
final class TerminationRequestActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $termination = $this->route('terminationRequest');

        if (! $user instanceof User || ! $termination instanceof EmployeeTerminationRequest) {
            return false;
        }

        abort_unless(TerminationRequestAccess::maySee($user, $termination), 404);

        return match ($this->action()) {
            'cancel' => $termination->requested_by_user_id === $user->id,
            default => DecideTerminationRequest::mayDecide($user, $termination),
        };
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return match ($this->action()) {
            'reject' => ['note' => ['required', 'string', 'max:2000']],
            'approve' => ['note' => ['sometimes', 'nullable', 'string', 'max:2000']],
            default => [],
        };
    }

    private function action(): string
    {
        return (string) str($this->route()?->getName() ?? '')->afterLast('.');
    }

    /**
     * M-6: a termination case's free text never carries the employee's salary figure.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $text = $this->input('note');
            $employeeId = $this->route('terminationRequest') instanceof EmployeeTerminationRequest ? $this->route('terminationRequest')->employee_id : null;

            if (is_string($text) && $employeeId !== null && app(CaseSalary::class)->mentions($text, [app(CaseSalary::class)->current($employeeId)])) {
                $validator->errors()->add('note', __('employees.salary_in_note'));
            }
        }];
    }
}
