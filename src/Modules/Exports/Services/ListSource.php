<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Generator;
use Modules\Exports\Enums\ExportList;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Reads an exportable list page by page through its own route (ListGateway), as the requester.
 */
final readonly class ListSource
{
    /** Page size used for every list (the lists' own maximum). */
    public const int PAGE_SIZE = 100;

    /** Safety net against a list that never stops paginating. */
    private const int MAX_PAGES = 1000;

    public function __construct(private ListGateway $gateway) {}

    /**
     * May this user export at all now? Accounts without an employee record (the system admin: settings and audit
     * only, plan §6 matrix and Q6) export nothing, even where a list answers them with an empty page. The one
     * exception is HR: an active HR account may have no employee record (it is not staff), and still works the HR
     * lists. That only passes this gate; every list's own route (permissions, scope) and the list-specific rules in
     * ExportSource still decide what it may export.
     */
    public function mayExport(User $user, ExportList $list): bool
    {
        return $user->is_active && ($user->employee_id !== null || $user->hasRole(Role::Hr->value));
    }

    /**
     * Filters this list (or report) does not take: the list's own route rules, or the report's §6d filters. Keys that
     * name the record in the route path (employee_id of an employee's custody, …) are part of the route.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function unknownFilters(User $user, ExportList $list, array $filters): array
    {
        $accepted = $list->reportFilters();

        if ($accepted === null) {
            [$path, $query] = $list->route($filters);
            $accepted = [...($this->gateway->acceptedKeys($user, $path) ?? array_keys($query)), ...array_diff(array_keys($filters), array_keys($query))];
        }

        return array_values(array_diff(array_keys($filters), $accepted, ['page', 'per_page', 'cursor']));
    }

    /**
     * Calls the first page of the list (one row) with these filters: its status says whether the list is open to
     * the user with these filters (200), refuses them (422) or is closed (anything else).
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, body: array<mixed>}
     */
    public function probe(User $user, ExportList $list, array $filters): array
    {
        [$path, $query] = $list->route($filters);

        return $this->gateway->get($user, $path, [...$query, 'per_page' => 1, 'page' => 1]);
    }

    /**
     * Every row of the list, page after page. Yields [status, rows, total] per page; stops at the first non-200 page.
     *
     * @param  array<string, mixed>  $filters
     * @return Generator<int, array{status: int, rows: list<array<mixed>>, total: int|null}>
     */
    public function pages(User $user, ExportList $list, array $filters, string $locale): Generator
    {
        [$path, $query] = $list->route($filters);

        return $this->pagesOf($user, $path, $query, $locale);
    }

    /**
     * Every row of one list route, all pages; stops at the first non-200 page or once more than $max rows were read.
     *
     * @param  array<string, mixed>  $query
     * @return array{status: int, rows: list<array<mixed>>, overflow: bool}
     */
    public function all(User $user, string $path, array $query, string $locale, int $max): array
    {
        $rows = [];

        foreach ($this->pagesOf($user, $path, $query, $locale) as $page) {
            if ($page['status'] !== 200) {
                return ['status' => $page['status'], 'rows' => [], 'overflow' => false];
            }

            if (($page['total'] ?? 0) > $max) {
                return ['status' => 200, 'rows' => [], 'overflow' => true];
            }

            array_push($rows, ...$page['rows']);

            if (count($rows) > $max) {
                return ['status' => 200, 'rows' => [], 'overflow' => true];
            }
        }

        return ['status' => 200, 'rows' => $rows, 'overflow' => false];
    }

    /**
     * One unpaginated response of a list route, as returned (for views that are one object, e.g. a department month).
     *
     * @param  array<string, mixed>  $query
     * @return array{status: int, body: array<mixed>}
     */
    public function one(User $user, string $path, array $query, string $locale): array
    {
        return $this->gateway->get($user, $path, $query, $locale);
    }

    /**
     * The status of the first page (one row) of one list route.
     *
     * @param  array<string, mixed>  $query
     */
    public function status(User $user, string $path, array $query): int
    {
        return $this->gateway->get($user, $path, [...$query, 'per_page' => 1, 'page' => 1])['status'];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return Generator<int, array{status: int, rows: list<array<mixed>>, total: int|null}>
     */
    private function pagesOf(User $user, string $path, array $query, string $locale): Generator
    {
        $page = 1;
        $cursor = null;

        for ($guard = 0; $guard < self::MAX_PAGES; $guard++) {
            $params = [...$query, 'per_page' => self::PAGE_SIZE];

            if ($cursor === null) {
                $params['page'] = $page;
            } else {
                $params['cursor'] = $cursor;
            }

            $response = $this->gateway->get($user, $path, $params, $locale);
            $body = $response['body'];
            $meta = isset($body['meta']) && is_array($body['meta']) ? $body['meta'] : [];
            $total = isset($meta['total']) && is_int($meta['total']) ? $meta['total'] : null;

            yield ['status' => $response['status'], 'rows' => $response['status'] === 200 ? self::rows($body) : [], 'total' => $total];

            if ($response['status'] !== 200) {
                return;
            }

            $next = $meta['next_cursor'] ?? null;

            if (is_string($next) && $next !== '') {
                $cursor = $next;

                continue;
            }

            $lastPage = $meta['last_page'] ?? 1;

            if ($cursor === null && is_int($lastPage) && $lastPage > $page) {
                $page++;

                continue;
            }

            return;
        }
    }

    /**
     * The identity of a list row (its id, else its employee's): what a re-check at download compares.
     *
     * @param  array<mixed>  $row
     */
    public static function rowKey(array $row): ?string
    {
        $employee = is_array($row['employee'] ?? null) ? $row['employee'] : [];
        $key = $row['id'] ?? $employee['id'] ?? $row['employee_id'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * The identities of every row the list gives this user now with these filters; null when the list is closed.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    public function keys(User $user, ExportList $list, array $filters, string $locale): ?array
    {
        $keys = [];

        foreach ($this->pages($user, $list, $filters, $locale) as $page) {
            if ($page['status'] !== 200) {
                return null;
            }

            foreach ($page['rows'] as $row) {
                $key = self::rowKey($row);

                if ($key !== null) {
                    $keys[$key] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * The rows of a list response: `data` as a list, a department view's `data.employees`, or one object.
     *
     * @param  array<mixed>  $body
     * @return list<array<mixed>>
     */
    public static function rows(array $body): array
    {
        $data = $body['data'] ?? null;

        if (! is_array($data)) {
            return [];
        }

        if (! array_is_list($data)) {
            $data = isset($data['employees']) && is_array($data['employees']) && array_is_list($data['employees'])
                ? $data['employees']
                : [$data];
        }

        return array_values(array_filter($data, 'is_array'));
    }
}
