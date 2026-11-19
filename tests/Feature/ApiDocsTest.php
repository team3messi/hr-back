<?php

declare(strict_types=1);

it('publishes the OpenAPI document under the versioned API path outside production', function () {
    $this->getJson('/docs/api.json')
        ->assertOk()
        ->assertJsonPath('servers.0.url', url('/api/v1'));
});

it('hides the API docs in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('/docs/api')->assertForbidden();
});
