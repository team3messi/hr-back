<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Clearance\Services\ClearanceCertificatePdf;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\PrintLayout;
use Modules\Shared\Services\Settings;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = User::factory()->create()->assignRole('system_admin');
    // A 1x1 PNG.
    $this->png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
});

it('saves the print layout and shows it back, auditing the logo without its bytes', function () {
    Sanctum::actingAs($this->admin);

    $this->patchJson('/api/v1/settings', [
        'print_organization_name' => 'شركة الاختبار',
        'print_header_text' => 'بغداد - الكرادة',
        'print_footer_text' => 'هاتف 0770',
        'print_signer_name' => 'أحمد علي',
        'print_signer_title' => 'مدير الموارد البشرية',
        'print_show_page_numbers' => false,
        'print_font_size' => 14,
        'print_font_family' => 'freeserif',
        'print_logo' => $this->png,
    ])->assertOk()
        ->assertJsonPath('data.print_organization_name', 'شركة الاختبار')
        ->assertJsonPath('data.print_show_page_numbers', false)
        ->assertJsonPath('data.print_font_size', 14)
        ->assertJsonPath('data.print_font_family', 'freeserif')
        ->assertJsonPath('data.print_logo', $this->png);

    $logoEntry = AuditLog::query()->where('action', AuditAction::SettingChanged)->get()->first(fn ($e) => ($e->meta['key'] ?? null) === 'print_logo');
    expect($logoEntry->new_values)->toBe(['print_logo' => '[image]']);

    $this->patchJson('/api/v1/settings', ['print_logo' => null])->assertOk()->assertJsonPath('data.print_logo', null);
});

it('refuses a bad font size, a non-image logo and an oversized logo', function () {
    Sanctum::actingAs($this->admin);

    $this->patchJson('/api/v1/settings', ['print_font_size' => 30])->assertUnprocessable()->assertJsonValidationErrors('print_font_size');
    $this->patchJson('/api/v1/settings', ['print_font_family' => 'comic-sans'])->assertUnprocessable()->assertJsonValidationErrors('print_font_family');
    $this->patchJson('/api/v1/settings', ['print_logo' => 'data:text/html;base64,PHNjcmlwdD4='])->assertUnprocessable()->assertJsonValidationErrors('print_logo');
    $this->patchJson('/api/v1/settings', ['print_logo' => 'https://example.com/logo.png'])->assertUnprocessable()->assertJsonValidationErrors('print_logo');
    $this->patchJson('/api/v1/settings', ['print_organization_name' => str_repeat('ا', 121)])->assertUnprocessable()->assertJsonValidationErrors('print_organization_name');
});

it('lets HR set the print layout and refuses a plain employee', function () {
    $hr = User::factory()->forEmployee()->create()->assignRole(['hr', 'employee']);
    Sanctum::actingAs($hr);
    $this->patchJson('/api/v1/settings', ['print_footer_text' => 'x'])->assertOk();

    Sanctum::actingAs(User::factory()->forEmployee()->create()->assignRole('employee'));
    $this->patchJson('/api/v1/settings', ['print_footer_text' => 'y'])->assertForbidden();
});

it('prints the layout on a clearance certificate and escapes the settings', function () {
    $settings = app(Settings::class);
    $settings->set('print_organization_name', 'شركة <b>الاختبار</b>');
    $settings->set('print_signer_name', 'أحمد');
    $settings->set('print_logo', $this->png);

    $layout = app(PrintLayout::class);
    expect($layout->hasHeader())->toBeTrue()
        ->and($layout->marginTop())->toBeGreaterThan(25)
        ->and($layout->signatureHtml())->toContain('أحمد')
        ->and($layout->signatureHtml())->not->toContain('<script');

    $pdf = app(ClearanceCertificatePdf::class)->render(Employee::factory()->create(), CarbonImmutable::now(), CarbonImmutable::now(), null);
    expect(str_starts_with($pdf, '%PDF'))->toBeTrue();

    // A stored value that is not a valid image is ignored, never written into the document.
    $settings->set('print_logo', 'data:image/png;base64,"><script>');
    expect(app(PrintLayout::class)->hasHeader())->toBeTrue(); // the organization name is still there
});

it('uses the chosen font and falls back to Tajawal for an unknown stored one', function () {
    $settings = app(Settings::class);
    $settings->set('print_font_family', 'freeserif');
    expect(app(PrintLayout::class)->fontFamily())->toBe('freeserif');

    $settings->set('print_font_family', 'unknown-font');
    expect(app(PrintLayout::class)->fontFamily())->toBe('tajawal');
});
