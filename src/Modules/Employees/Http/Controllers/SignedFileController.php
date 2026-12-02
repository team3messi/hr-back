<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Actions\DownloadContractFile;
use Modules\Employees\Actions\DownloadContractPhoto;
use Modules\Employees\Actions\StreamEmployeePhoto;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\ContractPhoto;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Targets of the short-lived signed URLs. No token: the signature (checked by the `signed` middleware)
 * is the authorization, granted when the URL was issued.
 *
 * @tags Files
 */
final class SignedFileController extends Controller
{
    /**
     * Employee photo (signed URL).
     *
     * Use the URL returned by `GET employees/{id}/photo`; do not build it yourself.
     *
     * @throws AccessDeniedHttpException an invalid or expired signature
     */
    public function photo(Request $request, string $employee, StreamEmployeePhoto $action): StreamedResponse
    {
        // Resolved only now, after the `signed` middleware: a bad signature answers alike for known and unknown ids.
        $employee = Employee::query()->find($employee) ?? throw new NotFoundHttpException;
        $by = $request->query('by');
        abort_unless($this->signerMay(is_string($by) ? $by : null, 'view', $employee), 404);

        return $action->handle($employee);
    }

    /**
     * Contract file (signed URL).
     *
     * Use the URL returned by `GET contracts/{id}/file`; do not build it yourself. Each download is logged.
     *
     * @throws AccessDeniedHttpException an invalid or expired signature
     */
    public function contract(Request $request, string $contract, DownloadContractFile $action): StreamedResponse
    {
        $contract = Contract::query()->find($contract) ?? throw new NotFoundHttpException;
        $userId = $request->query('user');
        $userId = is_string($userId) ? $userId : null;
        abort_unless($this->signerMay($userId, 'view', $contract), 404);

        return $action->handle($contract, $userId);
    }

    /**
     * Contract photo (signed URL).
     *
     * Use the URL returned by `GET contracts/{id}/photos/{photo}`. Each download is logged.
     *
     * @throws AccessDeniedHttpException an invalid or expired signature
     */
    public function contractPhoto(Request $request, string $contract, string $photo, DownloadContractPhoto $action): StreamedResponse
    {
        $contract = Contract::query()->find($contract) ?? throw new NotFoundHttpException;
        $photo = ContractPhoto::query()->find($photo) ?? throw new NotFoundHttpException;
        $userId = $request->query('user');
        $userId = is_string($userId) ? $userId : null;
        abort_unless($this->signerMay($userId, 'view', $contract), 404);

        return $action->handle($contract, $photo, $userId);
    }

    /** The signer must still be an active account allowed to see the file NOW; otherwise 404 (as unknown). */
    private function signerMay(?string $userId, string $ability, object $subject): bool
    {
        $user = $userId === null ? null : User::query()->find($userId);

        return $user instanceof User && $user->is_active && Gate::forUser($user)->allows($ability, $subject);
    }
}
