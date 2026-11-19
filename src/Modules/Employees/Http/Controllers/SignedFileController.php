<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Employees\Actions\DownloadContractFile;
use Modules\Employees\Actions\StreamEmployeePhoto;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
     */
    public function photo(Employee $employee, StreamEmployeePhoto $action): StreamedResponse
    {
        return $action->handle($employee);
    }

    /**
     * Contract file (signed URL).
     *
     * Use the URL returned by `GET contracts/{id}/file`; do not build it yourself. Each download is logged.
     */
    public function contract(Request $request, Contract $contract, DownloadContractFile $action): StreamedResponse
    {
        $userId = $request->query('user');

        return $action->handle($contract, is_string($userId) ? $userId : null);
    }
}
