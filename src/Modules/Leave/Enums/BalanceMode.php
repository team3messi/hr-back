<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum BalanceMode: string
{
    case AccrualMonthly = 'accrual_monthly'; // annual leave (R5)
    case AnnualGrant = 'annual_grant';       // sick leave (R11, E10)
    case MonthlyQuota = 'monthly_quota';     // hourly leave (R8)
    case None = 'none';                      // unpaid, maternity
}
