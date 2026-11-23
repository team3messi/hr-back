<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Models\Correspondence;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** CO5: an OUTGOING letter may answer an INCOMING one the registering user sees; anything else is one generic 422. */
final readonly class ReplyReference
{
    public function __construct(private CorrespondenceAccess $access) {}

    public function resolve(User $user, CorrespondenceDirection $direction, mixed $id, ?string $self = null): ?string
    {
        if ($id === null) {
            return null;
        }

        $target = is_string($id) ? Correspondence::query()->find(OwnRecordGuard::canonical($id)) : null;

        $valid = $direction === CorrespondenceDirection::Outgoing
            && $target instanceof Correspondence
            && $target->direction === CorrespondenceDirection::Incoming
            && ! OwnRecordGuard::same($target->id, $self)
            && $this->access->mayView($user, $target);

        if (! $valid) {
            throw ValidationException::withMessages(['in_reply_to_id' => __('correspondence.reply_invalid')]);
        }

        return $target->id;
    }
}
