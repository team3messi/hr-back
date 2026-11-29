<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * V45: the employee's own home in one call (GET me/home). Like the W-2 overview, each part is the `data` of its OWN
 * endpoint, requested internally as the same user with the same headers, so a part is never wider or differently
 * masked than that endpoint and is absent exactly when the endpoint refuses the user. A list part also reports its
 * `meta.total` (the full count, not only the first page). Never complaints.
 */
final readonly class MyHome
{
    /** part key → its endpoint under /api/v1 ({id} = the employee, {today} / {year} / {month} = Baghdad today). */
    public const array PARTS = [
        'profile' => 'me/profile',
        'leave_balances' => 'employees/{id}/leave-balances',
        'attendance_month' => 'employees/{id}/attendance/monthly?year={year}&month={month}',
        'schedule' => 'employees/{id}/schedule?date={today}',
        'evaluations' => 'evaluations?scope=mine&per_page=6',
        'evaluation_summary' => 'employees/{id}/evaluations/summary',
        'warnings' => 'warnings?employee_id={id}&per_page=5',
        'thank_you_letters' => 'thank-you-letters?employee_id={id}&per_page=5',
        'circulars' => 'circulars?box=received&per_page=5',
        'circulars_pending' => 'circulars?box=received&pending_acknowledgment=1&per_page=5',
        'memos' => 'memos?mine=1&per_page=5',
        'leave_requests' => 'leave-requests?employee_id={id}&per_page=5',
        'trainings' => 'trainings?employee_id={id}&per_page=5',
        'custody' => 'employees/{id}/custody',
        'contracts' => 'employees/{id}/contracts',
        'unread_notifications' => 'notifications/unread-count',
    ];

    public function __construct(private Kernel $kernel) {}

    /** @return array{parts: array<string, mixed>, totals: array<string, int>} */
    public function build(Request $parent, string $employeeId): array
    {
        $today = now()->timezone('Asia/Baghdad');
        $replace = [
            '{id}' => $employeeId,
            '{today}' => $today->toDateString(),
            '{year}' => (string) $today->year,
            '{month}' => (string) $today->month,
        ];
        $parts = [];
        $totals = [];

        foreach (self::PARTS as $part => $uri) {
            $response = $this->fetch($parent, strtr($uri, $replace));

            if ($response->getStatusCode() !== 200) {
                continue;
            }

            // Decoded as objects, so an empty JSON object stays an object when the part is re-encoded.
            $body = json_decode((string) $response->getContent());

            if (! $body instanceof \stdClass || ! property_exists($body, 'data')) {
                continue;
            }

            $parts[$part] = $body->data;

            if (isset($body->meta) && $body->meta instanceof \stdClass && is_int($body->meta->total ?? null)) {
                $totals[$part] = $body->meta->total;
            }
        }

        return ['parts' => $parts, 'totals' => $totals];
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
        unset($server['CONTENT_TYPE'], $server['CONTENT_LENGTH'], $server['HTTP_CONTENT_TYPE'], $server['HTTP_CONTENT_LENGTH'], $server['QUERY_STRING']);
        $sub = Request::create($path, 'GET', $query, $parent->cookies->all(), [], $server);
        $sub->setUserResolver($parent->getUserResolver());

        $app = app();
        $previous = $app->make('request');

        try {
            return $this->kernel->handle($sub);
        } finally {
            $app->instance('request', $previous);
            Facade::clearResolvedInstance('request');
        }
    }
}
