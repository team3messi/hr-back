<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Modules\Employees\Enums\EmploymentType;
use Modules\Exports\Services\ListGateway;
use Modules\Exports\Services\ListSource;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * The widgets of each account type (D2), the union for several (D3, each key once). Every number is read from the
 * list it links to, through that list's own route AS THE VIEWER (ListGateway): a count is that list's meta.total, so
 * it can never count a row the list hides. A widget whose list the viewer can't open (any status but 200) is left out.
 * D6: no leave type or reason is ever part of a widget; no salary anywhere.
 *
 * @phpstan-type Widget array{key: string, kind: string, value: mixed, link?: string, as_of: string}
 * @phpstan-type Entry array<string, mixed>
 */
final readonly class DashboardWidgets
{
    public function __construct(private ListGateway $gateway, private ListSource $lists) {}

    /** @return list<Widget> */
    public function for(DashboardViewer $viewer, string $locale): array
    {
        if (! $viewer->isEmployee()) {
            return []; // the system admin (no employee record): settings and audit only
        }

        $builders = [fn (): array => $this->employee($viewer, $locale)];

        if ($viewer->isHead()) {
            $builders[] = fn (): array => $this->head($viewer);
        }

        if ($viewer->has(Role::Hr)) {
            $builders[] = fn (): array => $this->hr($viewer, $locale);
        }

        if ($viewer->has(Role::Ceo) || $viewer->has(Role::DeputyCeo)) {
            $builders[] = fn (): array => $this->executive($viewer, $locale);
        }

        if ($viewer->has(Role::Storekeeper)) {
            $builders[] = fn (): array => $this->storekeeper($viewer);
        }

        $widgets = [];

        foreach ($builders as $build) {
            foreach ($build() as $widget) {
                $widgets[$widget['key']] ??= $widget;
            }
        }

        return array_values($widgets);
    }

    /** @return list<Widget> */
    private function employee(DashboardViewer $viewer, string $locale): array
    {
        $user = $viewer->user;
        $me = (string) $viewer->employee?->id;
        $today = now()->toDateString();

        return $this->present([
            $this->value('my_leave_balance', $this->annualAvailable($user, $me, $locale)),
            $this->grouped('my_pending_requests', $this->entries($user, [
                'leave_requests' => ['leave-requests', ['employee_id' => $me, 'status' => 'pending']],
                'attendance_corrections' => ['attendance/corrections', ['mine' => 1, 'status' => 'pending']],
                'fault_reports' => ['fault-reports', ['mine' => 1, 'status' => 'open']],
                'administrative_needs' => ['administrative-needs', ['mine' => 1, 'status' => 'pending']],
                'item_requests' => ['item-requests', ['employee_id' => $me, 'status' => 'pending']],
            ])),
            $this->value('my_attendance_today', $this->dayStatus($user, $me, $today, $locale)),
            $this->count($user, 'my_unacknowledged_circulars', 'circulars', ['pending_acknowledgment' => 1]),
        ]);
    }

    /** @return list<Widget> */
    private function head(DashboardViewer $viewer): array
    {
        $user = $viewer->user;
        $today = now()->toDateString();
        $perDepartment = function (string $key, string $path, array $query) use ($viewer, $user): ?array {
            if (count($viewer->topDepartments) === 1) {
                return $this->count($user, $key, $path, [...$query, 'department_id' => $viewer->topDepartments[0]]);
            }

            $lists = [];

            foreach ($viewer->topDepartments as $department) {
                $lists[$department] = [$path, [...$query, 'department_id' => $department]];
            }

            return $this->grouped($key, $this->entries($user, $lists, 'department'));
        };

        return $this->present([
            $perDepartment('team_present_today', 'attendance/department', ['date' => $today, 'status' => 'present']),
            $perDepartment('team_absent_today', 'attendance/department', ['date' => $today, 'status' => 'absent']),
            $perDepartment('team_late_today', 'attendance/department', ['date' => $today, 'status' => 'late']),
            $perDepartment('team_on_leave_today', 'leave-requests', ['status' => 'approved', 'from' => $today, 'to' => $today]),
            $this->count($user, 'approvals_waiting', 'approvals/inbox', []),
            // G3: the pending steps past their escalation time, in the head's subtree (never the head's own requests).
            $this->count($user, 'team_overdue_requests', 'approvals/pending', ['overdue' => 1]),
            $this->count($user, 'evaluations_due', 'evaluations', ['scope' => 'to_evaluate', 'status' => 'draft']),
            // V46: employees with a performance indicator (<= 7 out of 10; repeated two months in a row).
            $this->grouped('performance_flags', $this->entries($user, [
                'low' => ['performance/flags', ['level' => 'low']],
                'repeated' => ['performance/flags', ['level' => 'repeated']],
            ])),
        ]);
    }

    /** @return list<Widget> */
    private function hr(DashboardViewer $viewer, string $locale): array
    {
        $user = $viewer->user;
        $today = now()->toDateString();
        $roots = $this->roots($user, $locale);
        $present = ['date' => $today, 'status' => 'present'];

        if (count($roots) === 1) {
            $company = $this->count($user, 'company_present_today', 'attendance/department', [...$present, 'department_id' => array_key_first($roots)]);
        } else {
            $lists = [];

            foreach (array_keys($roots) as $root) {
                $lists[$root] = ['attendance/department', [...$present, 'department_id' => $root]];
            }

            $company = $this->grouped('company_present_today', $this->labelled($this->entries($user, $lists, 'department'), $roots));
        }

        return $this->present([
            $company,
            $this->count($user, 'company_on_leave_today', 'leave-requests', ['status' => 'approved', 'from' => $today, 'to' => $today]),
            $this->count($user, 'hr_approvals_waiting', 'approvals/inbox', ['approver_kind' => 'role:hr']),
            $this->count($user, 'overdue_requests', 'approvals/pending', ['overdue' => 1]),
            $this->count($user, 'contracts_ending_30d', 'contracts', ['status' => 'active', 'ends_before' => now()->addDays(30)->toDateString()]),
            $this->grouped('renewal_cases_open', $this->entries($user, [
                'awaiting_recommendation' => ['contract-renewals', ['status' => 'awaiting_recommendation']],
                'awaiting_decision' => ['contract-renewals', ['status' => 'awaiting_decision']],
            ])),
            $this->count($user, 'quarantined_punches', 'attendance/quarantined-punches', []),
            $this->grouped('clearances_open', $this->entries($user, [
                'open' => ['clearances', ['status' => 'open']],
                'reopened' => ['clearances', ['status' => 'reopened']],
            ])),
            $this->count($user, 'low_stock', 'store/items', ['below_min' => 1]),
            // V46: employees with a performance indicator (<= 7 out of 10; repeated two months in a row).
            $this->grouped('performance_flags', $this->entries($user, [
                'low' => ['performance/flags', ['level' => 'low']],
                'repeated' => ['performance/flags', ['level' => 'repeated']],
            ])),
            // X2: the viewer's overdue letters (the list leaves out letters concerning the viewer, C4).
            $this->count($user, 'letters_overdue', 'correspondence', ['overdue' => 1]),
        ]);
    }

    /** @return list<Widget> */
    private function executive(DashboardViewer $viewer, string $locale): array
    {
        $user = $viewer->user;
        $roots = $this->roots($user, $locale);
        $all = $this->departments($user, [], $locale);
        $departments = [];

        // The employees list filters on the exact department (not its subtree): one entry per department adds up.
        foreach (array_keys($all) as $department) {
            $departments[$department] = ['employees', ['status' => 'active', 'department_id' => $department]];
        }

        $types = [];

        foreach (EmploymentType::cases() as $type) {
            $types[$type->value] = ['employees', ['status' => 'active', 'employment_type' => $type->value]];
        }

        $headcount = [...$this->labelled($this->entries($user, $departments, 'department'), $all), ...$this->entries($user, $types, 'employment_type')];
        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');

        return $this->present([
            $this->grouped('headcount', $headcount),
            $this->value('attendance_rate_today', $this->attendanceRate($user, array_keys($roots), $locale)),
            $this->grouped('decisions_waiting', $this->entries($user, [
                'approvals' => ['approvals/inbox', []],
                'termination_requests' => ['termination-requests', ['status' => 'pending']],
                'password_reset_requests' => ['password-reset-requests', ['status' => 'pending']],
            ])),
            $viewer->has(Role::Ceo)
                ? $this->count($user, 'complaints_open', 'complaints', ['status' => 'open'])
                : $this->monthlyComplaints($user, $year, $month, $locale),
        ]);
    }

    /** @return list<Widget> */
    private function storekeeper(DashboardViewer $viewer): array
    {
        $user = $viewer->user;

        return $this->present([
            $this->count($user, 'ready_to_hand_over', 'item-requests', ['ready' => 1]),
            $this->count($user, 'low_stock', 'store/items', ['below_min' => 1]),
            $this->count($user, 'pending_custody_returns', 'custody-returns', ['status' => 'pending_decision']),
        ]);
    }

    /**
     * D4: the Deputy's complaint counts of this month, numbers only (a withheld small count is {key, below}).
     *
     * @return Widget|null
     */
    private function monthlyComplaints(User $user, int $year, int $month, string $locale): ?array
    {
        $query = ['year' => $year, 'month' => $month];
        $response = $this->gateway->get($user, 'complaints/stats/monthly', $query, $locale);
        $data = $response['body']['data'] ?? null;

        if ($response['status'] !== 200 || ! is_array($data)) {
            return null;
        }

        $entries = [];

        foreach (['confidential', 'overdue'] as $key) {
            $count = is_array($data[$key] ?? null) ? ($data[$key]['count'] ?? null) : null;
            $entries[] = is_int($count) ? ['key' => $key, 'value' => $count] : ['key' => $key, 'below' => $this->below($data[$key] ?? null)];
        }

        return $this->grouped('complaint_monthly_counts', $entries, self::link('complaints/stats/monthly', $query));
    }

    /** The bound of a withheld count ("<3" → 3). */
    private function below(mixed $count): ?int
    {
        $display = is_array($count) && is_string($count['display'] ?? null) ? $count['display'] : '';

        return preg_match('/(\d+)/', $display, $m) === 1 ? (int) $m[1] : null;
    }

    /** The viewer's annual-leave days available today (their own balance list; never a type name). */
    private function annualAvailable(User $user, string $employee, string $locale): int|float|null
    {
        $response = $this->gateway->get($user, "employees/{$employee}/leave-balances", [], $locale);

        foreach ((array) ($response['status'] === 200 ? ($response['body']['data'] ?? []) : []) as $row) {
            if (is_array($row) && is_array($row['leave_type'] ?? null) && ($row['leave_type']['code'] ?? null) === 'annual') {
                $available = $row['available'] ?? null;

                return is_int($available) || is_float($available) ? $available : null;
            }
        }

        return null;
    }

    /** The viewer's own day status today (present, absent, on_leave, …), null before the day is computed. */
    private function dayStatus(User $user, string $employee, string $today, string $locale): ?string
    {
        $response = $this->gateway->get($user, "employees/{$employee}/attendance", ['from' => $today, 'to' => $today], $locale);

        foreach ((array) ($response['status'] === 200 ? ($response['body']['data'] ?? []) : []) as $row) {
            if (is_array($row) && ($row['date'] ?? null) === $today && is_string($row['status'] ?? null)) {
                return $row['status'];
            }
        }

        return null;
    }

    /**
     * Present (or incomplete) days over the scheduled days today, as a percentage of the company (each root's
     * department-day list as the viewer); null when nobody is scheduled.
     *
     * @param  list<string>  $roots
     */
    private function attendanceRate(User $user, array $roots, string $locale): ?float
    {
        $scheduled = 0;
        $present = 0;

        foreach ($roots as $root) {
            $list = $this->lists->all($user, 'attendance/department', ['department_id' => $root, 'date' => now()->toDateString()], $locale, 50000);

            foreach ($list['rows'] as $row) {
                $status = is_array($row['day'] ?? null) ? ($row['day']['status'] ?? null) : null;

                if (in_array($status, ['present', 'incomplete', 'absent'], true)) {
                    $scheduled++;
                    $present += $status === 'absent' ? 0 : 1;
                }
            }
        }

        return $scheduled === 0 ? null : round($present * 100 / $scheduled, 1);
    }

    /**
     * The top-level departments the viewer's department list shows, id → name.
     *
     * @return array<string, string>
     */
    private function roots(User $user, string $locale): array
    {
        return $this->departments($user, ['root' => 1], $locale);
    }

    /**
     * The departments the viewer's department list shows with these filters, id → name.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, string>
     */
    private function departments(User $user, array $query, string $locale): array
    {
        $list = $this->lists->all($user, 'departments', $query, $locale, 10000);
        $roots = [];

        foreach ($list['rows'] as $row) {
            if (is_string($row['id'] ?? null)) {
                $roots[$row['id']] = is_string($row['name'] ?? null) ? $row['name'] : $row['id'];
            }
        }

        return $roots;
    }

    /**
     * One entry per list the viewer can open: {group?, key, value: its meta.total, link}.
     *
     * @param  array<string, array{0: string, 1: array<string, mixed>}>  $lists
     * @return list<Entry>
     */
    private function entries(User $user, array $lists, ?string $group = null): array
    {
        $entries = [];

        foreach ($lists as $key => [$path, $query]) {
            $total = $this->total($user, $path, $query);

            if ($total !== null) {
                $entries[] = [...($group === null ? [] : ['group' => $group]), 'key' => (string) $key, 'value' => $total, 'link' => self::link($path, $query)];
            }
        }

        return $entries;
    }

    /**
     * @param  list<Entry>  $entries
     * @param  array<string, string>  $labels
     * @return list<Entry>
     */
    private function labelled(array $entries, array $labels): array
    {
        return array_map(fn (array $e): array => [...$e, 'label' => $labels[is_string($e['key'] ?? null) ? $e['key'] : ''] ?? null], $entries);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return Widget|null
     */
    private function count(User $user, string $key, string $path, array $query): ?array
    {
        $total = $this->total($user, $path, $query);

        return $total === null ? null : ['key' => $key, 'kind' => 'count', 'value' => $total, 'link' => self::link($path, $query), 'as_of' => self::asOf()];
    }

    /**
     * @param  list<Entry>  $entries
     * @param  string|null  $link  the source of the whole group, when one list holds every entry
     * @return Widget|null
     */
    private function grouped(string $key, array $entries, ?string $link = null): ?array
    {
        if ($entries === []) {
            return null;
        }

        return $link === null
            ? ['key' => $key, 'kind' => 'grouped', 'value' => $entries, 'as_of' => self::asOf()]
            : ['key' => $key, 'kind' => 'grouped', 'value' => $entries, 'link' => $link, 'as_of' => self::asOf()];
    }

    /** @return Widget */
    private function value(string $key, int|float|string|null $value): array
    {
        return ['key' => $key, 'kind' => 'value', 'value' => $value, 'as_of' => self::asOf()];
    }

    /**
     * The list's meta.total as the viewer, null when the viewer can't open it (or it is not page-paginated).
     *
     * @param  array<string, mixed>  $query
     */
    private function total(User $user, string $path, array $query): ?int
    {
        $response = $this->gateway->get($user, $path, [...$query, 'per_page' => 1, 'page' => 1]);
        $meta = $response['body']['meta'] ?? null;
        $total = is_array($meta) ? ($meta['total'] ?? null) : null;

        return $response['status'] === 200 && is_int($total) ? $total : null;
    }

    /**
     * @param  list<Widget|null>  $widgets
     * @return list<Widget>
     */
    private function present(array $widgets): array
    {
        return array_values(array_filter($widgets, fn (?array $w): bool => $w !== null));
    }

    /** @param  array<string, mixed>  $query */
    private static function link(string $path, array $query): string
    {
        return '/api/v1/'.$path.($query === [] ? '' : '?'.http_build_query($query));
    }

    private static function asOf(): string
    {
        return now()->toIso8601String();
    }
}
