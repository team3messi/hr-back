<?php

declare(strict_types=1);

/*
 * Shared support for the store-workbook import specs (decisions SI-D1–SI-D9, docs/DECISIONS.md; FULL tier, security review, 2026-11-23).
 * Not a test file. Every contract name the plan leaves open is fixed HERE ONLY (the security review's picks, sent to the project);
 * if a builder's name differs, adjust this file, never the rules in the specs.
 *
 * PICKED CONTRACT (not fixed by the plan; CONFIRMED 2026-11-23):
 * - GET store/imports/{id} → data {id, status, file_name, update_details, rows: [{sheet, row, status, candidates?}]}
 * status: processing | preview_ready | applied | failed | expired
 * rows[].sheet: "items" (رصيد المواد) | "handovers" (حركة التسليم); rows[].row = the Excel row number (header = 1)
 * rows[].status: ok | skipped | error | warning | needs_choice; candidates: [{id, employee_number, name}] only
 * - PATCH store/imports/{id}/choices {choices: [{sheet, row, employee_id? | department_id? | accept_suggestion?: true | skip?: true}]}
 * - POST store/imports/{id}/confirm → 200 {data.status: applied}; any row still in `error` (or a re-validation error)
 * → 422 and NOTHING written (all-or-nothing); an expired preview → 409 {code: import_expired} for the uploader
 * (choices too), 404 for anyone else, 404 once pruned (DECIDED); nothing written
 * - settings keys: store_import_max_mb, store_import_max_rows
 * - the expiry sweep: artisan `store:imports-prune` (expired previews → status expired, file deleted)
 * - disputes: POST custody/import-disputes {import_id, custody_record_ids: [...], reason};
 * POST custody/import-disputes/{id}/reject {note}; …/uphold {note, action: close | transfer, holder_type?, holder_id?}
 * - the summary notification kind: custody_import_summary
 * - the export list key: store_workbook
 */

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Helper\Escaper\XLSX;
use OpenSpout\Writer\XLSX\Writer;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';
require_once dirname(__DIR__, 2).'/Feature/Employees/Support/helpers.php';

if (! function_exists('siWorld')) {
    define('SI_ITEMS', 'رصيد المواد');
    define('SI_HANDOVERS', 'حركة التسليم');
    define('SI_ITEM_HEADERS', ['ت', 'اسم المادة', 'الكمية الداخلة للمخزن', 'مجموع الكمية المسلّمة', 'العدد المتبقي', 'ملاحظات',
        'تاريخ الإدخال', 'الفئة', 'الوحدة', 'النوع', 'تتبع الأرقام التسلسلية', 'الحد الأدنى']);
    define('SI_HANDOVER_HEADERS', ['ت', 'اسم المادة', 'الكمية المسلّمة', 'اسم المستلم', 'القسم', 'تاريخ التسليم', 'التوقيع', 'ملاحظات',
        'الرقم الوظيفي', 'رقم التسليم']);

    /** stSetup (department, manager, employee, admin + hr (HR), keeper) + ceo, deputy, sysadmin, an outsider. */
    function siWorld(): array
    {
        $s = stSetup();
        $s['ceo'] = userWithRoles([Role::Ceo]);
        $s['deputy'] = userWithRoles([Role::DeputyCeo]);
        $s['sysadmin'] = userWithRoles([Role::SystemAdmin], withEmployee: false);
        $s['outsider'] = userWithRoles();
        $s['keeper2'] = userWithRoles([Role::Storekeeper]);

        // Setup (flake fix, 2026-11-24): faker's ar_SA names can collide between the ~15 world employees, and D7
        // matching then (correctly) answers ambiguous_name. Every world employee gets a unique random Arabic name,
        // three words with no shared token; models in $s are refreshed so $s[...]->full_name_ar reads the new name.
        foreach (Employee::query()->withTrashed()->pluck('id') as $id) {
            DB::table('employees')->where('id', $id)->update(['full_name_ar' => siUniqueName()]);
        }
        foreach ($s as $value) {
            if ($value instanceof Model && $value->exists) {
                $value->refresh();
            }
        }

        return $s;
    }

    /** A random three-word Arabic name (5 letters a word): unique within a test world for all practical purposes. */
    function siUniqueName(): string
    {
        $letters = preg_split('//u', 'بتثجحخدذرزسشصضطظعغفقكلمن', -1, PREG_SPLIT_NO_EMPTY);
        $word = fn (): string => implode('', array_map(fn (): string => $letters[random_int(0, count($letters) - 1)], range(1, 5)));

        return $word().' '.$word().' '.$word();
    }

    function siAs(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    /**
     * Writes a workbook to a temp file. $items / $handovers: rows as [header => value|Cell]; null = sheet absent.
     */
    function siXlsx(?array $items, ?array $handovers = null): string
    {
        $path = sys_get_temp_dir().'/si-'.bin2hex(random_bytes(6)).'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;
        foreach ([[SI_ITEMS, SI_ITEM_HEADERS, $items], [SI_HANDOVERS, SI_HANDOVER_HEADERS, $handovers]] as [$name, $headers, $rows]) {
            if ($rows === null) {
                continue;
            }
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($name);
            $first = false;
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
        }
        $writer->close();
        siInjectCachedValues($path, array_merge($items ?? [], $handovers ?? []));

        return $path;
    }

    /**
     * OpenSpout writes a FormulaCell as <f> only, never its cached <v> (WorksheetManager). Excel files carry the cached
     * value, so the fixture adds it: <v> after <f>, with t="str" for text (setup only; the parser must read <v>).
     */
    function siInjectCachedValues(string $path, array $rows): void
    {
        $escaper = new XLSX;
        $cached = [];
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if ($cell instanceof FormulaCell && $cell->getComputedValue() !== null) {
                    $cached[$escaper->escape(substr($cell->getValue(), 1))] = $cell->getComputedValue();
                }
            }
        }
        if ($cached === []) {
            return;
        }
        $zip = new ZipArchive;
        $zip->open($path);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! str_starts_with($name, 'xl/worksheets/sheet')) {
                continue;
            }
            $xml = (string) $zip->getFromName($name);
            foreach ($cached as $formula => $value) {
                $isText = is_string($value);
                $xml = (string) preg_replace_callback('/(<c [^>]*?)><f>'.preg_quote($formula, '/').'<\/f><\/c>/u',
                    fn (array $m): string => $m[1].($isText ? ' t="str"' : '').'><f>'.$formula.'</f><v>'.$escaper->escape((string) $value).'</v></c>', $xml);
            }
            $zip->addFromString($name, $xml);
        }
        $zip->close();
    }

    function siUpload(User $u, string $path, bool $updateDetails = false, string $name = 'store.xlsx'): TestResponse
    {
        siAs($u);

        return test()->withHeaders(['Accept' => 'application/json'])->post('/api/v1/store/imports', [
            'file' => new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'update_details' => $updateDetails ? '1' : '0',
        ]);
    }

    /** Uploads and returns the import id (202 required; a small file is preview_ready at once). */
    function siImport(User $u, string $path, bool $updateDetails = false): string
    {
        $r = siUpload($u, $path, $updateDetails);
        expect($r->status())->toBe(202, 'STORE-IMPORT: POST store/imports answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));
        $id = (string) $r->json('data.id');
        expect(siShow($u, $id)->json('data.status'))->toBe('preview_ready', 'STORE-IMPORT: a small file is not preview_ready at once');

        return $id;
    }

    function siShow(User $u, string $id): TestResponse
    {
        siAs($u);

        return test()->getJson("/api/v1/store/imports/{$id}");
    }

    /** @return list<array<string, mixed>> the preview rows of a sheet */
    function siRows(User $u, string $id, ?string $sheet = null): array
    {
        $rows = array_values((array) siShow($u, $id)->json('data.rows'));

        return $sheet === null ? $rows : array_values(array_filter($rows, fn (array $r): bool => ($r['sheet'] ?? null) === $sheet));
    }

    /** The status of one preview row (sheet + Excel row number). */
    function siRowStatus(User $u, string $id, string $sheet, int $row): ?string
    {
        foreach (siRows($u, $id, $sheet) as $r) {
            if ((int) ($r['row'] ?? 0) === $row) {
                return $r['status'] ?? null;
            }
        }

        return null;
    }

    function siChoices(User $u, string $id, array $choices): TestResponse
    {
        siAs($u);

        return test()->patchJson("/api/v1/store/imports/{$id}/choices", ['choices' => $choices]);
    }

    function siConfirm(User $u, string $id): TestResponse
    {
        siAs($u);
        DB::beginTransaction();
        try {
            $r = test()->postJson("/api/v1/store/imports/{$id}/confirm");
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $r;
    }

    /** A snapshot of everything an import may write (for the all-or-nothing checks). */
    function siFootprint(): array
    {
        return [
            'items' => DB::table('store_items')->count(),
            'categories' => DB::table('store_categories')->count(),
            'handovers' => DB::table('handovers')->count(),
            'custody' => DB::table('custody_records')->count(),
            'movements' => DB::table('stock_movements')->count(),
            'stock' => (string) DB::table('store_items')->sum('current_stock'),
        ];
    }

    /** A handover-sheet row. */
    function siHo(string $item, $qty, string $recipient = '', string $dept = '', string $date = '2026-11-10', string $number = '', string $empNo = ''): array
    {
        return ['اسم المادة' => $item, 'الكمية المسلّمة' => $qty, 'اسم المستلم' => $recipient, 'القسم' => $dept, 'تاريخ التسليم' => $date,
            'الرقم الوظيفي' => $empNo, 'رقم التسليم' => $number];
    }

    /** An items-sheet row. */
    function siItem(string $name, $qty, array $extra = []): array
    {
        return ['اسم المادة' => $name, 'الكمية الداخلة للمخزن' => $qty, ...$extra];
    }
}
