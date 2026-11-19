<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Messages;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintMessagePosted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintMessage;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Identity\Models\User;

/**
 * Posts a message on an OPEN complaint (CP3: the complainant comments while it's open; nobody writes after closing).
 * The complainant can only write shared messages; handlers write shared or internal ones. Logged in the complaint
 * access log; ComplaintMessagePosted (ids only) notifies the other side after commit.
 */
final readonly class PostComplaintMessage
{
    public function __construct(
        private ComplaintAccessLogger $accessLog,
        private ComplaintLock $locks,
    ) {}

    public function handle(Complaint $complaint, User $author, ViewerRole $role, MessageAudience $audience, string $body): ComplaintMessage
    {
        return DB::transaction(function () use ($complaint, $author, $audience, $body): ComplaintMessage {
            // Re-read under the row lock: a concurrent close or raise must not let a message slip in afterwards.
            $complaint = $this->locks->lock($complaint);
            $role = $this->locks->require($author, $complaint, ViewerRole::Complainant, ViewerRole::Handler);

            if ($complaint->isClosed()) {
                throw ValidationException::withMessages(['body' => __('complaints.interaction.closed')]);
            }

            if ($role !== ViewerRole::Handler && $audience === MessageAudience::Internal) {
                throw ValidationException::withMessages(['audience' => __('complaints.interaction.internal_not_allowed')]);
            }

            $message = ComplaintMessage::query()->create([
                'complaint_id' => $complaint->id,
                'author_user_id' => $author->id,
                'audience' => $audience,
                'body' => $body,
                'created_at' => now(),
            ]);

            $this->accessLog->record($complaint, $author, ComplaintAccessAction::MessagePosted, [
                'message_id' => $message->id,
                'audience' => $audience->value,
            ]);

            ComplaintMessagePosted::dispatch($complaint->id, $message->id);

            return $message;
        });
    }
}
