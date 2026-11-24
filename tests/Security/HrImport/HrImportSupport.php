<?php

declare(strict_types=1);

/*
 * Shared support for the HR go-live import specs (owner request, 2026-11-24; FULL tier, security review). Not a test
 * file. The same pattern as the store-workbook import (tests/Security/StoreImport, review record §14).
 * Every contract name the request leaves open is fixed HERE ONLY (the security review's picks); if the builder's
 * names differ, adjust this file, never the rules in the specs.
 *
 * PICKED CONTRACT (review's picks, 2026-11-24; to confirm with the builder):
 * - permission `hr_imports.manage`: HR by default; SENSITIVE (CEO-only to add or remove: it creates employees,
 *   accounts and salaries, i.e. the powers of employees.manage, accounts.manage and contracts.manage together).
 * - kinds: employees | opening-balances | contracts.
 * - GET  hr-imports/{kind}/template → the xlsx template: one sheet named HI_SHEETS[kind], header row = HI_HEADERS[kind].
 * - POST hr-imports/{kind} multipart {file, as_of (Y-m-d; opening-balances only, required)} → 202 {data: {id, status}};
 *   a small file is preview_ready at once.
 * - GET  hr-imports/{id} → {data: {id, kind, status, file_name, rows: [{row, status, errors?, conflict?}]}};
 *   status: processing | preview_ready | applied | failed | expired; rows[].row = the Excel row (header = 1);
 *   rows[].status: ok | error | needs_choice | skipped.
 * - PATCH hr-imports/{id}/choices {choices: [{row, action: skip | update}]} (update: employees only, an existing
 *   employee number; the other kinds offer skip only).
 * - POST hr-imports/{id}/confirm → 200 {data.status: applied}; a row in error or still needs_choice, or a
 *   re-validation error → 422 and NOTHING written (all-or-nothing).
 * - Only the uploader, while holding the permission, reads, chooses and confirms; anyone else 404 (as the store import).
 * - File rules: .xlsx by content, the store import's limits (settings store_import_max_mb, store_import_max_rows).
 * - Audit actions `hr_import.uploaded` and `hr_import.applied`, meta {kind, file_name, rows_total, rows_applied,
 *   rows_skipped}; never a cell value.
 * - Accounts (owner, 2026-11-24): an account email creates the account as the single endpoint does (temporary
 *   password, must_change_password); confirm returns each new account's temporary password ONCE:
 *   data.accounts: [{employee_number, email, temporary_password}]; never stored, audited, logged or shown again.
 * - Cell values: department by its code, job title by its Arabic name, leave type by its Arabic name; gender and
 *   employment / contract type by their codes (male, permanent, …); the manager flag "نعم"; dates Y-m-d.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\JobTitle;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/StoreImport/StoreImportSupport.php'; // siInjectCachedValues (cached formula values)

if (! function_exists('hiWorld')) {
    define('HI_PERMISSION', 'hr_imports.manage');
    define('HI_SHEETS', ['employees' => 'الموظفون', 'opening-balances' => 'الأرصدة الافتتاحية', 'contracts' => 'العقود']);
    define('HI_HEADERS', [
        'employees' => ['الرقم الوظيفي', 'الاسم بالعربية', 'الاسم بالإنجليزية', 'الجنس', 'رمز القسم', 'المسمى الوظيفي', 'مدير القسم',
            'تاريخ التعيين', 'نوع التوظيف', 'الجوال', 'البريد الإلكتروني', 'بريد الحساب'],
        'opening-balances' => ['الرقم الوظيفي', 'نوع الإجازة', 'الرصيد المستحق', 'الرصيد المرحّل'],
        'contracts' => ['الرقم الوظيفي', 'نوع العقد', 'تاريخ البداية', 'تاريخ النهاية', 'الراتب', 'ملاحظات'],
    ]);

    /**
     * CoreWorld (gm ⊃ it, hrd, ops; HR = $hr, a second HR member $hr2; the CEO, the Deputy, the system admin, the IT
     * head) + a job title, an accrual leave type and a leave type without a balance. OPS has no manager; IT is headed by
     * the IT manager.
     */
    function hiWorld(): stdClass
    {
        $w = CoreWorld::build();
        $x = new stdClass;
        $x->w = $w;
        $x->hr2 = CoreWorld::user($w->hrd, ['hr']);
        $x->keeper = CoreWorld::user($w->ops, ['storekeeper']);
        $x->jobTitle = JobTitle::factory()->create(['name_ar' => 'محاسب استيراد']);
        $x->annual = LeaveType::factory()->accrual()->create(['name_ar' => 'سنوية استيراد']);
        $x->plain = LeaveType::factory()->create(['name_ar' => 'بلا رصيد استيراد']);
        $x->ops = $w->ops->fresh();
        $x->it = $w->it->fresh();

        return $x;
    }

    function hiNumber(User $u): string
    {
        return (string) $u->fresh()->employee->employee_number;
    }

    function hiAs(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    /** Writes a one-sheet workbook for $kind; rows as [header => value|Cell]. */
    function hiXlsx(string $kind, array $rows, ?string $sheet = null): string
    {
        $path = sys_get_temp_dir().'/hi-'.bin2hex(random_bytes(6)).'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet ?? HI_SHEETS[$kind]);
        $headers = HI_HEADERS[$kind];
        $writer->addRow(new Row(array_map(fn (string $h): Cell => new StringCell($h, null), $headers)));
        foreach ($rows as $row) {
            $writer->addRow(new Row(array_map(function (string $h) use ($row): Cell {
                $v = $row[$h] ?? null;

                return match (true) {
                    $v instanceof Cell => $v,
                    $v === null => new EmptyCell(null, null),
                    is_int($v), is_float($v) => new NumericCell($v, null),
                    default => new StringCell((string) $v, null),
                };
            }, $headers)));
        }
        $writer->close();
        siInjectCachedValues($path, $rows);

        return $path;
    }

    function hiUpload(User $u, string $kind, string $path, array $extra = [], string $name = 'import.xlsx'): TestResponse
    {
        hiAs($u);

        return test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/hr-imports/{$kind}", [
            'file' => new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ...$extra,
        ]);
    }

    /** Uploads and returns the import id (202 required; a small file is preview_ready at once). */
    function hiImport(User $u, string $kind, string $path, array $extra = []): string
    {
        $r = hiUpload($u, $kind, $path, $extra);
        expect($r->status())->toBe(202, "HR-IMPORT: POST hr-imports/{$kind} answered ".$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));
        $id = (string) $r->json('data.id');
        expect(hiShow($u, $id)->json('data.status'))->toBe('preview_ready', 'HR-IMPORT: a small file is not preview_ready at once');

        return $id;
    }

    function hiShow(User $u, string $id): TestResponse
    {
        hiAs($u);

        return test()->getJson("/api/v1/hr-imports/{$id}");
    }

    function hiRowStatus(User $u, string $id, int $row): ?string
    {
        foreach ((array) hiShow($u, $id)->json('data.rows') as $r) {
            if ((int) ($r['row'] ?? 0) === $row) {
                return $r['status'] ?? null;
            }
        }

        return null;
    }

    function hiChoices(User $u, string $id, array $choices): TestResponse
    {
        hiAs($u);

        return test()->patchJson("/api/v1/hr-imports/{$id}/choices", ['choices' => $choices]);
    }

    function hiConfirm(User $u, string $id): TestResponse
    {
        hiAs($u);
        DB::beginTransaction();
        try {
            $r = test()->postJson("/api/v1/hr-imports/{$id}/confirm");
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $r;
    }

    /** Everything an HR import may write (for the all-or-nothing checks). */
    function hiFootprint(): array
    {
        return [
            'employees' => DB::table('employees')->count(),
            'users' => DB::table('users')->count(),
            'manager_links' => DB::table('departments')->whereNotNull('manager_employee_id')->count(),
            'ledger' => DB::table('leave_balance_entries')->count(),
            'contracts' => DB::table('contracts')->count(),
            'employee_names' => (string) DB::table('employees')->orderBy('id')->pluck('full_name_ar')->implode('|'),
        ];
    }

    /** A valid new-employee row. */
    function hiEmp(string $number, string $deptCode, string $jobTitle, array $extra = []): array
    {
        return [
            'الرقم الوظيفي' => $number, 'الاسم بالعربية' => 'موظف '.$number, 'الاسم بالإنجليزية' => 'Employee '.$number,
            'الجنس' => 'male', 'رمز القسم' => $deptCode, 'المسمى الوظيفي' => $jobTitle, 'تاريخ التعيين' => '2026-01-01',
            'نوع التوظيف' => 'permanent', 'الجوال' => '0500000000', 'البريد الإلكتروني' => "e{$number}@example.test", ...$extra,
        ];
    }

    function hiBal(string $number, string $leaveType, $entitled, $carried = 0): array
    {
        return ['الرقم الوظيفي' => $number, 'نوع الإجازة' => $leaveType, 'الرصيد المستحق' => $entitled, 'الرصيد المرحّل' => $carried];
    }

    function hiCon(string $number, string $start, ?string $end, $salary, string $type = 'fixed_term', string $notes = ''): array
    {
        return ['الرقم الوظيفي' => $number, 'نوع العقد' => $type, 'تاريخ البداية' => $start, 'تاريخ النهاية' => $end, 'الراتب' => $salary, 'ملاحظات' => $notes];
    }
}
