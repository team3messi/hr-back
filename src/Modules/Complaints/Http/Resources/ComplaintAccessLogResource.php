<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Models\ComplaintAccessLog;

/**
 * One access-log entry: metadata only (never complaint content). For OVERSIGHT readers (the owner, when not a
 * handler of that complaint), entries by the complainant or by a disclosed (accused) person don't reveal who they
 * are (CP1): `actor` says `complainant` / `disclosed`, user_id and user_name are null, and person lists in `meta`
 * become counts.
 *
 * @mixin ComplaintAccessLog
 */
final class ComplaintAccessLogResource extends JsonResource
{
    /** Request attribute: complaint id → ['complainant' => user id|null, 'disclosed' => list<user id>] to mask. */
    public const string MASKS = 'complaint_access_log_masks';

    /** @param  array<string, array{complainant: string|null, disclosed: list<string>}>  $masks */
    public static function shareMasks(array $masks): void
    {
        app('request')->attributes->set(self::MASKS, $masks);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $masks = $request->attributes->get(self::MASKS);
        $mask = is_array($masks) ? ($masks[$this->complaint_id] ?? null) : null;

        $actor = match (true) {
            $this->user_id === null => 'system',
            $mask !== null && $this->user_id === $mask['complainant'] => 'complainant',
            $mask !== null && in_array($this->user_id, $mask['disclosed'], true) => 'disclosed',
            default => 'user',
        };
        $hidden = in_array($actor, ['complainant', 'disclosed'], true);

        return [
            'id' => $this->id,
            'complaint_id' => $this->complaint_id,
            /** user | system, or (oversight readers only) complainant | disclosed when the person is masked. */
            'actor' => $actor,
            /** Null for system actions and masked people. */
            'user_id' => $hidden ? null : $this->user_id,
            'user_name' => $hidden ? null : $this->user?->name,
            /** viewed | filed | attachment_uploaded | attachment_downloaded | message_posted | level_raised | forwarded | taken | assigned | escalated | closed | disclosed | access_log_viewed */
            'action' => $this->action->value,
            /** Ids and flags only (e.g. message_id, attachment_id, audience, surface); masked for oversight readers. */
            'meta' => $this->meta($mask !== null),
            'ip_address' => $hidden ? null : $this->ip_address,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }

    private function meta(bool $masked): object
    {
        $meta = $this->meta ?? [];

        if ($masked) {
            if (isset($meta['employee_ids']) && is_array($meta['employee_ids'])) {
                $meta['employee_count'] = count($meta['employee_ids']);
            }

            unset($meta['employee_ids'], $meta['as']);
        }

        return (object) $meta;
    }
}
