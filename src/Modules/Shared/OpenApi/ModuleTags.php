<?php

declare(strict_types=1);

namespace Modules\Shared\OpenApi;

use Dedoc\Scramble\Support\RouteInfo;

/**
 * A1: every OpenAPI operation gets exactly ONE tag, the readable name of the module its controller lives
 * in (`Modules\<Module>\…`). One mechanism for the whole API (Scramble::resolveTagsUsing, SharedServiceProvider); the
 * `@tags` lines on controllers are ignored. The frontend groups its generated client by these tags.
 */
final class ModuleTags
{
    /** Module namespace segment → tag. The OpenAPI lint test allows exactly these values. */
    public const array TAGS = [
        'Attendance' => 'Attendance',
        'Calendar' => 'Calendar',
        'Circulars' => 'Circulars',
        'Clearance' => 'Clearance',
        'Correspondence' => 'Correspondence',
        'Recruitment' => 'Recruitment',
        'Training' => 'Training',
        'Complaints' => 'Complaints',
        'Contracts' => 'Contract renewals',
        'Custody' => 'Custody',
        'Dashboard' => 'Dashboard',
        'DepartmentReports' => 'Department reports',
        'Documents' => 'Documents',
        'Employees' => 'Employees',
        'Exports' => 'Exports',
        'HrImports' => 'HR imports',
        'Identity' => 'Accounts & access',
        'Leave' => 'Leave',
        'Letters' => 'Letters',
        'Memos' => 'Memos',
        'Notifications' => 'Notifications',
        'Organization' => 'Organization',
        'Performance' => 'Evaluations',
        'Requests' => 'Requests',
        'Shared' => 'Settings & audit',
        'Store' => 'Store',
        'Workflow' => 'Approvals',
    ];

    /** @return list<string> */
    public static function for(RouteInfo $route): array
    {
        $class = $route->className() ?? '';
        $module = preg_match('/^Modules\\\\([A-Za-z]+)\\\\/', $class, $m) === 1 ? $m[1] : '';

        return [self::TAGS[$module] ?? 'Other'];
    }
}
