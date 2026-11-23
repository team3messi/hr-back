<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Custody\Services\RoomCountDocx;
use Modules\Custody\Services\RoomCountFormBuilder;
use Modules\Custody\Services\RoomCountPdf;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * §5: the room count's form (PDF or Word) through its signed link. Re-checked at open: the user named in the link is
 * still active and still sees the room (R11), otherwise 403. Each download is audited (format only).
 */
final readonly class RenderRoomCountFile
{
    public function __construct(
        private CustodyPolicy $policy,
        private RoomCountFormBuilder $builder,
        private RoomCountPdf $pdf,
        private RoomCountDocx $docx,
        private AuditLogger $audit,
    ) {}

    /** @return array{content: string, mime: string, name: string} */
    public function handle(InventoryCount $count, ?string $byUserId, string $format): array
    {
        $user = $byUserId === null ? null : User::query()->find($byUserId);

        if (! $user instanceof User || ! $user->is_active || $count->room_id === null || ! $this->policy->viewRoomCount($user, $count)) {
            throw new AccessDeniedHttpException;
        }

        $form = $this->builder->build($count);
        $this->audit->record(AuditAction::DocumentDownloaded, $count, meta: ['operation' => 'room_count_form', 'format' => $format], actorUserId: $user->id);
        $name = 'room-count-'.$count->due_on->format('Ymd');

        return $format === 'docx'
            ? ['content' => $this->docx->render($form), 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'name' => "{$name}.docx"]
            : ['content' => $this->pdf->render($form), 'mime' => 'application/pdf', 'name' => "{$name}.pdf"];
    }
}
