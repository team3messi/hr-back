<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Actions\ApproveScheduleOverride;
use Modules\Calendar\Actions\DiscardPendingScheduleOverride;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\ScheduleOverrideTarget;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin ScheduleOverride */
final class ScheduleOverrideResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['requestedBy.employee', 'approvedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $viewer = $request->user();
        $gate = $viewer instanceof User ? Gate::forUser($viewer) : null;
        $pending = $viewer instanceof User && $this->resource->exists && ApproveScheduleOverride::hasPendingPart($this->resource);

        return [
            'id' => $this->id,
            /** F3 (list rows, M-2): true ⇔ PATCH | DELETE schedule-overrides/{id} or POST …/approve | reject | withdraw answers 2xx now. */
            'abilities' => [
                'update' => $gate !== null && $gate->allows('update', $this->resource),
                'delete' => $gate !== null && $gate->allows('delete', $this->resource),
                // ApproveScheduleOverride: pending, never by its requester (H-31 / H-32).
                'approve' => $pending && ApproveScheduleOverride::mayApprove($viewer, $this->resource),
                'reject' => $pending && DiscardPendingScheduleOverride::may($viewer, $this->resource, DiscardPendingScheduleOverride::REJECT),
                'withdraw' => $pending && DiscardPendingScheduleOverride::may($viewer, $this->resource, DiscardPendingScheduleOverride::WITHDRAW),
            ],
            /** Name in the request locale (falls back to Arabic). */
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'work_schedule_id' => $this->work_schedule_id,
            'work_schedule' => $this->whenLoaded('schedule', fn (): array => ['id' => $this->schedule->id, 'name' => $this->schedule->name]),
            /** Y-m-d */
            'starts_on' => $this->starts_on->toDateString(),
            /** Y-m-d */
            'ends_on' => $this->ends_on->toDateString(),
            'applies_to_everyone' => $this->applies_to_everyone,
            /** H-31 / H-32: pending (an override covering past dates, waiting for a second person: not applied) | approved. */
            'approval_status' => $this->approval_status,
            /** H-32 delete: a deletion waits for a second person (POST …/approve); the override still applies meanwhile. */
            'deletion_pending' => $this->resource->isDeletionPending(),
            /** H-32 edit: a proposed edit of this applied override waits for a second person (POST …/approve); the version above still applies. */
            'changes_pending' => $this->resource->hasPendingChanges(),
            /** The proposed version (null when nothing waits). */
            'pending_changes' => $this->resource->pending_changes,
            'requested_by_user_id' => $this->requested_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'requested_by' => Summaries::user($this->resource->requestedBy, self::viewerOf($request)),
            'approved_by_user_id' => $this->approved_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'approved_by' => Summaries::user($this->resource->approvedBy, self::viewerOf($request)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            /**
             * Targeted departments (each covers its whole subtree). Empty when applies_to_everyone.
             *
             * @var list<array{id: string, name: string}>
             */
            'departments' => $this->whenLoaded('targets', fn (): array => $this->targets
                ->filter(fn (ScheduleOverrideTarget $target): bool => $target->department !== null)
                ->map(fn (ScheduleOverrideTarget $target): array => ['id' => $target->department?->id, 'name' => $target->department?->name])
                ->values()->all()),
            /**
             * Targeted employees. Empty when applies_to_everyone.
             *
             * @var list<array{id: string, employee_number: string, full_name_ar: string, full_name_en: string|null}>
             */
            'employees' => $this->whenLoaded('targets', fn (): array => $this->targets
                ->filter(fn (ScheduleOverrideTarget $target): bool => $target->employee !== null)
                ->map(fn (ScheduleOverrideTarget $target): array => [
                    'id' => $target->employee?->id,
                    'employee_number' => $target->employee?->employee_number,
                    'full_name_ar' => $target->employee?->full_name_ar,
                    'full_name_en' => $target->employee?->full_name_en,
                ])
                ->values()->all()),
        ];
    }
}
