<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

require_once __DIR__.'/StoreHelpers.php';
require_once dirname(__DIR__).'/Employees/Support/helpers.php';

function tplAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

/** Downloads the blank template and returns its local copy. */
function tplDownload(User $u, string $template): string
{
    tplAs($u);
    $r = test()->get('/api/v1/store/imports/template?template='.$template);
    $r->assertOk();
    expect((string) $r->headers->get('Cache-Control'))->toContain('no-store');
    $path = sys_get_temp_dir().'/tpl-test-'.bin2hex(random_bytes(4)).'.xlsx';
    file_put_contents($path, $r->streamedContent());

    return $path;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->s = stSetup();
});

it('downloads blank templates and re-uploads them as previews with no rows and no errors', function (string $template, string $who) {
    $u = $this->s[$who];
    $path = tplDownload($u, $template);
    tplAs($u);
    $r = test()->withHeaders(['Accept' => 'application/json'])->post('/api/v1/store/imports', [
        'file' => new UploadedFile($path, 'blank.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        'template' => $template,
    ]);
    expect($r->status())->toBe(202, (string) $r->getContent());
    tplAs($u);
    $show = test()->getJson('/api/v1/store/imports/'.$r->json('data.id'))->assertOk();
    expect($show->json('data.status'))->toBe('preview_ready')
        ->and($show->json('data.rows'))->toBe([]);
})->with([['store', 'keeper'], ['store', 'hr'], ['rooms', 'hr']]);

it('gives the template only to those who may upload it', function () {
    $employee = $this->s['user'];
    tplAs($employee);
    test()->get('/api/v1/store/imports/template')->assertForbidden();
    tplAs($this->s['keeper']); // store.import, but not inventory.manage
    test()->get('/api/v1/store/imports/template?template=rooms')->assertForbidden();
    tplAs($this->s['hr']);
    test()->getJson('/api/v1/store/imports/template?template=other')->assertUnprocessable();
});
