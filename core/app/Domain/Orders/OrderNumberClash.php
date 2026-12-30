<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * TWO ORDERS ASKED FOR THE NEXT ORDER NUMBER AT THE SAME INSTANT (29 Dec 2026, approved by Michael as a money-path change).
 *
 * `CompatCheckout::nextOrderNumber()` reads the highest number under a lock. The second order waits there, and when the
 * first commits, MariaDB refuses the second's read (1020, "record has changed since last read"): its snapshot is older than
 * the row that now holds the number. The same clash can also show as the unique index refusing the number itself (1062).
 * The checkout answers THIS, and nothing else, by rolling the attempt back whole and placing the order once more.
 *
 * Every other failure - a deadlock, a lock wait, the same 1020 on a stock row, a duplicate in another index - is not it.
 */
final class OrderNumberClash
{
    private const READ = 'MAX(CAST(order_number AS UNSIGNED))';

    private const INDEX = 'orders_order_number_unique';

    public static function is(Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }
        $info = $e->errorInfo ?? [];
        $code = is_numeric($info[1] ?? null) ? (int) $info[1] : 0;
        if ($code === 1020) {
            return str_contains($e->getSql(), self::READ);
        }

        // the index is named at the END of the server's own sentence; the value before it is never read
        return $code === 1062 && is_string($info[2] ?? null) && preg_match("/for key '(orders\.)?".self::INDEX."'$/", $info[2]) === 1;
    }
}
