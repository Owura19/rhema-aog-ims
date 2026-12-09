<?php

namespace App\Services\Payroll;

use RuntimeException;

/** A payroll or non-staff run action that is not allowed right now; the message is written for the person using the page. */
class PayrollRunException extends RuntimeException
{
}
