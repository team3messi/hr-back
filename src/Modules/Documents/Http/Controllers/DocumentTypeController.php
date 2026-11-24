<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Documents\Actions\ListDocumentTypes;
use Modules\Documents\Actions\SaveDocumentType;
use Modules\Documents\Http\Requests\ListDocumentTypesRequest;
use Modules\Documents\Http\Requests\SaveDocumentTypeRequest;
use Modules\Documents\Http\Resources\DocumentTypeResource;
use Modules\Documents\Models\DocumentType;

/**
 * @tags Documents: types
 */
final class DocumentTypeController
{
    /**
     * List document types.
     *
     * Any logged-in user (for dropdowns). Paginated, by Arabic name.
     */
    public function index(ListDocumentTypesRequest $request, ListDocumentTypes $action): AnonymousResourceCollection
    {
        return DocumentTypeResource::collection($action->handle($request->isActiveFilter(), $request->perPage()));
    }

    /**
     * Create a document type.
     *
     * Requires `document_types.manage` (hr).
     */
    public function store(SaveDocumentTypeRequest $request, SaveDocumentType $action): DocumentTypeResource
    {
        /** @status 201 */
        return new DocumentTypeResource($action->handle(null, $request->typeAttributes()));
    }

    /**
     * Update a document type.
     *
     * Requires `document_types.manage`. Types cannot be deleted: set `is_active` to false instead.
     */
    public function update(SaveDocumentTypeRequest $request, DocumentType $documentType, SaveDocumentType $action): DocumentTypeResource
    {
        return new DocumentTypeResource($action->handle($documentType, $request->typeAttributes()));
    }
}
