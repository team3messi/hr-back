<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Modules\Letters\Actions\AcknowledgeThankYouLetter;
use Modules\Letters\Actions\CreateLetterPdfLink;
use Modules\Letters\Actions\DraftThankYouLetter;
use Modules\Letters\Actions\IssueThankYouLetter;
use Modules\Letters\Actions\ListThankYouLetters;
use Modules\Letters\Actions\UpdateThankYouDraft;
use Modules\Letters\Actions\UploadLetterSignedCopy;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Http\Requests\ThankYouLetterIndexRequest;
use Modules\Letters\Http\Requests\ThankYouLetterRequest;
use Modules\Letters\Http\Resources\LetterPdfLinkResource;
use Modules\Letters\Http\Resources\ThankYouLetterResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Thank-you letters
 */
final class ThankYouLetterController
{
    /**
     * List thank-you letters.
     *
     * Drafters (HR, CEO): all. Everyone else: their own issued letters, plus (department managers)
     * the issued letters of their subtree as title + date only.
     */
    public function index(ThankYouLetterIndexRequest $request, ListThankYouLetters $action): AnonymousResourceCollection
    {
        $status = $request->filter('status');

        return ThankYouLetterResource::collection($action->handle(
            $request->viewer(),
            $request->filter('employee_id'),
            $status === null ? null : ThankYouStatus::from($status),
            $request->perPage(),
        ));
    }

    /**
     * Draft a thank-you letter.
     *
     * Requires `thank_you.draft` (HR, CEO). The text comes from the active template ({{reason}} filled).
     */
    public function store(ThankYouLetterIndexRequest $request, DraftThankYouLetter $action): JsonResponse
    {
        $letter = $action->handle(
            $request->viewer(),
            $request->string('employee_id')->toString(),
            $request->string('subject')->toString(),
            $request->string('reason')->toString(),
        );

        return (new ThankYouLetterResource($letter->load('employee')))->response()->setStatusCode(201);
    }

    /**
     * Show a thank-you letter.
     *
     * Full view for drafters, the CEO, HR and the employee (once issued); title + date only for the employee's manager.
     *
     * @throws NotFoundHttpException
     */
    public function show(ThankYouLetterRequest $request): ThankYouLetterResource
    {
        return new ThankYouLetterResource($request->letter()->load('employee'));
    }

    /**
     * Edit a draft.
     *
     * Requires `thank_you.draft`, while the letter is a draft. `body` is plain text.
     */
    #[BodyParameter('subject', 'The letter subject (max 255).', required: false, type: 'string')]
    #[BodyParameter('body', 'Plain text replacing the letter text; {{number}} / {{date}} are filled at issue (max 20000).', required: false, type: 'string')]
    /**
     * @throws NotFoundHttpException
     */
    public function update(ThankYouLetterRequest $request, UpdateThankYouDraft $action): ThankYouLetterResource
    {
        $letter = $action->handle(
            $request->letter(),
            $request->has('subject') ? $request->string('subject')->toString() : null,
            $request->has('body') ? $request->string('body')->toString() : null,
        );

        return new ThankYouLetterResource($letter->load('employee'));
    }

    /**
     * Cancel a draft.
     *
     * Requires `thank_you.draft`, while the letter is a draft.
     *
     * @throws NotFoundHttpException
     */
    public function cancel(ThankYouLetterRequest $request, UpdateThankYouDraft $action): ThankYouLetterResource
    {
        return new ThankYouLetterResource($action->handle($request->letter(), null, null, cancel: true)->load('employee'));
    }

    /**
     * Approve = issue.
     *
     * Requires `thank_you.approve` (the CEO). Numbers the letter (TL-YYYY-NNNN), freezes its text, archives the PDF into
     * the employee file and notifies the employee to acknowledge it.
     *
     * @throws NotFoundHttpException
     */
    public function approve(ThankYouLetterRequest $request, IssueThankYouLetter $action): ThankYouLetterResource
    {
        return new ThankYouLetterResource($action->handle($request->letter(), $request->viewer())->load('employee'));
    }

    /**
     * Acknowledge receipt.
     *
     * The employee, once, after the letter is issued.
     *
     * @throws NotFoundHttpException
     */
    public function acknowledge(ThankYouLetterRequest $request, AcknowledgeThankYouLetter $action): ThankYouLetterResource
    {
        return new ThankYouLetterResource($action->handle($request->letter(), $request->viewer())->load('employee'));
    }

    /**
     * Get a temporary PDF link.
     *
     * Full viewers. A signed URL valid for 5 minutes (a draft is watermarked). Access is re-checked at download.
     *
     * @throws NotFoundHttpException
     */
    public function pdfLink(ThankYouLetterRequest $request, CreateLetterPdfLink $action): LetterPdfLinkResource
    {
        return new LetterPdfLinkResource($action->handle('thank-you', $request->letter()->id, $request->viewer()));
    }

    /**
     * Upload the signed copy.
     *
     * Drafters, the CEO or HR, once the letter is issued. multipart/form-data: PDF/JPG/PNG up to 10 MB; also copied
     * into the employee file.
     */
    #[BodyParameter('file', 'The signed copy: PDF, JPG or PNG, up to 10 MB (multipart/form-data).', required: true, type: 'string', format: 'binary')]
    /**
     * @throws NotFoundHttpException
     */
    public function signedCopy(ThankYouLetterRequest $request, UploadLetterSignedCopy $action): JsonResponse
    {
        if (! $request->isIssued()) {
            throw ValidationException::withMessages(['file' => __('letters.not_issued')]);
        }

        $file = $request->file('file');
        $attachment = $action->handle($request->letter(), $file instanceof UploadedFile ? $file : throw ValidationException::withMessages(['file' => 'required']), $request->viewer(), $request->documentTypeId());

        return response()->json(['data' => ['attachment_id' => $attachment->id, 'employee_document_id' => $attachment->employee_document_id]], 201);
    }
}
