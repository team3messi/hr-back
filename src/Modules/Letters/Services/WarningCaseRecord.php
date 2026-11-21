<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Models\Warning;

/**
 * PDF §6: the case record archived into the employee file when HR informs them, approved OR rejected: the incident,
 * the employee's response (or that none came within the window), the decision, its level and note, and the dates.
 * Arabic, escaped (the response is the employee's own text).
 */
final class WarningCaseRecord
{
    public static function rendered(Warning $warning): RenderedLetter
    {
        $decision = $warning->decision === WarningDecision::Approved ? 'اعتماد' : 'رفض';
        $level = $warning->proposed_level !== null ? __('letters.levels.'.$warning->proposed_level->value, [], 'ar') : '—';
        $lines = [
            'رقم القضية: '.($warning->number ?? '—'),
            'تاريخ الواقعة: '.$warning->incident_date->toDateString(),
            'وصف الواقعة: '.$warning->description,
            'رد الموظف: '.($warning->employee_response ?? 'لم يُقدّم رد خلال المهلة'),
            'تاريخ الرد: '.($warning->responded_at?->toDateString() ?? '—'),
            'القرار: '.$decision.($warning->decision === WarningDecision::Approved ? ' — '.(is_string($level) ? $level : '') : ''),
            'ملاحظة القرار: '.($warning->decision_note ?? '—'),
            'تاريخ القرار: '.($warning->decided_at?->toDateString() ?? '—'),
        ];

        return new RenderedLetter(LetterKind::Warning, null, 'سجل قضية إنذار', LetterText::toHtml(implode("\n", $lines)));
    }
}
