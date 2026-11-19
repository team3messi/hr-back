<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintMessage;

/**
 * A complaint message. The complainant never learns who the handler is (plan §2): for them the author is only
 * `complainant` or `handler`; handlers also get the author's user id and name.
 *
 * @mixin ComplaintMessage
 */
final class ComplaintMessageResource extends JsonResource
{
    /** Request attribute holding the viewer's ViewerRole (set by the controller). */
    public const string VIEWER_ROLE = 'complaint_viewer_role';

    /** Request attribute holding the complainant's user id (to label authors complainant / handler). */
    public const string SUBMITTED_BY = 'complaint_submitted_by';

    /**
     * Shares the viewer's role and the complainant's user id with the complaint resources, on the base request the
     * resources are rendered with (a FormRequest is a separate object, its attributes don't reach them).
     */
    public static function shareViewer(ViewerRole $role, ?string $submittedBy): void
    {
        $request = app('request');
        $request->attributes->set(self::VIEWER_ROLE, $role);
        $request->attributes->set(self::SUBMITTED_BY, $submittedBy);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $role = $request->attributes->get(self::VIEWER_ROLE);
        $isHandlerView = $role === ViewerRole::Handler;
        $byComplainant = $this->author_user_id === $request->attributes->get(self::SUBMITTED_BY);

        return [
            'id' => $this->id,
            /** shared | internal */
            'audience' => $this->audience->value,
            'body' => $this->body,
            /** complainant | handler */
            'author_role' => $byComplainant ? 'complainant' : 'handler',
            /** Handlers only (null for the complainant). */
            'author_user_id' => $this->when($isHandlerView, $this->author_user_id),
            /** Handlers only. */
            'author_name' => $this->when($isHandlerView, fn () => $this->author?->name),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
