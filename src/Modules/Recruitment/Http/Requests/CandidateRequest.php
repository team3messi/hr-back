<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Base of the candidate requests: the caller is a User; a route candidate the caller may not see answers 404 (M-1)
 * BEFORE any authorization or validation.
 */
abstract class CandidateRequest extends FormRequest
{
    public function actor(): User
    {
        $user = $this->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function candidate(): ?Candidate
    {
        $candidate = $this->route('candidate');

        return $candidate instanceof Candidate ? $candidate : null;
    }

    protected function access(): CandidateAccess
    {
        return app(CandidateAccess::class);
    }

    /** 404 for a candidate the caller may not see; then the subclass's own rule. */
    public function authorize(): bool
    {
        $candidate = $this->candidate();

        if ($candidate !== null && ! $this->access()->mayView($this->actor(), $candidate)) {
            throw new NotFoundHttpException;
        }

        return $this->allowed($this->actor(), $candidate);
    }

    abstract protected function allowed(User $user, ?Candidate $candidate): bool;
}
