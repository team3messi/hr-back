<?php

use Illuminate\Support\Facades\Route;

// This is a pure JSON API; the UI lives in hr-front.
Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'api' => url('/api/v1'),
    'health' => url('/up'),
]));
