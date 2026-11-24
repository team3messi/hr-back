<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintReference;

/**
 * One access-log entry: metadata only (never complaint content). For OVERSIGHT readers (the Deputy CEO, when not a
 * handler of that complaint, V15) the entry reveals neither the complaint nor its people: `action` is only `viewed` /
 * `updated`, `complaint_id` is null and
 * `complaint_ref` is an opaque, stable reference (no time or order); `meta` (which may carry levels / channels) is
 * empty; entries by the complainant, a disclosed person or an accused person show only `actor: complainant |
 * disclosed | accused` (user_id, user_name and ip_address null).
 *
 * @mixin ComplaintAccessLog
 */
final class ComplaintAccessLogResource extends JsonResource
{
    /** Request attribute: complaint id → ['complainant' => user id|null, 'disclosed' / 'accused' => list<user id>] to mask. */
    public const string MASKS = 'complaint_access_log_masks';

    /** @param  array<string, array{complainant: string|null, disclosed: list<string>, accused: list<string>}>  $masks */
    public static function shareMasks(array $masks): void
    {
        app('request')->attributes->set(self::MASKS, $masks);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $masks = $request->attributes->get(self::MASKS);
        $mask = is_array($masks) && $this->complaint_id !== null ? ($masks[$this->complaint_id] ?? null) : null;

        $as = is_array($this->meta) ? ($this->meta['as'] ?? null) : null;

        $actor = match (true) {
            $this->user_id === null => 'system',
            $mask !== null && $this->user_id === $mask['complainant'] => 'complainant',
            $mask !== null && in_array($this->user_id, $mask['disclosed'], true) => 'disclosed',
            $mask !== null && in_array($this->user_id, $mask['accused'], true) => 'accused',
            // Owner decision #2: an assigned / current handler at that moment is never named in the oversight (who
            // handled would reveal the level and channel); a row without the recorded standing is treated the same.
            $mask !== null && ($as === null || $as === 'handler') => 'assigned_handler',
            default => 'user',
        };
        $hidden = in_array($actor, ['complainant', 'disclosed', 'accused', 'assigned_handler'], true);

        return [
            'id' => $this->id,
            /** Null for oversight readers (use complaint_ref). */
            'complaint_id' => $mask === null ? $this->complaint_id : null,
            /** Opaque, stable reference of the complaint (groups entries; reveals no time, order or number); null for a delegation entry. */
            'complaint_ref' => $this->complaint_id === null ? null : app(ComplaintReference::class)->of($this->complaint_id),
            /** user | system, or (oversight readers only) complainant | disclosed | accused | assigned_handler when the person is masked. */
            'actor' => $actor,
            /** Null for system actions and masked people. */
            'user_id' => $hidden ? null : $this->user_id,
            'user_name' => $hidden ? null : $this->user?->name,
            /** The actor's main role (ceo, deputy_ceo, hr, system_admin, storekeeper, employee); null when masked. */
            'user_role' => $hidden ? null : $this->mainRole(),
            /**
             * viewed | listed | filed | delegation_granted | delegation_revoked | attachment_uploaded | attachment_downloaded | attachments_listed | message_posted | level_raised | forwarded | taken | assigned | escalated | closed | disclosed | access_log_viewed;
             * for oversight readers only the generic `viewed` (any read) or `updated` (any write), so no action reveals the level or channel.
             */
            'action' => $mask === null ? $this->action->value : $this->action->oversightCategory(),
            /**
             * Ids and flags only (e.g. message_id, attachment_id, audience, surface); empty for oversight readers.
             *
             * @var array<string, string|int|bool|list<string>|null>
             */
            'meta' => $mask === null ? (object) ($this->meta ?? []) : (object) [],
            'ip_address' => $hidden ? null : $this->ip_address,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }

    private function mainRole(): ?string
    {
        $user = $this->user;

        if ($user === null) {
            return null;
        }

        foreach (['ceo', 'deputy_ceo', 'hr', 'system_admin', 'storekeeper', 'employee'] as $role) {
            if ($user->hasRole($role)) {
                return $role;
            }
        }

        return null;
    }
}
