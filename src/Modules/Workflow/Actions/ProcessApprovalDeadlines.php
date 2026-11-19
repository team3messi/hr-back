<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * Scheduled every 15 minutes (workflow:process-deadlines): escalates overdue department-manager steps (E9),
 * then sends due reminders (R17, D11). Each step is handled in its own transaction with SKIP LOCKED (a step
 * being decided at the same moment is picked up by the next run), and a failing step is reported without
 * stopping the others.
 */
final readonly class ProcessApprovalDeadlines
{
    public function __construct(private ApprovalEngine $engine) {}

    /** @return array{reminded: int, escalated: int, failed: int} */
    public function handle(): array
    {
        $counts = ['reminded' => 0, 'escalated' => 0, 'failed' => 0];

        $dueEscalations = ApprovalInstanceStep::query()
            ->where('status', StepStatus::Pending)
            ->where('approver_kind', ApproverKind::DepartmentManager)
            ->whereNotNull('assigned_employee_id')
            ->where('escalate_at', '<=', now())
            ->orderBy('escalate_at')
            ->pluck('id');

        foreach ($dueEscalations as $stepId) {
            $this->attempt(fn (): bool => $this->engine->escalate($stepId), 'escalated', $counts);
        }

        $dueReminders = ApprovalInstanceStep::query()
            ->where('status', StepStatus::Pending)
            ->whereNull('reminded_at')
            ->where('remind_at', '<=', now())
            ->orderBy('remind_at')
            ->pluck('id');

        foreach ($dueReminders as $stepId) {
            $this->attempt(fn (): bool => $this->engine->remind($stepId), 'reminded', $counts);
        }

        return $counts;
    }

    /**
     * @param  callable(): bool  $operation
     * @param  'reminded'|'escalated'  $key
     * @param  array{reminded: int, escalated: int, failed: int}  $counts
     */
    private function attempt(callable $operation, string $key, array &$counts): void
    {
        try {
            $counts[$key] += $operation() ? 1 : 0;
        } catch (Throwable $e) {
            report($e);
            $counts['failed']++;
        }
    }
}
