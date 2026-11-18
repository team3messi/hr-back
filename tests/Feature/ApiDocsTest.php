<?php

declare(strict_types=1);

it('publishes the OpenAPI document under the versioned API path', function () {
    // Scramble only serves docs in the local environment by default.
    app()->detectEnvironment(fn () => 'local');

    $this->getJson('/docs/api.json')
        ->assertOk()
        ->assertJsonPath('servers.0.url', url('/api/v1'));
});
