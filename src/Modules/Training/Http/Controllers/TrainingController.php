<?php

declare(strict_types=1);

namespace Modules\Training\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Training\Actions\ApproveTraining;
use Modules\Training\Actions\CreateTrainingCertificateLink;
use Modules\Training\Actions\ListTrainings;
use Modules\Training\Actions\RejectTraining;
use Modules\Training\Actions\SubmitTraining;
use Modules\Training\Actions\WithdrawTraining;
use Modules\Training\Http\Requests\ListTrainingsRequest;
use Modules\Training\Http\Requests\RejectTrainingRequest;
use Modules\Training\Http\Requests\SubmitTrainingRequest;
use Modules\Training\Http\Requests\TrainingActionRequest;
use Modules\Training\Http\Resources\TrainingResource;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Trainings (decisions T1–T8). Invisible records answer 404 everywhere (TrainingAccess); a visible record the
 * caller may not act on 403; a decided or withdrawn one 409.
 */
final class TrainingController extends Controller
{
    /** The trainings the caller may see (own / its department's / all for HR, the CEO and the Deputy). */
    public function index(ListTrainingsRequest $request, ListTrainings $action): AnonymousResourceCollection
    {
        return TrainingResource::collection($action->handle($this->user($request), $request->status(), $request->employeeId(), $request->perPage()));
    }

    /** Submit a training (own; HR for any employee). Always under review. */
    public function store(SubmitTrainingRequest $request, SubmitTraining $action): JsonResponse
    {
        $user = $this->user($request);
        $training = $action->handle($user, $request->employeeId($user), $request->fields(), $request->certificate());

        return (new TrainingResource($training))->response()->setStatusCode(201);
    }

    /** @throws NotFoundHttpException a training the caller may not see, or an unknown id (M-1) */
    public function show(TrainingActionRequest $request, string $training, TrainingAccess $access): TrainingResource
    {
        return new TrainingResource($access->visible($this->user($request), $training));
    }

    /** HR approves; the certificate is archived as an employee document (training_certificate). */
    /**
     * @throws NotFoundHttpException a training the caller may not see (M-1)
     * @throws ConflictHttpException no longer under review
     */
    public function approve(TrainingActionRequest $request, string $training, TrainingAccess $access, ApproveTraining $action): TrainingResource
    {
        $user = $this->user($request);
        $model = $this->decidable($user, $access->visible($user, $training), $access);

        return new TrainingResource($action->handle($model, $user));
    }

    /** HR rejects with a reason (final; the employee may submit a new one). */
    /**
     * @throws NotFoundHttpException a training the caller may not see (M-1)
     * @throws ConflictHttpException no longer under review
     */
    public function reject(RejectTrainingRequest $request, string $training, TrainingAccess $access, RejectTraining $action): TrainingResource
    {
        $user = $this->user($request);
        $model = $this->decidable($user, $access->visible($user, $training), $access);

        return new TrainingResource($action->handle($model, $user, $request->reason()));
    }

    /** The employee withdraws its own submission while under review. */
    /**
     * @throws NotFoundHttpException a training the caller may not see (M-1)
     * @throws ConflictHttpException no longer under review
     */
    public function withdraw(TrainingActionRequest $request, string $training, TrainingAccess $access, WithdrawTraining $action): TrainingResource
    {
        $user = $this->user($request);
        $model = $access->visible($user, $training);

        if (! $access->isOwner($user, $model)) {
            throw new AccessDeniedHttpException;
        }

        if (Gate::forUser($user)->denies('withdraw', $model)) {
            throw new ConflictHttpException(__('training.not_under_review'));
        }

        return new TrainingResource($action->handle($model, $user));
    }

    /**
     * A 5-minute signed link to the certificate (anyone who may see the training).
     *
     * @throws NotFoundHttpException a training the caller may not see, or one without a certificate (M-1)
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function certificateLink(TrainingActionRequest $request, string $training, TrainingAccess $access, CreateTrainingCertificateLink $action): JsonResponse
    {
        $user = $this->user($request);
        $model = $access->visible($user, $training);

        if (Gate::forUser($user)->denies('certificate', $model)) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $action->handle($model, $user)]);
    }

    /** 403 before 409: may this caller ever decide this training? Then: is it still under review? */
    private function decidable(User $user, Training $training, TrainingAccess $access): Training
    {
        if (! $access->mayDecide($user, $training)) {
            throw new AccessDeniedHttpException;
        }

        if (! $training->isUnderReview()) {
            throw new ConflictHttpException(__('training.not_under_review'));
        }

        return $training;
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AccessDeniedHttpException;
    }
}
