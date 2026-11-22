<?php

declare(strict_types=1);

use Modules\Employees\Services\CaseSalary;

/* M-6: the salary figure is detected in free text in its usual spellings, without false positives. */

it('detects the salary figure in its usual spellings', function (string $text) {
    expect(app(CaseSalary::class)->mentions($text, ['1500000.00']))->toBeTrue();
})->with(['1500000', '1,500,000 IQD', 'at 1.500.000', '1 500 000', '1٬500٬000', '١٥٠٠٠٠٠', '1500000.00', '۱۵۰۰۰۰۰', 'year 2026 1500000', '0001500000']);

it('ignores other numbers and text without a salary', function (string $text, array $salaries) {
    expect(app(CaseSalary::class)->mentions($text, $salaries))->toBeFalse();
})->with([
    ['Approved for 12 months', ['1500000.00']],
    ['15000000', ['1500000.00']],
    ['150000000', ['1500000.00']],
    ['500000', ['1500000.00']],
    ['anything 1500000', [null]],
    ['0', ['0.00']],
]);

it('handles decimal salaries', function () {
    $salary = app(CaseSalary::class);
    expect($salary->mentions('1,500,000.5', ['1500000.50']))->toBeTrue()
        ->and($salary->mentions('1500000.50', ['1500000.50']))->toBeTrue()
        ->and($salary->mentions('1500000', ['1500000.50']))->toBeTrue();
});
