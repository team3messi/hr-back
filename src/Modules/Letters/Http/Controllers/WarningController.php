<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Modules\Letters\Actions\CreateLetterPdfLink;
use Modules\Letters\Actions\UploadLetterSignedCopy;
use Modules\Letters\Actions\Warnings\CreateWarning;
use Modules\Letters\Actions\Warnings\DecideWarning;
use Modules\Letters\Actions\Warnings\DismissWarningRecommendation;
use Modules\Letters\Actions\Warnings\InformWarning;
use Modules\Letters\Actions\Warnings\ListWarnings;
use Modules\Letters\Actions\Warnings\ProposeWarningLevel;
use Modules\Letters\Actions\Warnings\RecordWarning;
use Modules\Letters\Actions\Warnings\RespondToWarning;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Http\Requests\WarningIndexRequest;
use Modules\Letters\Http\Requests\WarningRequest;
use Modules\Letters\Http\Resources\LetterPdfLinkResource;
use Modules\Letters\Http\Resources\WarningResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Warnings
 */
final class WarningController
{
    /**
     * List warning cases.
     *
     * HR and the Deputy CEO: all. Others: their own cases (from "recorded") and the cases they recommended (status +
     * final level only).
     */
    public function index(WarningIndexRequest $request, ListWarnings $action): AnonymousResourceCollection
    {
        $status = $request->filter('status');

        return WarningResource::collection($action->handle($request->viewer(), $request->filter('employee_id'), $status === null ? null : WarningStatus::from($status), $request->perPage()));
    }

    /**
     * Start a warning case.
     *
     * HR (`warnings.manage`): recorded at once (the employee is notified; 3 working days to respond). A department
     * manager: a documented recommendation for an employee of their subtree (HR is notified). multipart/form-data
     * with optional evidence files.
     */
    public function store(WarningIndexRequest $request, CreateWarning $action): JsonResponse
    {
        $warning = $action->handle(
            $request->viewer(),
            $request->string('employee_id')->toString(),
            $request->string('incident_date')->toString(),
            $request->string('description')->toString(),
            $request->evidence(),
        );

        return (new WarningResource($warning->load('employee')))->response()->setStatusCode(201);
    }

    /**
     * Show a warning case (in the viewer's view).
     *
     * @throws NotFoundHttpException
     */
    public function show(WarningRequest $request): WarningResource
    {
        return new WarningResource($request->warning()->load('employee'));
    }

    /**
     * Record a manager's recommendation.
     *
     * Requires `warnings.manage` (HR). Notifies the employee, who may respond within 3 working days.
     *
     * @throws NotFoundHttpException
     */
    public function record(WarningRequest $request, RecordWarning $action): WarningResource
    {
        return new WarningResource($action->handle($request->warning(), $request->viewer())->load('employee'));
    }

    /**
     * Dismiss a manager's recommendation.
     *
     * Requires `warnings.manage` (HR), while the case is only a manager's recommendation (not recorded), with a
     * reason. The recommending manager is notified; the employee is never told and never sees the case.
     */
    #[BodyParameter('reason', 'Why the recommendation is dismissed (shown to the recommending manager; max 5000).', required: true, type: 'string')]
    /**
     * @throws NotFoundHttpException
     */
    public function dismiss(WarningRequest $request, DismissWarningRecommendation $action): WarningResource
    {
        return new WarningResource($action->handle($request->warning(), $request->viewer(), $request->string('reason')->toString())->load('employee'));
    }

    /**
     * Respond to a warning case.
     *
     * The employee, once, until the end of the response due date: text + an optional file.
     */
    #[BodyParameter('response', 'The response of the employee (max 10000).', required: true, type: 'string')]
    #[BodyParameter('file', 'Optional supporting file: PDF, JPG or PNG, up to 10 MB (multipart/form-data).', required: false, type: 'string', format: 'binary')]
    /**
     * @throws NotFoundHttpException
     */
    public function respond(WarningRequest $request, RespondToWarning $action): WarningResource
    {
        return new WarningResource($action->handle($request->warning(), $request->viewer(), $request->string('response')->toString(), $request->uploaded())->load('employee'));
    }

    /**
     * Propose a level.
     *
     * Requires `warnings.manage` (HR), after the response or once the window ended. HR issues the warning itself, with no approval: it is numbered and its letter frozen at once (status `approved`), then HR informs the employee.
     */
    #[BodyParameter('level', 'note | warning | final_warning', required: true, type: 'string')]
    #[BodyParameter('proposal_text', 'The proposal of HR (max 10000).', required: true, type: 'string')]
    /**
     * @throws NotFoundHttpException
     */
    public function propose(WarningRequest $request, ProposeWarningLevel $action): WarningResource
    {
        $level = WarningLevel::from($request->string('level')->toString());

        return new WarningResource($action->handle($request->warning(), $request->viewer(), $level, $request->string('proposal_text')->toString())->load('employee'));
    }

    /**
     * Approve or reject the proposal.
     *
     * Requires `warnings.decide` (the Deputy CEO, V3). Approval numbers the warning (WR-YYYY-NNNN) and freezes its letter.
     */
    #[BodyParameter('decision', 'approved | rejected', required: true, type: 'string')]
    #[BodyParameter('note', 'Required when rejecting; on approval it fills {{decision_note}} in the letter (max 5000).', required: false, type: 'string')]
    /**
     * @throws NotFoundHttpException
     */
    public function decide(WarningRequest $request, DecideWarning $action): WarningResource
    {
        $decision = WarningDecision::from($request->string('decision')->toString());

        return new WarningResource($action->handle($request->warning(), $request->viewer(), $decision, $request->optionalString('note'))->load('employee'));
    }

    /**
     * Inform the employee.
     *
     * Requires `warnings.manage` (HR), after the decision. An approved warning is archived into the employee file
     * (hidden from managers); the employee is notified.
     *
     * @throws NotFoundHttpException
     */
    public function inform(WarningRequest $request, InformWarning $action): WarningResource
    {
        return new WarningResource($action->handle($request->warning(), $request->viewer())->load('employee'));
    }

    /**
     * Get a temporary PDF link.
     *
     * HR / the Deputy CEO once approved; the employee once informed. Signed, valid for 5 minutes.
     *
     * @throws NotFoundHttpException
     */
    public function pdfLink(WarningRequest $request, CreateLetterPdfLink $action): LetterPdfLinkResource
    {
        if ($request->warning()->body === null) {
            throw ValidationException::withMessages(['warning' => __('letters.not_issued')]);
        }

        return new LetterPdfLinkResource($action->handle('warning', $request->warning()->id, $request->viewer()));
    }

    /**
     * Upload the signed copy.
     *
     * Requires `warnings.manage` (HR), once an approved warning was informed. Also copied into the employee file
     * (hidden from managers).
     */
    #[BodyParameter('file', 'The signed copy: PDF, JPG or PNG, up to 10 MB (multipart/form-data).', required: true, type: 'string', format: 'binary')]
    /**
     * @throws NotFoundHttpException
     */
    public function signedCopy(WarningRequest $request, UploadLetterSignedCopy $action): JsonResponse
    {
        $warning = $request->warning();
        $file = $request->uploaded();

        if ($warning->status !== WarningStatus::Informed || $warning->decision !== WarningDecision::Approved || $file === null) {
            throw ValidationException::withMessages(['file' => __('letters.not_issued')]);
        }

        $attachment = $action->handle($warning, $file, $request->viewer(), $request->documentTypeId());

        return response()->json(['data' => ['attachment_id' => $attachment->id, 'employee_document_id' => $attachment->employee_document_id]], 201);
    }
}
