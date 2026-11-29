<?php

declare(strict_types=1);

require_once __DIR__.'/../../Security/StoreImport/StoreImportSupport.php';

/*
| The items sheet accepts the app's own words for the type ("استهلاكية" / "قابلة للإرجاع") as well as the workbook's.
*/

it('accepts the type as written on the app screens', function (string $word) {
    $this->travelTo('2026-11-25 10:00:00');
    $s = siWorld();
    $id = siImport($s['hr'], siXlsx([siItem('دفتر '.uniqid(), 4, ['النوع' => $word])]));

    $codes = collect(siRows($s['hr'], $id, 'items'))->flatMap(fn (array $row): array => array_column($row['messages'], 'code'))->all();

    expect($codes)->not->toContain('unknown_kind');
})->with(['استهلاكية', 'قابلة للإرجاع', 'مستهلكة', 'مستردة']);
