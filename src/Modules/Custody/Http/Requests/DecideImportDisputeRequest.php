<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Services\ImportDisputeAccess;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reject an imported-custody dispute (D4). Authorized before validation: a dispute the caller may not see → 404; one
 * they see but may not decide (the importer, the submitter / holder, an executive while an HR member may) → 403.
 */
class DecideImportDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $dispute = $this->route('importDispute');

        if (! $user instanceof User || ! $dispute instanceof CustodyImportDispute) {
            return false;
        }

        $access = app(ImportDisputeAccess::class);

        if (! $access->mayView($user, $dispute)) {
            throw new NotFoundHttpException;
        }

        return $access->mayDecide($user, $dispute);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:2000'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function note(): string
    {
        return $this->string('note')->toString();
    }
}
