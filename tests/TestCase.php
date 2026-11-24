<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every test response also goes through the OpenAPI contract check (opt-in: OPENAPI_CONTRACT, see OpenApiContract).
     *
     * @param  Response  $response
     * @param  Request  $request
     * @return TestResponse<Response>
     */
    protected function createTestResponse($response, $request)
    {
        $testResponse = parent::createTestResponse($response, $request);

        if (OpenApiContract::mode() !== null) {
            OpenApiContract::handle($request, $response, static::class.'::'.$this->name());
        }

        return $testResponse;
    }
}
