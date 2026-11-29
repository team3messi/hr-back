<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Modules\Clearance\Actions\AddClearanceItem;
use Modules\Clearance\Actions\IssueClearanceCertificate;
use Modules\Clearance\Actions\ListClearances;
use Modules\Clearance\Actions\ResolveClearanceItem;
use Modules\Clearance\Http\Requests\AddClearanceItemRequest;
use Modules\Clearance\Http\Requests\ClearanceIndexRequest;
use Modules\Clearance\Http\Requests\ResolveClearanceItemRequest;
use Modules\Clearance\Http\Resources\ClearanceItemResource;
use Modules\Clearance\Http\Resources\ClearanceResource;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Clearance
 */
final class ClearanceController
{
    public function __construct(private ClearanceAccess $access) {}

    /**
     * List clearances.
     *
     * HR (`clearance.manage`): every clearance except their own. The CEO / the Deputy CEO only when no other active
     * holder exists (C1). Newest first; `status` = open | complete | reopened.
     */
    public function index(ClearanceIndexRequest $request, ListClearances $action): AnonymousResourceCollection
    {
        return ClearanceResource::collection($action->handle($request->viewer(), $request->status(), $request->perPage()));
    }

    /**
     * Show a clearance (checklist and certificates).
     *
     * @throws AuthorizationException without clearance access (403); a clearance hidden from the viewer (e.g. their own) is 404
     */
    public function show(Request $request, Clearance $clearance): ClearanceResource
    {
        // M-1 / A.18: a clearance the viewer may not open answers 404 (a 403 would confirm it exists).
        abort_unless($this->access->mayAct($this->viewer($request), $clearance), 404);

        return new ClearanceResource($clearance->load(['employee', 'items', 'certificates']));
    }

    /**
     * The employee's latest clearance (from the employee file); 404 when there is none.
     *
     * @throws AuthorizationException without clearance access (403)
     */
    public function forEmployee(Request $request, Employee $employee): ClearanceResource
    {
        if (! $this->access->mayList($this->viewer($request))) {
            throw new AuthorizationException;
        }

        $clearance = Clearance::query()->where('employee_id', $employee->id)->orderByDesc('terminated_at')->orderByDesc('opened_at')->first()
            ?? throw new NotFoundHttpException;

        return $this->show($request, $clearance);
    }

    /**
     * Add a manual item.
     *
     * A complete clearance becomes `reopened` (a new certificate is then needed, superseding the previous one).
     */
    public function addItem(AddClearanceItemRequest $request, Clearance $clearance, AddClearanceItem $action): JsonResponse
    {
        $note = $request->validated('note');
        $item = $action->handle($clearance, $request->viewer(), $request->string('title')->toString(), is_string($note) ? $note : null);

        return (new ClearanceItemResource($item))->response()->setStatusCode(201);
    }

    /**
     * Resolve an item (done | not_applicable).
     *
     * Custody items are closed only by the custody return (storekeeper) / write-off (HR) flows: 422 here.
     */
    public function resolve(ResolveClearanceItemRequest $request, Clearance $clearance, ClearanceItem $item, ResolveClearanceItem $action): ClearanceItemResource
    {
        $note = $request->validated('note');

        return new ClearanceItemResource($action->handle($clearance, $item, $request->viewer(), $request->status(), is_string($note) ? $note : null));
    }

    /**
     * Issue the clearance certificate.
     *
     * 422 while any item is pending. The PDF is archived in the employee file (document type `clearance_certificate`);
     * a later certificate supersedes the previous one, which stays.
     *
     * @throws AuthorizationException without clearance access (403)
     * @throws ValidationException while an item is pending, or when the clearance is already complete (422)
     */
    public function certificate(Request $request, Clearance $clearance, IssueClearanceCertificate $action): JsonResponse
    {
        $user = $this->viewer($request);
        $this->access->authorizeAct($user, $clearance);
        $action->handle($clearance, $user);

        return (new ClearanceResource($clearance->refresh()->load(['employee', 'items', 'certificates'])))->response()->setStatusCode(201);
    }

    /**
     * Reissue the certificate.
     *
     * Only for a complete clearance: a new PDF in the current print layout (logo, header, font, signature) is archived
     * and supersedes the previous certificate, which stays. The clearance stays complete; nobody is notified again.
     *
     * @throws AuthorizationException without clearance access (403)
     * @throws ValidationException when the clearance is not complete (422)
     */
    public function reissue(Request $request, Clearance $clearance, IssueClearanceCertificate $action): JsonResponse
    {
        $user = $this->viewer($request);
        $this->access->authorizeAct($user, $clearance);
        $action->handle($clearance, $user, reissue: true);

        return (new ClearanceResource($clearance->refresh()->load(['employee', 'items', 'certificates'])))->response()->setStatusCode(201);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }
}
