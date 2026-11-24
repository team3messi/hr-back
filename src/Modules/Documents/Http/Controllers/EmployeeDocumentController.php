<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Documents\Actions\CreateDocumentDownloadLink;
use Modules\Documents\Actions\DeleteEmployeeDocument;
use Modules\Documents\Actions\ListEmployeeDocuments;
use Modules\Documents\Actions\RestoreEmployeeDocument;
use Modules\Documents\Actions\StreamEmployeeDocument;
use Modules\Documents\Actions\UploadEmployeeDocument;
use Modules\Documents\Http\Requests\ListEmployeeDocumentsRequest;
use Modules\Documents\Http\Requests\UploadDocumentRequest;
use Modules\Documents\Http\Resources\DownloadLinkResource;
use Modules\Documents\Http\Resources\EmployeeDocumentResource;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Documents
 */
final class EmployeeDocumentController
{
    /**
     * List an employee's documents.
     *
     * The employee (own), `documents.view_all` (hr, administration) or the employee's department
     * manager (whole subtree). Managers only see documents whose type is visible to managers
     * (never financial types). Paginated, newest first.
     */
    public function index(ListEmployeeDocumentsRequest $request, Employee $employee, ListEmployeeDocuments $action): AnonymousResourceCollection
    {
        return EmployeeDocumentResource::collection($action->handle(
            $this->user($request),
            $employee,
            $request->trashed(),
            $request->documentTypeId(),
            $request->perPage(),
        ));
    }

    /**
     * Upload a document for an employee.
     *
     * Requires `documents.manage` (hr). multipart/form-data: PDF/JPG/PNG up to 10 MB.
     * `expires_on` is only accepted when the type has an expiry date.
     */
    public function store(UploadDocumentRequest $request, Employee $employee, UploadEmployeeDocument $action): EmployeeDocumentResource
    {
        /** @status 201 */
        return new EmployeeDocumentResource($action->handle(
            $employee,
            $request->string('document_type_id')->toString(),
            $request->uploadedFile(),
            $request->optionalString('title'),
            $request->optionalString('expires_on'),
            $this->user($request)->id,
        ));
    }

    /**
     * Get a temporary download link.
     *
     * Same visibility as the list. Returns a signed URL valid for 5 minutes; opening it streams
     * the file (no auth header needed) and records the download in the audit log.
     */
    public function downloadLink(Request $request, EmployeeDocument $document, CreateDocumentDownloadLink $action): DownloadLinkResource
    {
        // Unknown and forbidden answer the same (M-1).
        abort_unless(Gate::allows('view', $document), 404);

        return new DownloadLinkResource($action->handle($document, $this->user($request)));
    }

    /**
     * Download the file (signed URL).
     *
     * Only reachable through the URL returned by the download-link endpoint.
     *
     * @unauthenticated
     *
     * @throws AccessDeniedHttpException an invalid or expired signature, or a requester who may no longer open it
     */
    public function file(Request $request, string $document, StreamEmployeeDocument $action): StreamedResponse
    {
        // Resolved only now, after the `signed` middleware: a bad signature answers alike for known and unknown ids.
        $document = EmployeeDocument::query()->find($document) ?? throw new NotFoundHttpException;
        $by = $request->query('by');
        $by = is_string($by) ? $by : null;
        abort_unless($this->signerMay($by, 'view', $document), 404);

        return $action->handle($document, $by);
    }

    /** The signer must still be an active account allowed to see the file NOW; otherwise 404 (as unknown). */
    private function signerMay(?string $userId, string $ability, object $subject): bool
    {
        $user = $userId === null ? null : User::query()->find($userId);

        return $user instanceof User && $user->is_active && Gate::forUser($user)->allows($ability, $subject);
    }

    /**
     * Delete a document (soft delete).
     *
     * Requires `documents.manage` (hr). Can be restored. A document of a system type (a code: archived letters,
     * warnings, contract letters, clearance certificates) is never deleted: 422.
     *
     * @throws ValidationException the document is of a system type (422)
     */
    public function destroy(EmployeeDocument $document, DeleteEmployeeDocument $action): Response
    {
        Gate::authorize('delete', $document);

        $action->handle($document);

        return response()->noContent();
    }

    /**
     * Restore a deleted document.
     *
     * Requires `documents.manage` (hr).
     */
    public function restore(EmployeeDocument $document, RestoreEmployeeDocument $action): EmployeeDocumentResource
    {
        Gate::authorize('restore', $document);

        return new EmployeeDocumentResource($action->handle($document));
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
