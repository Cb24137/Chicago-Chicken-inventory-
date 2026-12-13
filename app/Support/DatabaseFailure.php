<?php

namespace App\Support;

use Illuminate\Database\LostConnectionDetector;
use Throwable;

// Tells apart "the database cannot be reached" from other database errors,
// so pages can answer with "service unavailable" instead of a crash page.
final class DatabaseFailure
{
    // Shown after a storage change failed because of a database error
    public const NOTHING_SAVED = 'The change could not be saved because of a database problem. Nothing was changed. Please try again.';

    // Connecting failed: MySQL stopped (2002, 2003), unknown host (2005),
    // gone away while connecting (2006), access denied (1044, 1045) or
    // unknown database (1049)
    public static function cannotConnect(Throwable $e): bool
    {
        return preg_match('/SQLSTATE\[HY000\] \[(1044|1045|1049|2002|2003|2005|2006)\]/', $e->getMessage()) === 1;
    }

    // Cannot connect, or the connection was lost in the middle of a request
    // (for example "MySQL server has gone away" or "Lost connection to MySQL
    // server during query", which Laravel cannot retry inside a transaction)
    public static function unavailable(Throwable $e): bool
    {
        return self::cannotConnect($e) || (new LostConnectionDetector())->causedByLostConnection($e);
    }
}
