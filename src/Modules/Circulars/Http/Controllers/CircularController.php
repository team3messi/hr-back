<?php

declare(strict_types=1);

namespace Modules\Circulars\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Circulars\Actions\AcknowledgeCircular;
use Modules\Circulars\Actions\ListCircularRecipients;
use Modules\Circulars\Actions\ListCirculars;
use Modules\Circulars\Actions\PublishCircular;
use Modules\Circulars\Actions\ShowCircular;
use Modules\Circulars\Actions\WithdrawCircular;
use Modules\Circulars\Http\Requests\ListCircularsRequest;
use Modules\Circulars\Http\Requests\PublishCircularRequest;
use Modules\Circulars\Http\Resources\CircularRecipientResource;
use Modules\Circulars\Http\Resources\CircularResource;
use Modules\Circulars\Models\Circular;
use Modules\Identity\Models\User;

/**
 * Circulars (§8): managers to their department, Administration to department heads (acknowledgment required) or
 * wider. Recipients acknowledge electronically; withdrawn circulars stay visible, flagged.
 *
 * @tags Circulars
 */
final class CircularController
{
    /** List circulars: received (default), sent, or all (`circulars.view_all`). */
    public function index(ListCircularsRequest $request, ListCirculars $action): AnonymousResourceCollection
    {
        return CircularResource::collection($action->handle($this->user($request), $request->box(), $request->pendingOnly(), $request->perPage()));
    }

    /**
     * Publish a circular.
     *
     * A department manager: scope `department` (their subtree). `circulars.publish_org`: `department_heads` (always
     * acknowledged), `all_employees`, `departments`. Numbered, recipients frozen now and notified.
     */
    public function store(PublishCircularRequest $request, PublishCircular $action): CircularResource
    {
        /** @status 201 */
        return new CircularResource($action->handle(
            $this->user($request),
            $request->scope(),
            $request->targetDepartment(),
            $request->departmentIds(),
            $request->boolean('requires_acknowledgment'),
            $request->string('title')->toString(),
            $request->string('body')->toString(),
            $request->files(),
        )->load(['author.employee', 'department']));
    }

    /** Show a circular (records my first read). Recipients, the author, `circulars.view_all`. */
    public function show(Request $request, Circular $circular, ShowCircular $action): CircularResource
    {
        Gate::authorize('view', $circular);

        return new CircularResource($action->handle($circular, $this->user($request)));
    }

    /**
     * Acknowledge receipt (recipients). Idempotent.
     *
     * @throws ValidationException
     */
    public function acknowledge(Request $request, Circular $circular, AcknowledgeCircular $action, ShowCircular $show): CircularResource
    {
        Gate::authorize('view', $circular);
        $action->handle($circular, $this->user($request));

        return new CircularResource($show->handle($circular, $this->user($request)));
    }

    /** Withdraw a circular (the author or `circulars.publish_org`), reason required. */
    public function withdraw(Request $request, Circular $circular, WithdrawCircular $action): CircularResource
    {
        Gate::authorize('withdraw', $circular);
        $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return new CircularResource($action->handle($circular, $this->user($request), $request->string('reason')->toString())->load(['author.employee', 'department']));
    }

    /** Recipients with read / acknowledgment state (the author, `circulars.view_all`); `acknowledged=0|1` filter. */
    public function recipients(Request $request, Circular $circular, ListCircularRecipients $action): AnonymousResourceCollection
    {
        Gate::authorize('viewRecipients', $circular);
        $request->validate(['acknowledged' => ['sometimes', 'boolean'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return CircularRecipientResource::collection($action->handle(
            $circular,
            $request->has('acknowledged') ? $request->boolean('acknowledged') : null,
            $request->integer('per_page', 50),
        ))->additional(['meta' => $action->counts($circular)]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
