<?php

declare(strict_types=1);

namespace Modules\Training\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Training\Models\Training;

/** @mixin Training */
final class TrainingResource extends JsonResource
{
    /**
     * @return array{id: string, employee: array{id: string, employee_number: string, name: string}, course_name: string, provider: string, starts_on: string, ends_on: string, hours: string, status: 'under_review'|'approved'|'rejected'|'withdrawn', rejection_reason: string|null, has_certificate: bool, certificate_document_id: string|null, decided_at: string|null, created_at: string, abilities: array{approve: bool, reject: bool, withdraw: bool, certificate: bool}}
     */
    public function toArray(Request $request): array
    {
        /** @var Training $training */
        $training = $this->resource;
        $user = $request->user();
        $can = fn (string $ability): bool => $user instanceof User && $user->can($ability, $training);

        return [
            'id' => $training->id,
            'employee' => [
                'id' => $training->employee->id,
                'employee_number' => $training->employee->employee_number,
                'name' => $training->employee->translatedName(), // in the request language
            ],
            'course_name' => $training->course_name,
            'provider' => $training->provider,
            'starts_on' => $training->starts_on->toDateString(),
            'ends_on' => $training->ends_on->toDateString(),
            'hours' => $training->hours,
            'status' => $training->status->value,
            /** Set when rejected (shown to the employee). */
            'rejection_reason' => $training->rejection_reason,
            'has_certificate' => $training->certificate_path !== null,
            /** The archived employee document once approved (T2). */
            'certificate_document_id' => $training->certificate_document_id,
            'decided_at' => $training->decided_at?->toIso8601String(),
            'created_at' => $training->created_at->toIso8601String(),
            /** From the same policy as the endpoints. */
            'abilities' => [
                'approve' => $can('decide'),
                'reject' => $can('decide'),
                'withdraw' => $can('withdraw'),
                'certificate' => $can('certificate'),
            ],
        ];
    }
}
