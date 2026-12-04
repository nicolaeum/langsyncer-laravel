<?php

namespace Headwires\TranslatorClient\Services;

use RuntimeException;

/**
 * The project's account does not have the Code Scanner in its plan. The
 * server checks this; the message tells the user where to upgrade.
 */
class ScannerPlanException extends RuntimeException
{
}
