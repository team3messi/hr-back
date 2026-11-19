<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Models\Memo;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

final readonly class WithdrawMemo
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(Memo $memo, User $user, ?string $reason): Memo
    {
        $instance = $memo->approvalInstance;

        if ($memo->status !== MemoStatus::Pending || ! $instance instanceof ApprovalInstance) {
            throw ValidationException::withMessages(['request' => __('memos.not_pending')]);
        }

        $this->engine->withdraw($instance, $user, $reason);

        return $memo->refresh()->load(ShowMemo::RELATIONS);
    }
}
