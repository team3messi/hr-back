<?php

declare(strict_types=1);

it('allows the frontend origin with credentials (needed for the refresh-token cookie)', function () {
    config(['cors.allowed_origins' => ['http://localhost:5173']]);

    $this->call('OPTIONS', '/api/v1/auth/login', server: [
        'HTTP_ORIGIN' => 'http://localhost:5173',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('does not allow unknown origins', function () {
    config(['cors.allowed_origins' => ['http://localhost:5173']]);

    $response = $this->call('OPTIONS', '/api/v1/auth/login', server: [
        'HTTP_ORIGIN' => 'https://evil.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);

    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example');
});

it('never allows a wildcard origin together with credentials', function () {
    $saved = [$_ENV['CORS_ALLOWED_ORIGINS'] ?? null, $_SERVER['CORS_ALLOWED_ORIGINS'] ?? null];
    $_ENV['CORS_ALLOWED_ORIGINS'] = $_SERVER['CORS_ALLOWED_ORIGINS'] = '*,http://localhost:5173';
    putenv('CORS_ALLOWED_ORIGINS=*,http://localhost:5173');

    try {
        $config = require base_path('config/cors.php');
    } finally {
        putenv('CORS_ALLOWED_ORIGINS');
        [$_ENV['CORS_ALLOWED_ORIGINS'], $_SERVER['CORS_ALLOWED_ORIGINS']] = $saved;
    }

    expect($config['allowed_origins'])->toBe(['http://localhost:5173'])
        ->and($config['supports_credentials'])->toBeTrue();
});
