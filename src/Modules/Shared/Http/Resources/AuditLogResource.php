<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Models\AuditLog;

/**
 * @mixin AuditLog
 */
final class AuditLogResource extends JsonResource
{
    /** What a redacted value shows. */
    public const string HIDDEN = '[hidden]';

    /**
     * V11: field-name fragments whose VALUES are personal, free text or financial. Everyone with audit access sees
     * who / what / when / which fields; only HR sees these values.
     */
    private const array PRIVATE_FRAGMENTS = [
        // personal
        'national', 'birth', 'address', 'phone', 'email', 'photo', 'gender', 'full_name',
        // free text
        'note', 'reason', 'description', 'comment', 'response', 'body', 'text', 'subject', 'proposal', 'recommendation',
        'original_name', 'title', 'summary', 'counterparty', 'external_reference',
        // financial
        'salary', 'wage', 'allowance', 'bank', 'iban', 'financial', 'amount', 'price', 'cost',
        // V21: outcomes and categories that reveal a person's case (warning level / decision, renewal decision,
        // the leave type of a recorded leave or balance adjustment, e.g. sick / maternity)
        'level', 'decision', 'leave_type',
        // review fix: attendance data and the medical-attachment flag
        'punched', 'fingerprint',
    ];

    /**
     * V21: exact keys (a fragment would hide too much): a person's name. M-13: an export's `filters` (search
     * text, employee ids, …) are hidden as a whole for non-HR readers. G-23: the raw attempted `login` of a failed or
     * throttled login (it can be a password typed into the wrong field) and a downloaded contract's original `file` name.
     */
    private const array PRIVATE_KEYS = ['name', 'restricted', 'filters', 'login', 'file'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $actor = $this->actor;
        $viewer = $request->user();
        $full = $viewer instanceof User && $viewer->hasRole(Role::Hr->value);

        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'action' => $this->action->value,
            /** Who did it; null for system actions and anonymous events (e.g. failed logins). */
            'actor' => $actor === null ? null : ['id' => $actor->id, 'name' => $actor->name],
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            /**
             * Values of personal / free-text / financial fields are "[hidden]" unless you are HR (V11).
             *
             * @var array<string, string|int|float|bool|null|list<string|int|float|bool|null>>|null
             */
            'old_values' => self::asObject($full ? $this->old_values : $this->redact($this->old_values, $this->subjectKeys())),
            /** @var array<string, string|int|float|bool|null|list<string|int|float|bool|null>>|null */
            'new_values' => self::asObject($full ? $this->new_values : $this->redact($this->new_values, $this->subjectKeys())),
            /** @var array<string, string|int|float|bool|null|list<string|int|float|bool|null>>|null */
            'meta' => $full ? $this->meta : $this->redact($this->meta, $this->subjectKeys()), // M-6: e.g. the employee of a salary_viewed row
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
        ];
    }

    /**
     * An object field stays a JSON object: an empty PHP array would serialize as `[]`, so it becomes `{}`.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|\stdClass|null
     */
    private static function asObject(?array $values): array|\stdClass|null
    {
        return $values === [] ? new \stdClass : $values;
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @param  list<string>  $subjectKeys  keys private for this subject type only
     * @return array<string, mixed>|null
     */
    private function redact(?array $values, array $subjectKeys = []): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $values[$key] = $this->isPrivate($key) ? self::HIDDEN : $this->redact($value);

                continue;
            }

            if ($value !== null && ($this->isPrivate($key) || $this->isMedicalType($key, $value) || in_array($key, $subjectKeys, true))) {
                $values[$key] = self::HIDDEN;
            }
        }

        return $values;
    }

    /** A document's type reveals a medical report (restricted leave types) or a letter (system types, P-B11). */
    private function isMedicalType(string|int $key, mixed $value): bool
    {
        if ($key !== 'document_type_id' || ! is_string($value)) {
            return false;
        }

        // P-B11: the SYSTEM types too (a code: warning, thank-you and contract letters, …): "employee X got a warning".
        // Loaded once per request (kept on the request, so a long-running worker never serves a stale list).
        $attributes = app('request')->attributes;

        if (! $attributes->has('audit.medical_types')) {
            $medical = DB::table('leave_types')->where('attachment_restricted', true)
                ->whereNotNull('attachment_document_type_id')->pluck('attachment_document_type_id');
            $system = DB::table('document_types')->whereNotNull('code')->pluck('id');

            $attributes->set('audit.medical_types', $medical->merge($system)
                ->map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '')->unique()->values()->all());
        }

        $types = $attributes->get('audit.medical_types');

        return is_array($types) && in_array($value, $types, true);
    }

    /**
     * P-B11: on a termination request, a warning or a thank-you letter, the employee and the outcome tell who is being
     * let go, warned or praised; non-HR readers keep only the fact that a case record changed.
     *
     * @return list<string>
     */
    private function subjectKeys(): array
    {
        $type = (string) $this->subject_type;

        // P-B11 (re-verification): who the case is about and how it ended, for the people-sensitive case records.
        return match (true) {
            in_array($type, ['employee_termination_request', EmployeeTerminationRequest::class], true) => ['employee_id', 'status', 'terminated_at', 'decided_at'],
            in_array($type, ['warning', 'thank_you_letter'], true) => ['employee_id', 'recommended_by_employee_id', 'status', 'number', 'issued_at', 'informed_at'],
            // Info §8.3 #7: whose contract is reviewed, and whether it was renewed (the new contract / the letter).
            in_array($type, ['contract_renewal_case', ContractRenewalCase::class], true) => ['employee_id', 'contract_id', 'new_contract_id', 'letter_document_id'],
            default => [],
        };
    }

    private function isPrivate(string|int $key): bool
    {
        $name = strtolower((string) $key);

        if (in_array($name, self::PRIVATE_KEYS, true)) {
            return true;
        }

        foreach (self::PRIVATE_FRAGMENTS as $fragment) {
            if (str_contains($name, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
