<?php

declare(strict_types=1);

namespace App\Tools;

use InvalidArgumentException;

/**
 * Thrown by a tool handler for bad arguments. The message is fixed, safe to show to the
 * client or the LLM, and never repeats the received values. ToolRegistry::call() turns it
 * into ToolResult::error().
 */
final class ToolArgumentException extends InvalidArgumentException
{
}
