<?php

declare(strict_types=1);

namespace Modules\Memos\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Memos\Actions\ChangeIssueStatus;
use Modules\Memos\Actions\ListIssues;
use Modules\Memos\Actions\ListMemos;
use Modules\Memos\Actions\ShowMemo;
use Modules\Memos\Actions\SubmitMemo;
use Modules\Memos\Actions\WithdrawMemo;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Http\Requests\SubmitMemoRequest;
use Modules\Memos\Http\Resources\IssueResource;
use Modules\Memos\Http\Resources\MemoResource;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;
use Modules\Memos\Policies\MemoPolicy;

/**
 * Electronic memos (مطالعات, §7): department manager → Administration on the approval engine (decisions through
 * approval-steps). Approval converts a leave memo into an APPROVED leave request and a problem memo into an issue.
 *
 * @tags Memos
 */
final class MemoController
{
    public function __construct(private MemoPolicy $policy) {}

    /** List memos: own, submitted, managed subtree; `memos.view_all` sees all. Filters: status, type, mine, employee_id. */
    public function index(Request $request, ListMemos $action): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(MemoStatus::class)],
            'type' => ['sometimes', Rule::enum(MemoType::class)],
            'mine' => ['sometimes', 'boolean'],
            /** One employee's memos (within what I may see). */
            'employee_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return MemoResource::collection($action->handle(
            $this->user($request),
            $request->enum('status', MemoStatus::class),
            $request->enum('type', MemoType::class),
            $request->boolean('mine'),
            $request->filled('employee_id') ? $request->string('employee_id')->toString() : null,
            $request->integer('per_page', 15),
        ));
    }

    /** Submit a memo (own, or a manager on behalf). Leave memos carry the leave type and dates. */
    public function store(SubmitMemoRequest $request, SubmitMemo $action): MemoResource
    {
        $employee = $request->targetEmployee();
        abort_unless($employee instanceof Employee, 403);

        /** @status 201 */

        return new MemoResource($action->handle(
            $this->user($request),
            $employee,
            $request->memoType(),
            $request->string('subject')->toString(),
            $request->string('body')->toString(),
            $request->leave(),
            $request->files(),
        ));
    }

    /** Show a memo with its approval steps and timeline. */
    public function show(Request $request, Memo $memo, ShowMemo $action): MemoResource
    {
        abort_unless($this->policy->view($this->user($request), $memo), 404); // M-1 / A.18: hidden → 404

        return new MemoResource($action->handle($memo));
    }

    /** Withdraw a pending memo (the employee or the submitter). */
    public function withdraw(Request $request, Memo $memo, WithdrawMemo $action): MemoResource
    {
        abort_unless($this->policy->withdraw($this->user($request), $memo), 403);
        $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return new MemoResource($action->handle($memo, $this->user($request), $request->filled('reason') ? $request->string('reason')->toString() : null));
    }

    /** List issues: issues.manage / memos.view_all see all; others their own and their staff's. */
    public function issues(Request $request, ListIssues $action): AnonymousResourceCollection
    {
        $request->validate(['status' => ['sometimes', Rule::enum(IssueStatus::class)], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return IssueResource::collection($action->handle($this->user($request), $request->enum('status', IssueStatus::class), $request->integer('per_page', 15)));
    }

    /** Show an issue with its history. */
    public function showIssue(Request $request, Issue $issue): IssueResource
    {
        abort_unless($this->policy->viewIssue($this->user($request), $issue), 404); // M-1 / A.18: hidden → 404

        return new IssueResource($issue->load(['reporter', 'statusChanges']));
    }

    /** Change an issue's status (`issues.manage`): open → in_progress → resolved | closed (note required to close). */
    public function issueStatus(Request $request, Issue $issue, ChangeIssueStatus $action): IssueResource
    {
        abort_unless($this->policy->manageIssues($this->user($request)), 403);
        $request->validate(['status' => ['required', Rule::enum(IssueStatus::class)], 'note' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return new IssueResource($action->handle(
            $issue,
            IssueStatus::from($request->string('status')->toString()),
            $request->filled('note') ? $request->string('note')->toString() : null,
            $this->user($request),
        )->load('reporter'));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
