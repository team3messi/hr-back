<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\RequestType;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whose decisions (authorized before validation): by default the caller's own. Another user's (`user_id` or
 * `employee_id`): requests.view_all holders (HR, Administration), or a department manager for someone in their
 * subtree. Unknown person → 404; not allowed → 403.
 */
final class ListApprovalDecisionsRequest extends FormRequest
{
    private ?User $decider = null;

    public function authorize(): bool
    {
        $viewer = $this->user();

        if (! $viewer instanceof User) {
            return false;
        }

        $userId = $this->query('user_id');
        $employeeId = $this->query('employee_id');

        if (! is_string($userId) && ! is_string($employeeId)) {
            $this->decider = $viewer;

            return true;
        }

        $target = is_string($userId) ? $this->findUser('id', $userId) : $this->findUser('employee_id', $employeeId);

        if (! $target instanceof User) {
            throw new NotFoundHttpException;
        }

        $this->decider = $target;

        if ($target->id === $viewer->id || $viewer->can(Permission::RequestsViewAll->value)) {
            return true;
        }

        $manager = $viewer->employee;

        return $manager instanceof Employee && $target->employee instanceof Employee && $manager->isManagerOf($target->employee);
    }

    /** A malformed id finds nobody (404), like an unknown one. */
    private function findUser(string $column, mixed $id): ?User
    {
        if (! is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }

        return User::query()->with('employee')->where($column, $id)->first();
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Whose decisions (requests.view_all, or a manager for someone in their subtree). Default: mine. */
            'user_id' => ['sometimes', 'uuid', 'prohibits:employee_id'],
            /** Same as user_id, by the employee record. */
            'employee_id' => ['sometimes', 'uuid'],
            'request_type' => ['sometimes', Rule::enum(RequestType::class)],
            /** approved | rejected */
            'decision' => ['sometimes', Rule::in([ApprovalEventType::Approved->value, ApprovalEventType::Rejected->value])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }

    public function decider(): User
    {
        return $this->decider ?? throw new NotFoundHttpException;
    }

    public function requestType(): ?RequestType
    {
        return $this->filled('request_type') ? RequestType::from($this->string('request_type')->toString()) : null;
    }

    public function decision(): ?ApprovalEventType
    {
        return $this->filled('decision') ? ApprovalEventType::from($this->string('decision')->toString()) : null;
    }

    public function day(string $key): ?CarbonImmutable
    {
        return $this->filled($key) ? CarbonImmutable::createFromFormat('Y-m-d', $this->string($key)->toString(), config('app.timezone'))?->startOfDay() : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
