<?php

namespace App\Services\WeeklyReport;

use RuntimeException;

/** The chart of accounts has no cash and bank group, so there is nothing to report from. */
class CashGroupMissing extends RuntimeException {}
