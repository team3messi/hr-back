<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\QuoteLeave;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveSpec;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Models\Memo;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Services\DocumentNumber;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * Submits a memo (§7, decision #16) into its chain (manager → Administration): own, or by a manager on behalf (D4).
 * A leave memo carries an active leave type and its dates (the leave rules are applied at conversion).
 */
final readonly class SubmitMemo
{
    public function __construct(
        private DocumentNumber $numbers,
        private ApprovalEngine $engine,
        private AttachmentStore $attachments,
        private QuoteLeave $quotes,
    ) {}

    /**
     * @param  array{leave_type_id: string|null, starts_on: string|null, ends_on: string|null, starts_at: string|null, ends_at: string|null}  $leave
     * @param  list<UploadedFile>  $files
     */
    public function handle(User $submitter, Employee $employee, MemoType $type, string $subject, string $body, array $leave, array $files): Memo
    {
        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee_id' => __('memos.employee_inactive')]);
        }

        if ($type === MemoType::Leave) {
            $leaveType = LeaveType::query()->whereKey($leave['leave_type_id'])->where('is_active', true)->first();

            if (! $leaveType instanceof LeaveType) {
                throw ValidationException::withMessages(['leave_type_id' => __('memos.leave_type_inactive')]);
            }

            // E5: no medical leave (restricted type, any length) and no document-required leave through a memo: memo
            // text and files are visible to the managers who approve it.
            $spec = new LeaveSpec(
                CarbonImmutable::parse($leave['starts_on'] ?? 'today'),
                $leave['ends_on'] === null ? null : CarbonImmutable::parse($leave['ends_on']),
                $leave['starts_at'],
                $leave['ends_at'],
            );

            if ($leaveType->attachment_restricted || $this->quotes->handle($employee, $leaveType, $spec, anyDate: true)->attachmentRequired) {
                throw ValidationException::withMessages(['leave_type_id' => __('memos.leave_document_required')]);
            }
        }

        $stored = [];

        try {
            $memo = DB::transaction(function () use ($submitter, $employee, $type, $subject, $body, $leave, $files, &$stored): Memo {
                $isLeave = $type === MemoType::Leave;
                $memo = Memo::query()->create([
                    'number' => $this->numbers->next('memo', 'MM'),
                    'employee_id' => $employee->id,
                    'submitted_by_user_id' => $submitter->id,
                    'type' => $type,
                    'subject' => $subject,
                    'body' => $body,
                    'leave_type_id' => $isLeave ? $leave['leave_type_id'] : null,
                    'starts_on' => $isLeave ? $leave['starts_on'] : null,
                    'ends_on' => $isLeave ? ($leave['ends_on'] ?? $leave['starts_on']) : null,
                    'starts_at' => $isLeave ? $leave['starts_at'] : null,
                    'ends_at' => $isLeave ? $leave['ends_at'] : null,
                    'status' => MemoStatus::Pending,
                ]);

                foreach ($files as $file) {
                    $stored[] = $this->attachments->store($memo, $file, $submitter)->file_path;
                }

                $this->engine->submit($memo, $submitter);

                return $memo;
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(AttachmentStore::DISK)->delete($path);
            }

            throw $e;
        }

        return $memo->refresh()->load(ShowMemo::RELATIONS);
    }
}
