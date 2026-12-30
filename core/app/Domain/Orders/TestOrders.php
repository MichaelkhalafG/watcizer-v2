<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Inventory\Actor;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * TEST ORDERS (30 Dec 2026): placed by a dashboard user through a payment contract in TEST mode.
 *
 * One column says it: `orders.payment_test_by`, the user who placed it; NULL is a real order. It is written in the order's
 * own transaction and never changed, so switching the contract to live leaves the old test orders marked.
 *
 * A test order is a real order in every step that is being tested: the same writer, the same stock reservation, the same
 * payment start, callback, checks and status. What differs is who hears of it and what counts it: no figure, export or
 * settlement line, no Meta, TikTok or Google event, no e-mail to anybody but the tester, and no fulfilment. It is
 * cancelled by the tester's Cancel button, or by itself ({@see self::cancelDue()}), and the stock goes back the normal way.
 */
final class TestOrders
{
    public const COLUMN = 'payment_test_by';

    /** A paid test order is cancelled this long after it was placed. */
    public const CANCEL_AFTER_MINUTES = 120;

    /** One still waiting is normally ended by orders:expire-unpaid; this catches what that leaves to a person. */
    public const PENDING_AFTER_MINUTES = 240;

    public const NOTE = 'test order: cancelled automatically';

    /** Inside the order's transaction. */
    public static function mark(int $orderId, int $userId): void
    {
        DB::table('orders')->where('id', $orderId)->update([self::COLUMN => $userId]);
    }

    /** The dashboard user who placed it, or null for a real order. */
    public static function testerOf(int $orderId): ?int
    {
        return Coerce::nint(DB::table('orders')->where('id', $orderId)->value(self::COLUMN));
    }

    public static function is(int $orderId): bool
    {
        return self::testerOf($orderId) !== null;
    }

    /** The only address a test order's e-mails go to; null for a real order. '' = the tester's account is gone. */
    public static function mailTo(int $orderId): ?string
    {
        $tester = self::testerOf($orderId);

        return $tester === null ? null : trim(Coerce::str(DB::table('users')->where('id', $tester)->value('email')));
    }

    /** Real orders only. `$alias` is what the query calls the orders table. */
    public static function exclude(Builder $query, string $alias = 'o'): Builder
    {
        return $query->whereNull($alias.'.'.self::COLUMN);
    }

    /**
     * A test order is never shipped, handed over or completed: it is cancelled.
     *
     * @throws RuntimeException
     */
    public static function refuseFulfilment(int $orderId): void
    {
        if (self::is($orderId)) {
            throw new RuntimeException(ManageText::t('orders.test_no_fulfilment', 'هذا طلب تجريبي: لا يُشحن ولا يُسلَّم. ألغِه ليعود مخزونه.'));
        }
    }

    /**
     * Cancel the test orders that are done, and give their stock back: the dashboard's own cancel, no second path.
     *
     * @return list<string> the order numbers
     */
    public static function cancelDue(OrderFulfilment $fulfilment, bool $all = false): array
    {
        $done = [];
        $rows = DB::table('orders')->whereNotNull(self::COLUMN)->whereIn('status', ['pending', 'processing', 'shipped'])
            ->when(! $all, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where(fn (Builder $p) => $p->where('status', '!=', 'pending')->where('created_at', '<', now()->subMinutes(self::CANCEL_AFTER_MINUTES)))
                ->orWhere('created_at', '<', now()->subMinutes(self::PENDING_AFTER_MINUTES))))
            ->orderBy('id')->limit(100)->get(['id', 'order_number']);
        foreach ($rows as $raw) {
            $row = Row::cast($raw);
            try {
                $fulfilment->cancel(Row::int($row, 'id'), Actor::system(), self::NOTE);
                $done[] = Row::str($row, 'order_number');
            } catch (Throwable $e) {
                Log::warning('test orders: '.Row::str($row, 'order_number').' not cancelled: '.$e->getMessage());
            }
        }

        return $done;
    }
}
