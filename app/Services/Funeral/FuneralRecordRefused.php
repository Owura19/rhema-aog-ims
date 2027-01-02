<?php

namespace App\Services\Funeral;

use RuntimeException;

/** The save was refused for a reason the clerk can act on. The message is shown as-is. Nothing was written. */
class FuneralRecordRefused extends RuntimeException {}
