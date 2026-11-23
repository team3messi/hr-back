<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Base of the requests acting on one letter: a letter the caller may not see → 404 (M-1); one they see but may not act
 * on → 403; both before validation.
 */
abstract class LetterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $letter = $this->route('correspondence');

        if (! $user instanceof User || ! $letter instanceof Correspondence) {
            throw new NotFoundHttpException;
        }

        $access = app(CorrespondenceAccess::class);
        $access->ensureVisible($user, $letter);

        return $this->allowed($access, $user, $letter);
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function letter(): Correspondence
    {
        $letter = $this->route('correspondence');
        abort_unless($letter instanceof Correspondence, 404);

        return $letter;
    }

    abstract protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool;
}
