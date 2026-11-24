<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Organization\Actions\CreateJobTitle;
use Modules\Organization\Actions\DeleteJobTitle;
use Modules\Organization\Actions\ListJobTitles;
use Modules\Organization\Actions\UpdateJobTitle;
use Modules\Organization\Http\Requests\ListJobTitlesRequest;
use Modules\Organization\Http\Requests\StoreJobTitleRequest;
use Modules\Organization\Http\Requests\UpdateJobTitleRequest;
use Modules\Organization\Http\Resources\JobTitleResource;
use Modules\Organization\Models\JobTitle;

/**
 * @tags Job titles
 */
final class JobTitleController extends Controller
{
    /**
     * List job titles.
     *
     * Paginated (15 per page by default, `per_page` up to 100), ordered by Arabic name.
     * Readable by every logged-in user.
     */
    public function index(ListJobTitlesRequest $request, ListJobTitles $action): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', JobTitle::class);

        return JobTitleResource::collection($action->handle(
            $request->activeFilter(),
            $request->integer('per_page', 15),
        ));
    }

    /**
     * Create a job title.
     *
     * Requires `organization.manage`.
     */
    public function store(StoreJobTitleRequest $request, CreateJobTitle $action): JobTitleResource
    {
        /** @status 201 */
        return new JobTitleResource($action->handle($request->validated()));
    }

    /**
     * Update a job title.
     *
     * Requires `organization.manage`. Set `is_active: false` to retire a title that is in use.
     */
    public function update(UpdateJobTitleRequest $request, JobTitle $jobTitle, UpdateJobTitle $action): JobTitleResource
    {
        return new JobTitleResource($action->handle($jobTitle, $request->validated()));
    }

    /**
     * Delete a job title.
     *
     * Requires `organization.manage`. Only possible while no employee (current or past) uses it;
     * otherwise 422: deactivate it instead (`is_active: false`).
     *
     * @throws ValidationException
     */
    public function destroy(JobTitle $jobTitle, DeleteJobTitle $action): Response
    {
        Gate::authorize('delete', $jobTitle);

        $action->handle($jobTitle);

        return response()->noContent();
    }
}
