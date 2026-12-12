<?php

declare(strict_types=1);

namespace App\Tools;

use OutOfBoundsException;

/**
 * Thrown by ToolRegistry::call() for a name that is not a registered tool.
 */
final class UnknownToolException extends OutOfBoundsException
{
}
