<?php

namespace App\Services\Payroll;

use RuntimeException;

/** Thrown when a month has no SSNIT rates or no PAYE bands in force, so its payroll cannot be calculated. */
class PayrollSettingsMissing extends RuntimeException
{
}
