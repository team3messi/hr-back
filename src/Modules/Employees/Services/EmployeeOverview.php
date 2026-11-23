<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-2: the employee record tabs in one call. Each part is the `data` of its OWN endpoint, requested internally as the
 * same viewer (same headers, same signed-in user), so a part can never be wider or differently masked than its tab,
 * and is absent exactly when that endpoint refuses the viewer. Complaints are never a part (F8).
 */
final readonly class EmployeeOverview
{
    /** part key → its endpoint under /api/v1 ({id} = the employee). LEAD PIN 2026-11-23. */
    public const array PARTS = [
        'profile' => 'employees/{id}',
        'contracts' => 'employees/{id}/contracts',
        'documents' => 'employees/{id}/documents',
        'leave_balances' => 'employees/{id}/leave-balances',
        'custody' => 'employees/{id}/custody',
        'schedule' => 'employees/{id}/schedule',
        'job_history' => 'employees/{id}/job-history',
        'evaluations' => 'employees/{id}/evaluations/summary',
        'warnings' => 'warnings?employee_id={id}',
        'thank_you_letters' => 'thank-you-letters?employee_id={id}',
        'request_history' => 'employees/{id}/request-history',
    ];

    public function __construct(private Kernel $kernel) {}

    /**
     * The profile's own answer when it is not 200 (the overview then answers exactly that), else the parts.
     *
     * @return array{status: int, response: Response|null, parts: array<string, mixed>}
     */
    public function build(Request $parent, string $employeeId): array
    {
        $parts = [];

        foreach (self::PARTS as $part => $uri) {
            $response = $this->fetch($parent, str_replace('{id}', $employeeId, $uri));

            if ($part === 'profile' && $response->getStatusCode() !== 200) {
                return ['status' => $response->getStatusCode(), 'response' => $response, 'parts' => []];
            }

            if ($response->getStatusCode() !== 200) {
                continue;
            }

            // Decoded as objects, so an empty JSON object stays an object when the part is re-encoded.
            $body = json_decode((string) $response->getContent());

            if ($body instanceof \stdClass && property_exists($body, 'data')) {
                $parts[$part] = $body->data;
            }
        }

        return ['status' => 200, 'response' => null, 'parts' => $parts];
    }

    private function fetch(Request $parent, string $uri): Response
    {
        $path = '/api/v1/'.$uri;
        $query = [];

        if (str_contains($path, '?')) {
            [$path, $string] = explode('?', $path, 2);
            parse_str($string, $query);
        }

        $server = $parent->server->all();
        unset($server['CONTENT_TYPE'], $server['CONTENT_LENGTH'], $server['HTTP_CONTENT_TYPE'], $server['HTTP_CONTENT_LENGTH']);
        $sub = Request::create($path, 'GET', $query, $parent->cookies->all(), [], $server);
        $sub->setUserResolver($parent->getUserResolver());

        $app = app();
        $previous = $app->make('request');

        try {
            return $this->kernel->handle($sub);
        } finally {
            // Back to the outer request (route, URL generator and auth follow the rebinding).
            $app->instance('request', $previous);
            Facade::clearResolvedInstance('request');
        }
    }
}
