<?php

declare(strict_types=1);

namespace App\Db;

use RuntimeException;

/**
 * Expected seed refusal (bad config, non-empty database, username mismatch).
 * Messages name config keys, tables and usernames only, never a password or hash.
 */
final class SeedError extends RuntimeException
{
}
