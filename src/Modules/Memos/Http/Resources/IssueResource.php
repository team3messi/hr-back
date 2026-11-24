<?php

declare(strict_types=1);

namespace Modules\Memos\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Models\Issue;
use Modules\Memos\Services\MemoAbilities;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin Issue */
final class IssueResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['handledBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            /** F3: true ⇔ POST issues/{id}/status answers 2xx now (with an allowed next status). */
            'abilities' => MemoAbilities::forIssue($request->user() instanceof User ? $request->user() : null, $this->resource),
            'number' => $this->number,
            'reporter' => $this->whenLoaded('reporter', fn (): array => ['id' => $this->reporter->id, 'name' => $this->reporter->translatedName()]),
            'memo_id' => $this->memo_id,
            'title' => $this->title,
            'description' => $this->description,
            /** open | in_progress | resolved | closed */
            'status' => $this->status,
            'status_note' => $this->status_note,
            'handled_by_user_id' => $this->handled_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'handled_by' => Summaries::user($this->resource->handledBy, self::viewerOf($request)),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'history' => $this->whenLoaded('statusChanges', fn () => self::history($this->resource, self::viewerOf($request))),
        ];
    }

    /**
     * The status changes, oldest first (a typed method, so the OpenAPI document gets the item shape).
     *
     * @return list<array{from_status: IssueStatus|null, to_status: IssueStatus, note: string|null, changed_by_user_id: string|null, changed_by: array{id: string, name: string}|null, occurred_at: string}>
     */
    private static function history(Issue $issue, ?User $viewer): array
    {
        $rows = [];
        $issue->statusChanges->loadMissing('changedBy.employee'); // one query, only where the history is shown

        foreach ($issue->statusChanges as $c) {
            $rows[] = [
                /** @var 'open'|'in_progress'|'resolved'|'closed'|null */
                'from_status' => $c->from_status,
                /** @var 'open'|'in_progress'|'resolved'|'closed' */
                'to_status' => $c->to_status,
                /** @var string|null */
                'note' => $c->note,
                /** @var string|null */
                'changed_by_user_id' => $c->changed_by_user_id,
                /** Summary {id, name}; null when you may not open that account. */
                'changed_by' => Summaries::user($c->changedBy, $viewer),
                'occurred_at' => $c->created_at->toIso8601String(),
            ];
        }

        return $rows;
    }
}
