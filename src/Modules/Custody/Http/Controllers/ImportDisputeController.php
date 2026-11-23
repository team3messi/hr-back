<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Custody\Actions\DecideImportDispute;
use Modules\Custody\Actions\ListImportDisputes;
use Modules\Custody\Actions\ShowImportDispute;
use Modules\Custody\Actions\SubmitImportDispute;
use Modules\Custody\Http\Requests\DecideImportDisputeRequest;
use Modules\Custody\Http\Requests\ListImportDisputesRequest;
use Modules\Custody\Http\Requests\SubmitImportDisputeRequest;
use Modules\Custody\Http\Requests\UpholdImportDisputeRequest;
use Modules\Custody\Http\Resources\ImportDisputeResource;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Identity\Models\User;

/**
 * Disputes of custody imported from the store workbook (STORE_IMPORT_PLAN D3 / D4).
 *
 * @tags Custody
 */
final class ImportDisputeController
{
    /**
     * List imported-custody disputes.
     *
     * `custody.import_disputes.decide` (HR): all; everyone else: the disputes they submitted, of their own custody, or
     * they decided; the CEO / Deputy also those they may decide as the fallback (no eligible HR member). Pending first.
     */
    public function index(ListImportDisputesRequest $request, ListImportDisputes $action): AnonymousResourceCollection
    {
        return ImportDisputeResource::collection($action->handle($request->viewer(), $request->statusFilter(), $request->perPage()));
    }

    /**
     * Dispute imported custody.
     *
     * D3: chosen lines of YOUR import summary (open custody the import opened in your name, or in your department's
     * when you head it), within 14 days of the import, one dispute per summary, with a reason. Anything else → 422.
     * The deciders are notified. Audited.
     */
    public function store(SubmitImportDisputeRequest $request, SubmitImportDispute $action, ShowImportDispute $show): JsonResponse
    {
        $dispute = $action->handle($request->viewer(), $request->importId(), $request->recordIds(), $request->reason());

        return (new ImportDisputeResource($show->handle($request->viewer(), $dispute)))->response()->setStatusCode(201);
    }

    /**
     * Show an imported-custody dispute.
     *
     * Same visibility as the list; 404 otherwise.
     */
    public function show(Request $request, CustodyImportDispute $importDispute, ShowImportDispute $action): ImportDisputeResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new ImportDisputeResource($action->handle($user, $importDispute));
    }

    /**
     * Reject a dispute (the custody stands).
     *
     * D4: `custody.import_disputes.decide`, never the importer of those rows, never on one's own dispute / custody; an
     * HR member's own dispute goes to another HR member, or the CEO / Deputy when none may (H-04). Not visible → 404,
     * not yours to decide → 403, already decided → 422. The submitter and the holder are notified. Audited.
     */
    public function reject(DecideImportDisputeRequest $request, CustodyImportDispute $importDispute, DecideImportDispute $action, ShowImportDispute $show): ImportDisputeResource
    {
        $dispute = $action->handle($request->viewer(), $importDispute, $request->note(), null);

        return new ImportDisputeResource($show->handle($request->viewer(), $dispute));
    }

    /**
     * Uphold a dispute.
     *
     * D4, same deciders as reject. `action: close` returns each disputed custody still open to stock as "imported in
     * error"; `action: transfer` moves it to `holder_type` / `holder_id` (a new handover for the new holder, as
     * POST custody/{id}/transfer). All or nothing. The submitter and the holder are notified. Audited.
     */
    public function uphold(UpholdImportDisputeRequest $request, CustodyImportDispute $importDispute, DecideImportDispute $action, ShowImportDispute $show): ImportDisputeResource
    {
        $dispute = $action->handle($request->viewer(), $importDispute, $request->note(), $request->action(), $request->newHolder());

        return new ImportDisputeResource($show->handle($request->viewer(), $dispute));
    }
}
