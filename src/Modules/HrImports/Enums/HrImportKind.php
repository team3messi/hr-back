<?php

declare(strict_types=1);

namespace Modules\HrImports\Enums;

use Modules\HrImports\Contracts\HrImportKindHandler;
use Modules\HrImports\Kinds\ContractsKind;
use Modules\HrImports\Kinds\EmployeesKind;
use Modules\HrImports\Kinds\OpeningBalancesKind;

/**
 * What an HR go-live import loads. Each kind reads ONE sheet (by its Arabic name) whose header row names the columns;
 * the handler validates and applies the rows through the single endpoints' own actions.
 */
enum HrImportKind: string
{
    case Employees = 'employees';
    case OpeningBalances = 'opening-balances';
    case Contracts = 'contracts';

    /** The sheet the template has and the reader looks for. */
    public function sheet(): string
    {
        return match ($this) {
            self::Employees => 'الموظفون',
            self::OpeningBalances => 'الأرصدة الافتتاحية',
            self::Contracts => 'العقود',
        };
    }

    /**
     * The header row, in order: Arabic header → field.
     *
     * @return array<string, string>
     */
    public function columns(): array
    {
        return match ($this) {
            self::Employees => [
                'الرقم الوظيفي' => 'employee_number', 'الاسم بالعربية' => 'full_name_ar', 'الاسم بالإنجليزية' => 'full_name_en',
                'الجنس' => 'gender', 'رمز القسم' => 'department_code', 'المسمى الوظيفي' => 'job_title', 'مدير القسم' => 'is_manager',
                'تاريخ التعيين' => 'hire_date', 'نوع التوظيف' => 'employment_type', 'الجوال' => 'phone', 'البريد الإلكتروني' => 'email',
                'بريد الحساب' => 'account_email',
            ],
            self::OpeningBalances => [
                'الرقم الوظيفي' => 'employee_number', 'نوع الإجازة' => 'leave_type', 'الرصيد المستحق' => 'entitled', 'الرصيد المرحّل' => 'carried_over',
            ],
            self::Contracts => [
                'الرقم الوظيفي' => 'employee_number', 'نوع العقد' => 'type', 'تاريخ البداية' => 'starts_on', 'تاريخ النهاية' => 'ends_on',
                'الراتب' => 'salary', 'ملاحظات' => 'notes',
            ],
        };
    }

    /**
     * Columns the header row must have.
     *
     * @return list<string>
     */
    public function requiredFields(): array
    {
        return match ($this) {
            self::Employees => ['employee_number', 'full_name_ar', 'department_code', 'job_title'],
            self::OpeningBalances => ['employee_number', 'leave_type', 'entitled'],
            self::Contracts => ['employee_number', 'type', 'starts_on'],
        };
    }

    /** Whether the upload needs `as_of` (the date the opening balances are as of). */
    public function needsAsOf(): bool
    {
        return $this === self::OpeningBalances;
    }

    /**
     * The kind's row handler (validate + apply).
     *
     * @return class-string<HrImportKindHandler>
     */
    public function handler(): string
    {
        return match ($this) {
            self::Employees => EmployeesKind::class,
            self::Contracts => ContractsKind::class,
            self::OpeningBalances => OpeningBalancesKind::class,
        };
    }
}
