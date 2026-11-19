<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\ListLetterTemplates;
use Modules\Letters\Actions\SaveLetterTemplate;
use Modules\Letters\Http\Requests\ListLetterTemplatesRequest;
use Modules\Letters\Http\Requests\SaveLetterTemplateRequest;
use Modules\Letters\Http\Resources\LetterTemplateResource;
use Modules\Letters\Models\LetterTemplate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Letter templates
 */
final class LetterTemplateController
{
    /**
     * List letter templates.
     *
     * Requires `letters.templates.manage` (hr). Optional filters: kind, is_active.
     */
    public function index(ListLetterTemplatesRequest $request, ListLetterTemplates $action): AnonymousResourceCollection
    {
        return LetterTemplateResource::collection($action->handle($request->kind(), $request->active(), $request->perPage()));
    }

    /**
     * Create a letter template.
     *
     * Requires `letters.templates.manage` (hr). Plain text with {{placeholders}} of its kind. Active by default:
     * the previously active template of the kind is deactivated. Changes are audited.
     */
    public function store(SaveLetterTemplateRequest $request, SaveLetterTemplate $action): JsonResponse
    {
        return (new LetterTemplateResource($action->handle(null, $request->templateData(), $this->userId($request))))
            ->response()->setStatusCode(201);
    }

    /**
     * Update a letter template.
     *
     * Requires `letters.templates.manage` (hr). The kind can't change. Letters already issued keep their frozen text.
     */
    public function update(SaveLetterTemplateRequest $request, LetterTemplate $template, SaveLetterTemplate $action): LetterTemplateResource
    {
        return new LetterTemplateResource($action->handle($template, $request->templateData(), $this->userId($request)));
    }

    private function userId(SaveLetterTemplateRequest $request): string
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user->id;
    }
}
