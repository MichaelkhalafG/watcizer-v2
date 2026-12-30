<?php

declare(strict_types=1);

namespace App\Domain\Pickup;

use App\Domain\Activity\ActivityLog;
use App\Domain\Inventory\Actor;
use App\Domain\Orders\OrderFulfilment;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * CONFIRMING A PAY-AT-THE-STORE PICKUP (release 29 Dec 2026, part D). A new one starts AWAITING: the team calls the
 * customer and presses Confirm, and only then can it be made ready. Not confirmed by `confirm_by` (24 hours, a setting):
 * the five-minute pickup job cancels it through OrderFulfilment::cancel(), the same door as a cancel by hand - the
 * stock comes back once, the customer gets the usual message.
 *
 * Only a pickup that has a row here is ever touched: one paid online has none, and one made before the release has none.
 *
 * Every step is a CLAIM (an UPDATE conditional on `awaiting`), so Confirm pressed while the job runs has one winner.
 */
final class PickupChecks
{
    public const TABLE = 'pickup_checks';

    public const AWAITING = 'awaiting';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    /** The note the job leaves on the ledger and the activity log. */
    public const NOTE = 'pickup_not_confirmed';

    /** How many the job cancels in one run (it runs every five minutes). */
    public const PER_RUN = 20;

    public function __construct(private readonly OrderFulfilment $fulfilment) {}

    public static function row(int $orderId): ?stdClass
    {
        $raw = DB::table(self::TABLE)->where('order_id', $orderId)->first();

        return is_object($raw) ? Row::cast($raw) : null;
    }

    public static function awaiting(int $orderId): bool
    {
        return DB::table(self::TABLE)->where('order_id', $orderId)->where('state', self::AWAITING)->exists();
    }

    /**
     * The row of a new pay-at-the-store pickup, inside the order's transaction.
     *
     * @param  array{confirm_hours: int, ip_day: int, ...}  $settings
     * @param  array{ip_hash: string|null, device_hash: string|null, fill_seconds: int|null}  $from
     */
    public static function open(int $orderId, int $storefrontId, array $settings, string $phoneKey, ?string $name, string $phone, array $from): void
    {
        $reasons = PickupSuspicion::of($name, $phone, $from['fill_seconds']);
        foreach (['ip_hash' => PickupSuspicion::SAME_IP, 'device_hash' => PickupSuspicion::SAME_DEVICE] as $column => $reason) {
            if ($from[$column] !== null && DB::table(self::TABLE.' as c')->join(PickupCheckout::TABLE.' as p', 'p.order_id', '=', 'c.order_id')
                ->where('c.storefront_id', $storefrontId)->where('c.'.$column, $from[$column])->whereIn('p.status', PickupStores::OPEN)->where('c.order_id', '!=', $orderId)->exists()) {
                $reasons[] = $reason;
            }
        }
        if ($from['ip_hash'] !== null && DB::table(self::TABLE)->where('storefront_id', $storefrontId)->where('ip_hash', $from['ip_hash'])
            ->where('created_at', '>', now()->subDay())->count() >= $settings['ip_day']) {
            $reasons[] = PickupSuspicion::MANY_FROM_IP;
        }
        DB::table(self::TABLE)->insert($from + [
            'order_id' => $orderId, 'storefront_id' => $storefrontId, 'state' => self::AWAITING,
            'confirm_by' => now()->addHours($settings['confirm_hours']), 'phone_key' => $phoneKey,
            'reasons' => json_encode($reasons, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    /** @throws RuntimeException when it is not awaiting any more */
    public function confirm(int $orderId, Actor $actor): void
    {
        $claimed = DB::transaction(function () use ($orderId, $actor): bool {
            $moved = DB::table(self::TABLE)->where('order_id', $orderId)->where('state', self::AWAITING)
                ->update(['state' => self::CONFIRMED, 'confirmed_at' => now(), 'confirmed_by' => $actor->id, 'closed_at' => now()]);
            if ($moved > 0) {
                self::audit($orderId, self::CONFIRMED);
            }

            return $moved > 0;
        });
        if (! $claimed) {
            throw new RuntimeException(self::already());
        }
    }

    /**
     * The team's cancel of a pickup nobody confirmed. Whoever may confirm may do this, and only while it is awaiting:
     * every other cancel stays an administrator's.
     *
     * @throws RuntimeException when it is not awaiting any more, or the order cannot be cancelled
     */
    public function cancel(int $orderId, Actor $actor): void
    {
        if ($this->close($orderId, self::CANCELLED) === false) {
            throw new RuntimeException(self::already());
        }
        $this->release($orderId, $actor, self::CANCELLED);
    }

    /**
     * Cancel the pickups nobody confirmed in time and give their stock back; at most `$limit` a run, oldest first.
     * One claimed by a run that died before its order was cancelled is taken up again here.
     *
     * @return list<string> the order numbers
     */
    public function expireDue(int $limit = self::PER_RUN, bool $dryRun = false): array
    {
        $rows = DB::table(self::TABLE.' as c')
            ->join(PickupCheckout::TABLE.' as p', 'p.order_id', '=', 'c.order_id')
            ->join('orders as o', 'o.id', '=', 'c.order_id')
            ->whereIn('c.state', [self::AWAITING, self::EXPIRED])->where('c.confirm_by', '<', now())
            ->where('p.status', PickupLifecycle::RESERVED)->where('p.pay_at_store', true)->where('o.status', 'processing')
            ->orderBy('c.confirm_by')->limit($limit)->get(['c.order_id', 'c.state', 'o.order_number']);
        $done = [];
        foreach ($rows as $raw) {
            $row = Row::cast($raw);
            $orderId = Row::int($row, 'order_id');
            $number = Row::str($row, 'order_number');
            if (! $dryRun) {
                if (Row::str($row, 'state') === self::AWAITING) {
                    if ($this->close($orderId, self::EXPIRED) === false) {
                        continue;                               // confirmed or cancelled by a person a moment ago
                    }
                }
                try {
                    $this->release($orderId, Actor::system(), self::EXPIRED);
                } catch (Throwable $e) {
                    Log::warning("pickup confirmation: order {$number} not cancelled: ".$e->getMessage());

                    continue;
                }
            }
            $done[] = $number;
        }

        return $done;
    }

    /** An order cancelled by any path takes its awaiting check with it. Inside the cancelling transaction. */
    public static function closeForCancelledOrder(int $orderId): void
    {
        DB::table(self::TABLE)->where('order_id', $orderId)->where('state', self::AWAITING)->update(['state' => self::CANCELLED, 'closed_at' => now()]);
    }

    /** The address and device hashes are kept thirty days: nothing reads them later. A few hundred rows a run. */
    public static function forgetOld(): int
    {
        return DB::table(self::TABLE)->where('created_at', '<', now()->subDays(30))->whereNotNull('confirm_by')
            ->where(fn (Builder $q) => $q->whereNotNull('ip_hash')->orWhereNotNull('device_hash'))
            ->limit(200)->update(['ip_hash' => null, 'device_hash' => null]);
    }

    /**
     * The customer's sentence on the confirmation page and in the e-mail.
     *
     * @return array{en: string, ar: string}
     */
    public static function sentence(int $hours): array
    {
        return [
            'en' => "We will call you within {$hours} hours to confirm this pickup. A pickup we cannot confirm is cancelled automatically.",
            'ar' => "سنتصل بك خلال {$hours} ساعة لتأكيد هذا الحجز. الحجز الذي لا نستطيع تأكيده يُلغى تلقائيًا.", // i18n-exempt: customer text, both languages carried together
        ];
    }

    /** The order's own cancel, after the claim. Refused (or failed): the pickup waits for confirmation again. */
    private function release(int $orderId, Actor $actor, string $state): void
    {
        try {
            $this->fulfilment->cancel($orderId, $actor, self::NOTE);
        } catch (Throwable $e) {
            if (DB::table('orders')->where('id', $orderId)->where('status', 'processing')->exists()) {
                DB::table(self::TABLE)->where('order_id', $orderId)->where('state', $state)->update(['state' => self::AWAITING, 'closed_at' => null]);
            }

            throw $e;
        }
        self::audit($orderId, $state);
    }

    private function close(int $orderId, string $state): bool
    {
        return DB::table(self::TABLE)->where('order_id', $orderId)->where('state', self::AWAITING)
            ->when($state === self::EXPIRED, fn (Builder $q) => $q->where('confirm_by', '<', now()))
            ->update(['state' => $state, 'closed_at' => now()]) > 0;
    }

    private static function already(): string
    {
        return ManageText::t('pickup_checks.already', 'هذا الحجز لم يعد في انتظار التأكيد. حدّث الصفحة.');
    }

    private static function audit(int $orderId, string $to): void
    {
        $raw = DB::table('orders')->where('id', $orderId)->first(['order_number', 'storefront_id']);
        $order = is_object($raw) ? Row::cast($raw) : null;
        $number = $order === null ? null : Row::nstr($order, 'order_number');
        ActivityLog::record('orders', $orderId, ActivityLog::UPDATED, ['pickup_confirmation' => self::AWAITING], ['pickup_confirmation' => $to],
            $number === null || trim($number) === '' ? '#'.$orderId : $number, $order === null ? null : Row::nint($order, 'storefront_id'));
    }
}
