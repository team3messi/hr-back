<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Exports/. export decision item 4 (formula injection, PDF injection).
 * Code: src/Modules/Exports/Services/CellValue.php:68-71 guards only the FIRST byte (= + - @ \t \r);
 * XlsxExportWriter.php:61 writes every text as a StringCell; PdfExportWriter.php:44-64 escapes with e.
 * Variants not in the guard list: leading space / NBSP / LF before '=', full-width '＝' (U+FF1D), trailing text.
 * In xlsx a StringCell is never evaluated, so the SAFE behaviour is: no formula cell, no <f> element, and the text
 * exactly as the list returned it (no silent change). Expected to PASS (guard); a failure means a writer regression.
 * PDF: names with HTML / mPDF tags (<script>, <img src=http…>, <pagebreak>, RTL override) → the PDF builds (done), no
 * 5xx / internal failure.
 */

use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('BYPASS formula variants: whitespace / full-width / LF before "=" never become formulas and stay literal', function () {
    $payloads = [' =1+1', "\u{00A0}=1+1", "\n=1+1", '＝1+1', '＋1', 'a=1+1', ' @SUM(A1)'];
    foreach ($payloads as $p) {
        Employee::factory()->inDepartment($this->x->w->it)->create(['full_name_ar' => $p, 'full_name_en' => $p]);
    }
    $path = expDownload($this->hr, expRun($this->hr, 'employees', []));
    expAssertNoFormula($path);
    $all = explode("\x1F", expAllText($path));
    foreach ($payloads as $p) {
        // Security review: a leading-space value may come out trimmed and/or "'"-prefixed (safe); only "dropped" or "a formula" fail.
        $variants = [$p, "'".$p, trim($p), "'".trim($p), "'".ltrim($p)];
        expect(array_intersect($variants, $all))->not->toBeEmpty('BYPASS: the value '.json_encode($p).' was dropped from the xlsx');
    }
});

it('BYPASS PDF: names carrying HTML / mPDF tags or bidi overrides build a PDF (escaped), never a 5xx or internal failure', function () {
    foreach (['<script>alert(1)</script>', '<img src="http://127.0.0.1:9/x.png">', '<pagebreak /><h1>X</h1>', "\u{202E}gnp.exe", '&lt;b&gt;'] as $p) {
        Employee::factory()->inDepartment($this->x->w->it)->create(['full_name_ar' => $p, 'full_name_en' => $p]);
    }
    $id = expRun($this->hr, 'employees', [], 'pdf');
    expect(DB::table('exports')->where('id', $id)->value('error_code'))->toBeNull();
    $file = expFetch(expLinkUrl(expLink($this->hr, $id)->assertOk()));
    expect($file->status())->toBe(200)
        ->and(str_starts_with(expBody($file), '%PDF'))->toBeTrue();
    expect(preg_match('/\/URI\s*\(http:\/\/127\.0\.0\.1:9/', expBody($file)))->toBe(0, 'BYPASS: an injected link became a PDF link annotation');
});
