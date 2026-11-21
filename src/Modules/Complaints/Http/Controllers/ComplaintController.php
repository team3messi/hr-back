<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Complaints\Actions\AssignComplaint;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\DiscloseComplaint;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\ListComplaints;
use Modules\Complaints\Actions\PreviewComplaintLevel;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Actions\ShowComplaint;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\AssignComplaintRequest;
use Modules\Complaints\Http\Requests\CloseComplaintRequest;
use Modules\Complaints\Http\Requests\DiscloseComplaintRequest;
use Modules\Complaints\Http\Requests\FileComplaintRequest;
use Modules\Complaints\Http\Requests\HandleComplaintRequest;
use Modules\Complaints\Http\Requests\ListComplaintsRequest;
use Modules\Complaints\Http\Requests\PreviewComplaintLevelRequest;
use Modules\Complaints\Http\Requests\RaiseComplaintRequest;
use Modules\Complaints\Http\Resources\ComplaintListItemResource;
use Modules\Complaints\Http\Resources\ComplaintResource;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * Complaints (Phase 5). Every response is shaped by ComplaintVisibility: a complaint the caller may not see is a 404
 * (never 403, so nobody learns it exists). Every read and action is written to the complaint access log, never to
 * the general audit log.
 *
 * @tags Complaints
 */
final class ComplaintController extends Controller
{
    public function __construct(private ComplaintVisibility $visibility) {}

    /**
     * List complaints.
     *
     * `scope=mine` (complaints I filed), `handling` (complaints I handle) or `all` (both, default). Newest first,
     * paginated. Complaints I may not see never appear, not even in counts.
     */
    public function index(ListComplaintsRequest $request, ListComplaints $action): AnonymousResourceCollection
    {
        return ComplaintListItemResource::collection($action->handle(
            $this->user($request),
            $request->scope(),
            $request->filled('status') ? $request->enum('status', ComplaintStatus::class) : null,
            $request->filled('level') ? $request->enum('level', ComplaintLevel::class) : null,
            $request->boolean('overdue'),
            $request->perPage(),
        ));
    }

    /**
     * Preview the level forced by the accused.
     *
     * Before filing: the minimum level the chosen accused require (e.g. the department manager → confidential;
     * HR staff → very confidential; the CEO or the CEO's office → ceo_accused, handled by the Deputy CEO; if the Deputy CEO is accused too, filing is refused). The complaint can't be filed lower.
     *
     * @response array{data: array{minimum_level: string}}
     */
    public function preview(PreviewComplaintLevelRequest $request, PreviewComplaintLevel $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($this->employee($request), $request->accused())]);
    }

    /**
     * File a complaint.
     *
     * By the employee themselves (no anonymous complaints, no filing on behalf of someone else). The level is raised
     * automatically to what the accused require. Routed automatically; the handler is notified (content-free).
     *
     * @status 201
     *
     * @response ComplaintResource
     */
    public function store(FileComplaintRequest $request, FileComplaint $action): JsonResponse
    {
        $user = $this->user($request);
        $complaint = $action->handle(
            $user,
            $request->level(),
            $request->accused(),
            $request->string('subject')->toString(),
            $request->string('description')->toString(),
            $request->filled('related_complaint_id') ? $request->string('related_complaint_id')->toString() : null,
        );

        return $this->respond($complaint, $user)->response()->setStatusCode(201);
    }

    /**
     * Show a complaint.
     *
     * The content depends on who I am: the complainant (status, level, a role label for the handler, my messages'
     * side), a current handler (everything) or someone the outcome was disclosed to (status + closing note).
     * Every read is logged. Not visible → 404.
     */
    public function show(Request $request, string $complaint, ShowComplaint $action): ComplaintResource
    {
        return new ComplaintResource($action->handle($complaint, $this->user($request)));
    }

    /**
     * Raise the level.
     *
     * The complainant (while open) or a current handler. Never lower; ceo_accused only when the CEO is accused.
     * The earlier handlers lose access at once (they have already seen it).
     */
    public function raise(RaiseComplaintRequest $request, RaiseComplaintLevel $action): ComplaintResource
    {
        $user = $this->user($request);

        return $this->respond($action->handle($request->complaint(), $user, $request->level()), $user);
    }

    /**
     * Forward to Administration & HR.
     *
     * The department manager hands a normal complaint over to Administration & HR (and loses access).
     */
    public function forward(HandleComplaintRequest $request, ForwardComplaint $action): ComplaintResource
    {
        $user = $this->user($request);

        return $this->respond($action->handle($request->complaint(), $user), $user);
    }

    /**
     * Take a complaint.
     *
     * A current handler becomes its assigned handler (status in_progress).
     */
    public function take(HandleComplaintRequest $request, TakeComplaint $action): ComplaintResource
    {
        $user = $this->user($request);

        return $this->respond($action->handle($request->complaint(), $user), $user);
    }

    /**
     * Assign a complaint.
     *
     * To another current handler of the same complaint.
     */
    public function assign(AssignComplaintRequest $request, AssignComplaint $action): ComplaintResource
    {
        $user = $this->user($request);
        $assignee = User::query()->findOrFail($request->string('user_id')->toString());

        return $this->respond($action->handle($request->complaint(), $user, $assignee), $user);
    }

    /**
     * Close a complaint.
     *
     * A current handler, with a closing note the complainant can read. Final: a closed complaint can't be reopened
     * (a new one may reference it). Optionally discloses the outcome to chosen accused people / the accused's manager.
     */
    public function close(CloseComplaintRequest $request, CloseComplaint $action): ComplaintResource
    {
        $user = $this->user($request);

        return $this->respond($action->handle($request->complaint(), $user, $request->string('closing_note')->toString(), $request->discloseTo()), $user);
    }

    /**
     * Disclose the outcome.
     *
     * After closing, a handler lets chosen accused people (or the accused's manager) read the status and closing note,
     * never the complainant, messages or attachments.
     */
    public function disclose(DiscloseComplaintRequest $request, DiscloseComplaint $action): ComplaintResource
    {
        $user = $this->user($request);

        return $this->respond($action->handle($request->complaint(), $user, $request->discloseTo()), $user);
    }

    /** The complaint as the actor now sees it (after a raise or forward they may no longer see it: minimal reply). */
    private function respond(Complaint $complaint, User $user): ComplaintResource
    {
        $fresh = Complaint::query()->with(['parties.employee', 'parties.department', 'routingDepartment', 'complainant', 'handler', 'levelChanges'])->findOrFail($complaint->id);
        $role = $this->visibility->viewerRole($user, $fresh);

        return new ComplaintResource(['complaint' => $fresh, 'role' => $role === ViewerRole::None ? ViewerRole::Disclosed : $role]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function employee(Request $request): Employee
    {
        $employee = $this->user($request)->employee;
        abort_unless($employee instanceof Employee, 403);

        return $employee;
    }
}
