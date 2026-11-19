<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

// This is a pure JSON API; the UI lives in hr-front.
Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'api' => url('/api/v1'),
    'docs' => url('/docs/swagger'),
    'health' => url('/up'),
]));

// Swagger UI over the same OpenAPI document Scramble generates (/docs/api.json), so the two can never drift.
// Same access rule as Scramble's own docs: everywhere except production (agreed F1).
Route::get('/docs/swagger', function () {
    abort_unless(Gate::allows('viewApiDocs'), 403);

    return view('docs.swagger');
})->name('docs.swagger');
