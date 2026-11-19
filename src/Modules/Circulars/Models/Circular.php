<?php

declare(strict_types=1);

namespace Modules\Circulars\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Modules\Circulars\Enums\CircularScope;
use Modules\Circulars\Policies\CircularPolicy;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Concerns\Auditable;

/**
 * A circular (§8). Recipients are frozen at publication (circular_recipients). Cannot be edited; may be withdrawn.
 *
 * @property string $id
 * @property string $number CR-YYYY-NNNN
 * @property string $author_user_id
 * @property CircularScope $scope
 * @property string|null $department_id scope department
 * @property list<string>|null $department_ids scope departments
 * @property bool $requires_acknowledgment
 * @property string $title
 * @property string $body
 * @property Carbon $published_at
 * @property Carbon|null $withdrawn_at
 * @property string|null $withdrawn_by_user_id
 * @property string|null $withdraw_reason
 * @property-read User $author
 * @property-read Department|null $department
 */
#[Fillable(['number', 'author_user_id', 'scope', 'department_id', 'department_ids', 'requires_acknowledgment', 'title', 'body', 'published_at', 'withdrawn_at', 'withdrawn_by_user_id', 'withdraw_reason'])]
final class Circular extends Model implements HasAttachments
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return HasMany<CircularRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(CircularRecipient::class);
    }

    /** @return MorphMany<RequestAttachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(RequestAttachment::class, 'attachable');
    }

    public function attachmentOwner(): Employee
    {
        return $this->author->employee ?? throw new \LogicException('A circular author without an employee record has no owner employee.');
    }

    public function attachmentsVisibleTo(User $user): bool
    {
        return app(CircularPolicy::class)->view($user, $this);
    }

    public function isWithdrawn(): bool
    {
        return $this->withdrawn_at !== null;
    }

    protected function casts(): array
    {
        return [
            'scope' => CircularScope::class,
            'department_ids' => 'array',
            'requires_acknowledgment' => 'boolean',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }
}
