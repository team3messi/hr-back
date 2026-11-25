<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Requests\Services\AttachmentStore;
use Modules\Store\Actions\CreateHandoverPrintLink;
use Modules\Store\Actions\ListHandovers;
use Modules\Store\Actions\RenderSignedHandoverPrint;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Http\Requests\DirectHandoverRequest;
use Modules\Store\Http\Requests\HandoverScanRequest;
use Modules\Store\Http\Requests\ListHandoversRequest;
use Modules\Store\Http\Resources\HandoverResource;
use Modules\Store\Models\Handover;
use Modules\Store\Services\HandoverPrintView;
use Modules\Store\Services\HandoverService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Store: handovers
 */
final class HandoverController
{
    /**
     * The printable record's headers: no sniffing, never cached (RC-02), and a CSP that allows no script, no other
     * resource and no framing (RC-03: an escaping slip on the API origin could otherwise reach auth/refresh).
     */
    private const array HTML_HEADERS = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-store, private',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
    ];

    public const array RELATIONS = ['lines.item', 'lines.unit', 'recipientEmployee', 'recipientDepartment', 'receivedBy', 'attachments'];

    /**
     * List handover records.
     *
     * `store.view_all` / `custody.view_all` see all; others those received by or made to them or to their
     * department subtree. Filter by employee (consumable usage history, K6), department, request, acknowledged.
     */
    public function index(ListHandoversRequest $request, ListHandovers $action): AnonymousResourceCollection
    {
        return HandoverResource::collection($action->handle(
            $this->user($request),
            $request->optional('employee_id'),
            $request->optional('department_id'),
            $request->optional('item_request_id'),
            $request->acknowledgedFilter(),
            $request->perPage(),
        ));
    }

    /**
     * Direct handover (no request).
     *
     * `store.handover` (storekeeper), reason required (e.g. a new-hire kit), audited (K5). To an employee, or to a
     * department (received by its follow-up person, else its manager, unless `received_by_employee_id` is given).
     */
    public function store(DirectHandoverRequest $request, HandoverService $service): JsonResponse
    {
        $handover = $service->direct(
            RecipientType::from($request->string('recipient_type')->toString()),
            $request->string('recipient_id')->toString(),
            $request->optional('received_by_employee_id'),
            $request->lines(),
            $this->user($request),
            $request->string('reason')->toString(),
            $request->optional('notes'),
            $request->roomId(),
        );

        return (new HandoverResource($handover->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * Show a handover record.
     *
     * Same visibility as the list.
     */
    public function show(Handover $handover): HandoverResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows('view', $handover), 404);

        return new HandoverResource($handover->load(self::RELATIONS));
    }

    /**
     * Acknowledge receipt.
     *
     * Only the receiving employee, once (K2): until then the custody is not their personal responsibility.
     *
     * @throws ValidationException
     */
    public function acknowledge(Request $request, Handover $handover, HandoverService $service): HandoverResource
    {
        Gate::authorize('acknowledge', $handover);

        return new HandoverResource($service->acknowledge($handover, $this->user($request))->load(self::RELATIONS));
    }

    /**
     * Upload the signed scan.
     *
     * `store.handover`: a scan of the paper-signed record (PDF/JPG/PNG, max 10 MB). Returns the record.
     */
    public function attach(HandoverScanRequest $request, Handover $handover, AttachmentStore $store): JsonResponse
    {
        $store->store($handover, $request->uploadedFile(), $this->user($request));

        return (new HandoverResource($handover->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * Printable record.
     *
     * Same visibility as the record: an Arabic HTML page to print and sign.
     */
    public function print(Handover $handover, HandoverPrintView $view): Response
    {
        Gate::authorize('view', $handover);

        return response($view->render($handover), 200, self::HTML_HEADERS);
    }

    /**
     * Get a link to the printable record.
     *
     * Same visibility as the record. Signed, valid for 5 minutes, bound to you: open it in a new browser tab (no token
     * needed). The link stops working if you are deactivated or may no longer view the handover.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function printLink(Request $request, Handover $handover, CreateHandoverPrintLink $action): JsonResponse
    {
        Gate::authorize('view', $handover);

        return response()->json(['data' => $action->handle($handover, $this->user($request))]);
    }

    /**
     * Printable record (signed link).
     *
     * Only reachable through `print-link`; the user named in the link is re-checked when it opens.
     *
     * @unauthenticated
     *
     * @throws AccessDeniedHttpException
     */
    public function printFile(Request $request, Handover $handover, RenderSignedHandoverPrint $action): Response
    {
        $by = $request->query('by');

        return response($action->handle($handover, is_string($by) ? $by : null), 200, self::HTML_HEADERS);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
