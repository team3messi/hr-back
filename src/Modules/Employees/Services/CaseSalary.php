<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Owner decision M-6 (narrow exception to F6): the decider of an OPEN renewal or termination case sees that one
 * employee's current salary ON THE CASE only, while the case awaits their decision; every such view is audited (never
 * the value). Free-text notes on these cases must not carry the employee's salary figure.
 */
final readonly class CaseSalary
{
    /** Thousands separators accepted between digit groups: comma, dot, (narrow / no-break) space, Arabic "٬" and "،". */
    private const string SEPARATORS = ',. \x{00A0}\x{202F}\x{066C}\x{060C}\x{066B}';

    public function __construct(private AuditLogger $audit) {}

    /** The current salary (active contract) of the employee, or null. */
    public function current(string $employeeId): ?string
    {
        return Employee::query()->find($employeeId)?->activeContract?->salary;
    }

    /**
     * Returns the salary for the decider of $case and writes the audit row (subject = the case, never the value).
     *
     * @param  'renewal'|'termination'  $kind
     */
    public function reveal(Model $case, string $employeeId, string $kind): ?string
    {
        $this->audit->record(AuditAction::SalaryViewed, $case, meta: ['case' => $kind, 'employee_id' => $employeeId]);

        return $this->current($employeeId);
    }

    /**
     * 422 on $field when $text carries one of the given salary amounts (plain digits, grouped with separators,
     * Arabic-Indic or Persian digits, with or without decimals).
     *
     * @param  list<string|null>  $salaries
     */
    public function assertNotInText(?string $text, array $salaries, string $field): void
    {
        if ($text !== null && $this->mentions($text, $salaries)) {
            throw ValidationException::withMessages([$field => __('employees.salary_in_note')]);
        }
    }

    /** @param  list<string|null>  $salaries */
    public function mentions(string $text, array $salaries): bool
    {
        $targets = [];
        foreach (array_filter($salaries, fn (?string $s): bool => $s !== null && $s !== '') as $salary) {
            [$int, $dec] = array_pad(explode('.', $salary, 2), 2, '');
            $int = ltrim($int, '0');
            if ($int === '' && trim($dec, '0') === '') {
                continue; // a zero salary is no secret figure
            }
            $targets[$int] = true;
            if (trim($dec, '0') !== '') { // e.g. 1500000.50 is also written 1,500,000.5 or 1,500,000.50
                $targets[$int.rtrim($dec, '0')] = true;
                $targets[$int.$dec] = true;
            }
        }

        if ($targets === []) {
            return false;
        }

        $normalized = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        preg_match_all('/\d+(?:['.self::SEPARATORS.']\d+)*/u', $normalized, $matches);

        foreach ($matches[0] as $token) {
            $groups = preg_split('/['.self::SEPARATORS.']/u', $token) ?: [];
            // Every run of consecutive digit groups (separate numbers written side by side must not hide the figure).
            for ($start = 0, $n = count($groups); $start < $n; $start++) {
                $joined = '';
                for ($end = $start; $end < $n; $end++) {
                    $joined .= $groups[$end];
                    if (isset($targets[ltrim($joined, '0')])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
