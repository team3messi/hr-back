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

it('serves Swagger UI over the generated OpenAPI document outside production', function () {
    $this->get('/docs/swagger')
        ->assertOk()
        ->assertSee('swagger-ui-bundle.js', false)
        ->assertSee(json_encode(url('/docs/api.json')), false);
});

it('hides Swagger UI in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('/docs/swagger')->assertForbidden();
});
