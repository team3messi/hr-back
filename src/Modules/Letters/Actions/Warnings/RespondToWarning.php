<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningResponded;
use Modules\Letters\Models\Warning;
use Modules\Requests\Services\AttachmentStore;

/** G4 #10: the employee responds once (text + optional file), until the end of the due date; then HR proceeds. */
final readonly class RespondToWarning
{
    public function __construct(private AttachmentStore $attachments) {}

    public function handle(Warning $warning, User $employee, string $response, ?UploadedFile $file): Warning
    {
        return DB::transaction(function () use ($warning, $employee, $response, $file): Warning {
            $warning = Warning::query()->lockForUpdate()->findOrFail($warning->id);

            if ($warning->status !== WarningStatus::Recorded || $warning->responded_at !== null) {
                throw ValidationException::withMessages(['response' => __('letters.response_closed')]);
            }

            if ($warning->response_due_on !== null && now()->startOfDay()->gt($warning->response_due_on)) {
                throw ValidationException::withMessages(['response' => __('letters.response_window_over')]);
            }

            $warning->update([
                'employee_response' => $response,
                'responded_at' => now(),
                'status' => WarningStatus::AwaitingProposal,
            ]);

            if ($file !== null) {
                $this->attachments->store($warning, $file, $employee)->forceFill(['purpose' => 'response'])->save();
            }

            WarningResponded::dispatch($warning->id);

            return $warning;
        });
    }
}
