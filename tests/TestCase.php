<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\ParallelRunToken;

abstract class TestCase extends BaseTestCase
{
    /**
     * Under --parallel, a token unique per run AND process (see ParallelRunToken), so concurrent runs never share a
     * per-process database or a Storage::fake disk.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $token = ParallelRunToken::resolve();

        if ($token !== null) {
            ParallelTesting::resolveTokenUsing(fn (): string => $token);
        }
    }

    /**
     * Every test response also goes through the OpenAPI contract check (on by default; OPENAPI_CONTRACT=report|off, see OpenApiContract).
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
