<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

/**
 * What a letter template is for (one ACTIVE template per kind, G1). The placeholders each kind may use are listed
 * by placeholders(); `{{name}}` in a template body is replaced by the value, HTML-escaped.
 */
enum LetterKind: string
{
    case ThankYou = 'thank_you';
    case WarningNote = 'warning_note';       // لفت نظر (L2)
    case Warning = 'warning';                // إنذار
    case FinalWarning = 'final_warning';     // إنذار نهائي
    case ContractRenewal = 'contract_renewal';         // slave3 (G2)
    case ContractNonRenewal = 'contract_non_renewal';  // slave3 (G2)

    /** Placeholders available in every letter. */
    public const array COMMON_PLACEHOLDERS = [
        'employee_name', 'employee_number', 'department', 'job_title', 'number', 'date',
    ];

    /** @return list<string> every placeholder this kind's templates may use (common + specific) */
    public function placeholders(): array
    {
        $specific = match ($this) {
            self::ThankYou => ['reason'],
            self::WarningNote, self::Warning, self::FinalWarning => ['incident_date', 'incident_description', 'decision_note'],
            self::ContractRenewal => ['contract_end_date', 'new_end_date', 'note'],
            self::ContractNonRenewal => ['contract_end_date', 'note'],
        };

        return [...self::COMMON_PLACEHOLDERS, ...$specific];
    }
}
