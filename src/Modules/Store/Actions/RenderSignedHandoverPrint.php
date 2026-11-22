<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;
use Modules\Store\Services\HandoverPrintView;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A3: opens the printable record through a signed link (no token in a new tab). Re-checked at open: the user named in
 * the link (`by`) is still active and may still view this handover; otherwise 403.
 */
final readonly class RenderSignedHandoverPrint
{
    public function __construct(private HandoverPrintView $view) {}

    public function handle(Handover $handover, ?string $byUserId): string
    {
        $user = $byUserId === null ? null : User::query()->find($byUserId);

        if (! $user instanceof User || ! $user->is_active || ! Gate::forUser($user)->allows('view', $handover)) {
            throw new AccessDeniedHttpException;
        }

        return $this->view->render($handover);
    }
}
