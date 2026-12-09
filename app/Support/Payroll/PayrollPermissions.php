<?php

namespace App\Support\Payroll;

/**
 * The two permissions that guard every payroll page, export and route. Salaries are confidential:
 * only the Super Admin role holds them (migration), and `php artisan payroll:grant {email}` gives
 * them directly to one named user. Nothing in the user-management screen can grant them.
 */
final class PayrollPermissions
{
    public const PAYROLL = 'manage payroll';

    public const NON_STAFF = 'manage non-staff emoluments';

    public const ALL = [self::PAYROLL, self::NON_STAFF];
}
