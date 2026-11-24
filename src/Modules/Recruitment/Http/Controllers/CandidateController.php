<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Identity\Models\User;
use Modules\Recruitment\Actions\AddCandidateNote;
use Modules\Recruitment\Actions\ChangeCandidateStage;
use Modules\Recruitment\Actions\ConvertCandidate;
use Modules\Recruitment\Actions\CreateCandidateCvLink;
use Modules\Recruitment\Actions\ListCandidates;
use Modules\Recruitment\Actions\SaveCandidate;
use Modules\Recruitment\Actions\ServeCandidateCv;
use Modules\Recruitment\Actions\UploadCandidateCv;
use Modules\Recruitment\Enums\CandidateNoteKind;
use Modules\Recruitment\Http\Requests\CandidateCvRequest;
use Modules\Recruitment\Http\Requests\CandidateNoteRequest;
use Modules\Recruitment\Http\Requests\ChangeCandidateStageRequest;
use Modules\Recruitment\Http\Requests\ConvertCandidateRequest;
use Modules\Recruitment\Http\Requests\ListCandidatesRequest;
use Modules\Recruitment\Http\Requests\SaveCandidateRequest;
use Modules\Recruitment\Http\Resources\CandidateNoteResource;
use Modules\Recruitment\Http\Resources\CandidateResource;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recruitment (decisions R1–R9): candidates without system accounts. HR (`recruitment.manage`) manages them;
 * the head of the EXACT hiring department sees its candidates, adds interview notes and downloads the CV; anyone else
 * gets 404 on a candidate and 403 on the list.
 *
 * @tags Recruitment
 */
final class CandidateController
{
    public function __construct(private CandidateAccess $access) {}

    /** List candidates (HR: all; a head: its departments). Filters: q (name; HR also phone / email), stage, department_id. */
    public function index(ListCandidatesRequest $request, ListCandidates $action): AnonymousResourceCollection
    {
        return CandidateResource::collection($action->handle($request->actor(), $request->search(), $request->stage(), $request->departmentId(), $request->perPage()));
    }

    /** Create a candidate (HR). The hiring head is notified. */
    public function store(SaveCandidateRequest $request, SaveCandidate $action): JsonResponse
    {
        $candidate = $action->handle(null, $request->values(), $request->actor());

        return (new CandidateResource($candidate->load(['department', 'jobTitle', 'stageEvents'])))->response()->setStatusCode(201);
    }

    /** Show a candidate (404 for anyone who may not see it). */
    public function show(Request $request, Candidate $candidate): CandidateResource
    {
        $this->access->ensureVisible($this->user($request), $candidate);

        return new CandidateResource($candidate->load(['department', 'jobTitle', 'stageEvents']));
    }

    /** Edit a candidate (HR; not once converted or purged). */
    public function update(SaveCandidateRequest $request, Candidate $candidate, SaveCandidate $action): CandidateResource
    {
        return new CandidateResource($action->handle($candidate, $request->values(), $request->actor())->load(['department', 'jobTitle', 'stageEvents']));
    }

    /** Move the stage (HR): interview needs interview_at; rejected needs rejection_reason (+ optional rejection_note). */
    public function stage(ChangeCandidateStageRequest $request, Candidate $candidate, ChangeCandidateStage $action): CandidateResource
    {
        return new CandidateResource($action->handle(
            $candidate, $request->actor(), $request->stage(), $request->interviewAt(), $request->rejectionReason(), $request->rejectionNote(),
        )->load(['department', 'jobTitle', 'stageEvents']));
    }

    /** The notes: HR all; the hiring head the interview notes only (R3). */
    public function notes(Request $request, Candidate $candidate): AnonymousResourceCollection
    {
        $user = $this->user($request);
        $this->access->ensureVisible($user, $candidate);

        return CandidateNoteResource::collection($candidate->notes()->with('author.employee')
            ->when(! $this->access->manages($user), fn ($q) => $q->where('kind', CandidateNoteKind::Interview))
            ->get());
    }

    /** Add a note: interview (HR or the hiring head) or general (HR only). HR is told of interview notes. */
    public function addNote(CandidateNoteRequest $request, Candidate $candidate, AddCandidateNote $action): JsonResponse
    {
        $note = $action->handle($candidate, $request->actor(), $request->kind(), $request->string('body')->toString());

        return (new CandidateNoteResource($note->load('author.employee')))->response()->setStatusCode(201);
    }

    /** Upload the CV (HR): a PDF only, ≤ 10 MB; it replaces the previous one. */
    public function uploadCv(CandidateCvRequest $request, Candidate $candidate, UploadCandidateCv $action): CandidateResource
    {
        return new CandidateResource($action->handle($candidate, $request->cv(), $request->actor())->load(['department', 'jobTitle']));
    }

    /**
     * A 5-minute signed link to the CV (HR, the hiring head), bound to you and re-checked when opened.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function cvLink(Request $request, Candidate $candidate, CreateCandidateCvLink $action): JsonResponse
    {
        $user = $this->user($request);
        $this->access->ensureVisible($user, $candidate);

        return response()->json(['data' => $action->handle($candidate, $user)]);
    }

    /**
     * The signed CV file (attachment, nosniff, no-store); the signature is checked before the id is looked up.
     *
     * @throws AccessDeniedHttpException an invalid or expired signature
     */
    public function cvFile(Request $request, string $candidate, ServeCandidateCv $action): Response
    {
        // A plain id, resolved only AFTER the signature check (no route binding: an unsigned request learns nothing).
        $model = Candidate::query()->find($candidate);

        if (! $model instanceof Candidate) {
            throw new NotFoundHttpException;
        }

        $by = $request->query('by');

        return $action->handle($model, is_string($by) ? $by : null);
    }

    /**
     * Convert an accepted candidate to an employee, once (HR who may create employees). The body is the POST employees
     * fields the candidate does not pre-fill. 409 when already converted.
     *
     * @throws ConflictHttpException the candidate was already converted
     */
    public function convert(ConvertCandidateRequest $request, Candidate $candidate, ConvertCandidate $action): JsonResponse
    {
        $result = $action->handle($candidate, $request->employeeFields(), $request->actor());

        /**
         * @status 201
         *
         * @body array{data: array{employee_id: string, account: array{user_id: string, temporary_password: string}}}
         */
        return response()->json(['data' => [
            'employee_id' => $result['employee']->id,
            'account' => ['user_id' => $result['user']->id, 'temporary_password' => $result['temporary_password']],
        ]], 201)->header('Cache-Control', 'no-store');
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
