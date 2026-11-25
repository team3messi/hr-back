<?php

declare(strict_types=1);

use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Modules\Complaints\Actions\Attachments\CreateComplaintAttachmentLink;
use Modules\Documents\Actions\CreateDocumentDownloadLink;
use Modules\Employees\Services\PrivateFiles;
use Modules\Exports\Actions\CreateExportDownloadLink;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\CreateLetterPdfLink;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Store\Actions\CreateHandoverPrintLink;

/*
 * L-A3: a signed file link opens only while its requester's account is usable (active, no pending temporary password),
 * and EVERY signed route carries that check.
 */
beforeEach(function () {
    Route::middleware(['signed', EnsureSignedRequesterUsable::class])->get('api/v1/__la3/{thing}', fn () => response()->json(['ok' => true]))->name('la3.echo');
    Route::middleware(['signed', EnsureSignedRequesterUsable::class.':user'])->get('api/v1/__la3-user/{thing}', fn () => response()->json(['ok' => true]))->name('la3.echo-user');
    Route::middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])->get('api/v1/__la3-404/{thing}', fn () => response()->json(['ok' => true]))->name('la3.echo-404');
    Route::getRoutes()->refreshNameLookups();
    $this->user = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
    $this->link = fn (string $route = 'la3.echo', string $param = 'by'): string => URL::temporarySignedRoute($route, now()->addMinutes(EnsureSignedRequesterUsable::LINK_MINUTES), ['thing' => 'x', $param => $this->user->id, 'pw' => EnsureSignedRequesterUsable::passwordStamp($this->user)]);
});

it('opens for a usable requester (by, or a custom parameter name)', function () {
    $this->get(($this->link)())->assertOk();
    $this->get(($this->link)('la3.echo-user', 'user'))->assertOk();
});

it('stops a link minted before the requester got a temporary password or was disabled', function (array $change) {
    $url = ($this->link)();
    $this->user->forceFill($change)->save();

    $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'signed_link_unusable');
})->with(['admin reset' => [['password' => 'T3mp-issued-pass']], 'disabled' => [['is_active' => false]]]); // V36: a reset changes the password (no flag)

it('answers 404 instead on routes whose rule hides an unusable signer as unknown', function () {
    $url = ($this->link)('la3.echo-404');
    $this->user->forceFill(['is_active' => false])->save(); // V36: the flag no longer makes a signer unusable

    $this->getJson($url)->assertNotFound();
});

it('refuses a link issued before the requester\'s last password change, with the route\'s status, and opens one issued after', function () {
    $before = ($this->link)();
    $before404 = ($this->link)('la3.echo-404');
    $this->travel(1)->minutes();
    $this->user->forceFill(['password_changed_at' => now()])->save();

    $this->getJson($before)->assertForbidden()->assertJsonPath('code', 'signed_link_unusable');
    $this->getJson($before404)->assertNotFound();

    $this->travel(1)->seconds();
    $this->get(($this->link)())->assertOk();
});

it('refuses a link minted with an older password (same second, no clock involved) or without a stamp', function () {
    $url = ($this->link)();
    $this->user->forceFill(['password' => 'Another-Passw0rd-2026!'])->save();

    $this->getJson($url)->assertForbidden();
    $this->get(($this->link)())->assertOk();
    $this->getJson(URL::temporarySignedRoute('la3.echo', now()->addMinutes(5), ['thing' => 'x', 'by' => $this->user->id]))->assertForbidden();
    expect(($this->link)())->not->toContain(urlencode((string) $this->user->getAuthPassword()))->not->toContain((string) $this->user->getAuthPassword());
});

it('derives the issue time from the one shared link lifetime used by every link builder', function () {
    foreach ([
        PrivateFiles::URL_MINUTES, CreateDocumentDownloadLink::URL_MINUTES,
        AttachmentStore::URL_MINUTES, CreateHandoverPrintLink::URL_MINUTES,
        CreateComplaintAttachmentLink::URL_MINUTES, CreateLetterPdfLink::URL_MINUTES,
        CreateExportDownloadLink::MINUTES,
    ] as $minutes) {
        expect($minutes)->toBe(EnsureSignedRequesterUsable::LINK_MINUTES);
    }
});

it('refuses a link whose requester is unknown or missing', function () {
    $this->getJson(URL::temporarySignedRoute('la3.echo', now()->addMinutes(5), ['thing' => 'x', 'by' => (string) str()->uuid()]))->assertForbidden();
    $this->getJson(URL::temporarySignedRoute('la3.echo', now()->addMinutes(5), ['thing' => 'x']))->assertForbidden();
});

it('guards every signed route of the API', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/') && ! str_starts_with($r->uri(), 'api/v1/__la3'))
        ->filter(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => $m === 'signed' || (is_string($m) && str_starts_with($m, ValidateSignature::class))));

    expect($routes)->not->toBeEmpty()
        ->and($routes->reject(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, EnsureSignedRequesterUsable::class)))->map(fn ($r) => $r->uri())->values()->all())
        ->toBe([]);
});
