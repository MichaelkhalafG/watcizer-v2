<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Inventory\Actor;
use App\Domain\Orders\OrderCustomer;
use App\Domain\Pickup\PickupCheckout;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupLifecycle;
use App\Domain\Pickup\PickupSuspicion;
use App\Models\Storefront\Storefront;
use App\Support\Coerce;
use App\Support\LocalisedName;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * /manage/storefronts/{storefront}/pickup-checks - PICKUPS AWAITING CONFIRMATION (release 29 Dec 2026, part D). The
 * pay-at-the-store pickups of one shop the team has to call about, the one with the least time left first, and behind a
 * filter the reservations made before the release, which nothing cancels by itself. For whoever moves orders forward
 * (`manage-order-fulfilment`): Confirm, and Cancel only while a pickup is still awaiting - every other cancel stays an
 * administrator's.
 */
final class PickupChecksController
{
    private const PER_PAGE = 50;

    public function __construct(private readonly PickupChecks $checks) {}

    public function index(Request $request, Storefront $storefront): Response
    {
        $sf = (int) $storefront->id;
        $old = $request->query('view') === 'old';
        $base = DB::table(PickupCheckout::TABLE.' as p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->leftJoin(PickupChecks::TABLE.' as c', 'c.order_id', '=', 'p.order_id')
            ->where('p.storefront_id', $sf)->where('p.pay_at_store', true);
        $waiting = (clone $base)->where('c.state', PickupChecks::AWAITING);
        // made before the release: open, and with no confirmation row
        $before = (clone $base)->whereNull('c.id')->where('p.status', PickupLifecycle::RESERVED)->where('o.status', 'processing');
        $counts = ['waiting' => (clone $waiting)->count(), 'old' => (clone $before)->count()];

        $page = max(1, Coerce::int($request->query('page', '1')));
        $rows = ($old ? $before->orderBy('p.reserved_at') : $waiting->orderBy('c.confirm_by'))->orderBy('p.order_id')
            ->forPage($page, self::PER_PAGE)
            ->get(['p.order_id', 'o.order_number', 'p.store_name_en', 'p.store_name_ar', 'p.reserved_at', 'c.confirm_by', 'c.reasons'])
            ->map(static fn (\stdClass $raw): \stdClass => Row::cast($raw));
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = Row::int($row, 'order_id');
        }
        $people = OrderCustomer::forOrders($ids);
        $items = self::items($ids);
        $list = [];
        foreach ($rows as $row) {
            $id = Row::int($row, 'order_id');
            $by = Row::nstr($row, 'confirm_by');
            $reasons = json_decode(Row::nstr($row, 'reasons') ?? '[]', true);
            $list[] = [
                'id' => $id,
                'number' => Row::str($row, 'order_number'),
                'at' => PickupLifecycle::cairo(Row::nstr($row, 'reserved_at')),
                'store' => LocalisedName::pick(Row::nstr($row, 'store_name_ar'), Row::nstr($row, 'store_name_en'), ''),
                'items' => $items[$id] ?? [],
                'name' => ($people[$id] ?? null)?->name,
                'phone' => ($people[$id] ?? null)?->phone,
                'minutes_left' => $by === null ? null : max(0, (int) floor(now()->diffInMinutes(Carbon::parse($by), false))),
                'reasons' => array_map(static fn (mixed $c): string => PickupSuspicion::label(Coerce::str($c)), array_values(is_array($reasons) ? $reasons : [])),
            ];
        }
        $shops = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $shops[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }

        return Inertia::render('Manage/PickupChecks/Index', [
            'storefront' => ['id' => $sf, 'name' => (string) $storefront->name],
            'storefronts' => $shops,
            'view' => $old ? 'old' : 'waiting',
            'counts' => $counts,
            'rows' => $list,
            'page' => $page,
            'pages' => max(1, (int) ceil($counts[$old ? 'old' : 'waiting'] / self::PER_PAGE)),
        ]);
    }

    public function confirm(Request $request, Storefront $storefront, int $order): RedirectResponse
    {
        self::requireOf($storefront, $order);

        return $this->answer(fn () => $this->checks->confirm($order, self::actor($request)),
            ManageText::t('pickup_checks.confirmed', 'تم تأكيد الحجز. جهّزه الآن للاستلام.'));
    }

    public function cancel(Request $request, Storefront $storefront, int $order): RedirectResponse
    {
        self::requireOf($storefront, $order);

        return $this->answer(fn () => $this->checks->cancel($order, self::actor($request)),
            ManageText::t('pickup_checks.cancelled', 'تم إلغاء الحجز وعادت القطع إلى المخزون.'));
    }

    /** @param  \Closure(): void  $do */
    private function answer(\Closure $do, string $status): RedirectResponse
    {
        try {
            $do();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['pickup' => $e->getMessage()]);
        }

        return back()->with('status', $status);
    }

    /** The order must be a pickup of the shop in the address: another shop's is "not there". */
    private static function requireOf(Storefront $storefront, int $order): void
    {
        abort_unless(DB::table(PickupChecks::TABLE)->where('order_id', $order)->where('storefront_id', $storefront->id)->exists(), 404);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<array{title: string, quantity: int, gift: bool}>>
     */
    private static function items(array $ids): array
    {
        $out = [];
        $query = DB::table('order_items as oi')
            ->leftJoin('catalog_products as p', 'p.id', '=', 'oi.product_id')
            ->leftJoin('catalog_product_translations as ar', fn (JoinClause $j) => $j->on('ar.product_id', '=', 'oi.product_id')->where('ar.locale', '=', 'ar'))
            ->leftJoin('catalog_product_translations as en', fn (JoinClause $j) => $j->on('en.product_id', '=', 'oi.product_id')->where('en.locale', '=', 'en'))
            ->whereIn('oi.order_id', $ids)->orderBy('oi.id');
        foreach ($query->get(['oi.order_id', 'oi.quantity', 'oi.is_reward', 'p.wa_code', 'ar.title as title_ar', 'en.title as title_en']) as $raw) {
            $row = Row::cast($raw);
            $out[Row::int($row, 'order_id')][] = [
                'title' => LocalisedName::pick(Row::nstr($row, 'title_ar'), Row::nstr($row, 'title_en'), Row::nstr($row, 'wa_code') ?? ''),
                'quantity' => Row::int($row, 'quantity'),
                'gift' => Row::bool($row, 'is_reward'),
            ];
        }

        return $out;
    }

    private static function actor(Request $request): Actor
    {
        $user = $request->user();

        return Actor::user($user === null ? null : Coerce::int($user->getAuthIdentifier()));
    }
}
