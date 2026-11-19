<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * leave:complete (daily): approved requests whose last day has passed become completed (D11), and so does
 * their approval instance ('completed' timeline event).
 */
final readonly class CompleteFinishedLeave
{
    public function __construct(private ApprovalEngine $engine) {}

    /** @return int number of requests completed */
    public function handle(CarbonImmutable $today): int
    {
        $completed = 0;

        LeaveRequest::query()
            ->where('status', LeaveRequestStatus::Approved)
            ->whereDate('ends_on', '<', $today->toDateString())
            ->orderBy('id')
            ->chunkById(100, function ($requests) use (&$completed): void {
                foreach ($requests as $request) {
                    DB::transaction(function () use ($request): void {
                        $request->forceFill(['status' => LeaveRequestStatus::Completed])->save();
                        $instance = $request->approvalInstance;

                        if ($instance instanceof ApprovalInstance) {
                            $this->engine->complete($instance);
                        }
                    });
                    $completed++;
                }
            });

        return $completed;
    }
}
