<?php

declare(strict_types=1);

namespace Modules\Workflow\Models;

use Database\Factories\ApprovalChainStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;
use Modules\Workflow\Enums\ApproverKind;

/**
 * @property string $id
 * @property string $approval_chain_id
 * @property int $position
 * @property ApproverKind $approver_kind
 * @property string|null $approver_role
 * @property string $label_ar
 * @property string|null $label_en
 * @property int|null $reminder_after_working_days
 * @property int|null $escalate_after_working_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ApprovalChain $chain
 */
#[Fillable(['approval_chain_id', 'position', 'approver_kind', 'approver_role', 'label_ar', 'label_en', 'reminder_after_working_days', 'escalate_after_working_days'])]
#[UseFactory(ApprovalChainStepFactory::class)]
final class ApprovalChainStep extends Model
{
    use Auditable;

    /** @use HasFactory<ApprovalChainStepFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<ApprovalChain, $this> */
    public function chain(): BelongsTo
    {
        return $this->belongsTo(ApprovalChain::class, 'approval_chain_id');
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'approver_kind' => ApproverKind::class,
            'reminder_after_working_days' => 'integer',
            'escalate_after_working_days' => 'integer',
        ];
    }
}
