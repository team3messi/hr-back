<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Custody\Actions\CreateRoomCountFileLink;
use Modules\Custody\Actions\RenderRoomCountFile;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The room count form "استمارة جرد محتويات الغرفة" (the room inventory form layout) as PDF or Word, through 5-minute signed links bound
 * to the requester. Room counts only, for the room's viewers (HR, storekeeper, its department's head, its responsible:
 * R11); anyone else, or a count without a room, gets 404.
 *
 * @tags Custody: inventory counts
 */
final class RoomCountFormController
{
    public function __construct(private CustodyPolicy $policy) {}

    /**
     * A 5-minute signed link to the room count's printable PDF (A4, Arabic RTL, the form's layout).
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function pdfLink(Request $request, InventoryCount $count, CreateRoomCountFileLink $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($count, $this->viewer($request, $count), 'pdf')]);
    }

    /**
     * A 5-minute signed link to the room count as Word (.docx): the company's form filled in.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function docxLink(Request $request, InventoryCount $count, CreateRoomCountFileLink $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($count, $this->viewer($request, $count), 'docx')]);
    }

    /**
     * The signed file (re-checked at open: the requester is active and still sees the room, else 403).
     *
     * @throws AccessDeniedHttpException an invalid or expired signature, or the requester no longer sees the room
     */
    public function file(Request $request, InventoryCount $count, string $format, RenderRoomCountFile $action): Response
    {
        $by = $request->query('by');
        $file = $action->handle($count, is_string($by) ? $by : null, $format);

        return new Response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file['name']),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function viewer(Request $request, InventoryCount $count): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        if ($count->room_id === null || ! $this->policy->viewRoomCount($user, $count)) {
            throw new NotFoundHttpException;
        }

        return $user;
    }
}
