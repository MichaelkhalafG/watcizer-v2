<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Orders\OrderCustomer;
use App\Domain\Orders\OrderTotals;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupCheckout;
use App\Domain\Pickup\PickupLifecycle;
use App\Storefront\ImageUrl;
use App\Storefront\StorefrontHasNoIdentity;
use App\Storefront\StorefrontIdentity;
use App\Storefront\StorefrontUrls;
use App\Transform\Row;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The flat, template-ready array the three ported order e-mails render — built from CORE's clean
 * tables (prerequisite (a), 2026-09-13).
 *
 * ── What this class is a port of, and what it deliberately is not ────────────────────────────
 *
 * The legacy app builds this array in `App\Mail\Concerns\BuildsOrderEmailData`, from Eloquent
 * models with translatable relations (`$item->product->translate('ar')->product_title`). Core has
 * no `Order` model and no Astrotomic; it has query builders over `catalog_*`. So the TEMPLATES
 * are ported byte-for-byte and this BUILDER is rewritten against core's schema, producing the
 * same keys with the same meanings. The key list is the contract between the two, and
 * `OrderEmailContractTest` asserts it against the legacy trait's own `return` statement so a
 * drift shows up as a failing test rather than as a blank line in a customer's e-mail.
 *
 * Two keys the legacy array carries are deliberately absent:
 *
 *   - `order` — the Eloquent model itself. No template reads it, and core has no model to put
 *     there. Passing a fabricated stdClass would invite a template to start using it.
 *   - `logo` — `config('watchizer.brand.logo')`, a URL on the legacy host. No template reads it
 *     either: `partials/header.blade.php` renders the wordmark as TEXT on purpose (its own
 *     comment: the dark logo was invisible on the black bar and Gmail strips the CSS filter that
 *     would recolour it). So the ported e-mails load NO image from the legacy host for branding —
 *     the only remote images are the product thumbnails, and those are built below through
 *     core's own `ImageUrl`, from core's own `storefront.asset_base`.
 *
 * ── Where the URLs point ─────────────────────────────────────────────────────────────────────
 *
 * `trackUrl` is the ORDER'S OWN storefront (`storefronts.domain`), not one global `FRONTEND_URL`
 * as in legacy. That is a deliberate improvement, not a port: the whole point of the clean core
 * is two storefronts, and mailing a Brand Fashion customer a watchizereg.com tracking link is the
 * defect the legacy shape guarantees. `dashboardUrl` is core's own order screen, on the dashboard's
 * PINNED host (`notifications.manage_url`) rather than on whatever host is serving the request
 * (`manage.orders.show`), so the admin notification's button opens the dashboard the operator
 * actually uses after the switch.
 */
final class OrderEmailData
{
    /**
     * Everything the three templates render, or NULL when the order does not exist.
     *
     * One call = five queries, whatever the order's size (the order + storefront, the user, the
     * address + city, the product lines, the offer lines). No per-item query: an e-mail built in
     * a checkout request is on the shopper's clock.
     *
     * @return array<string, mixed>|null
     */
    public static function for(int $orderId): ?array
    {
        $raw = DB::table('orders as o')
            ->leftJoin('storefronts as s', 's.id', '=', 'o.storefront_id')
            ->where('o.id', $orderId)
            ->first([
                'o.id', 'o.order_number', 'o.status', 'o.total_price_for_order', 'o.payment_method',
                'o.paid_via_provider', 'o.paid_via_method', 'o.note', 'o.guest_name', 'o.guest_email',
                'o.guest_phone', 'o.user_id', 'o.address_id', 'o.storefront_id', 'o.created_at',
                's.name as storefront_name', 's.domain as storefront_domain',
            ]);

        if (! is_object($raw)) {
            return null;
        }
        $storefrontId = Row::nint(Row::cast($raw), 'storefront_id');
        if ($storefrontId === null) {
            throw StorefrontHasNoIdentity::for(0, 'the order carries no storefront_id (backlog: the nine NULL-storefront orders; `orders:backfill-storefront`)');
        }
        $identity = StorefrontIdentity::for($storefrontId);
        $order = Row::cast($raw);

        $customer = OrderCustomer::of($orderId);
        $address = self::address(Row::nint($order, 'address_id'));
        $pickup = PickupCheckout::facts($orderId);

        /*
         * The totals block comes from OrderTotals — the same answer the dashboard shows. The old
         * derivation here (total minus today's city price) printed a Subtotal that was already
         * post-sale beside a Discount off list price, a column no customer could add up.
         */
        $totals = OrderTotals::of($orderId);
        $items = self::items($orderId, $totals);

        $status = Row::str($order, 'status');
        $paymentMethod = Row::nstr($order, 'payment_method') ?? '';

        return [
            'orderNumber' => Row::str($order, 'order_number'),
            'orderId' => Row::int($order, 'id'),
            'createdAt' => self::createdAt(Row::nstr($order, 'created_at')),
            'status' => $status,
            'statusEn' => self::statusLabel($status, 'en'),
            'statusAr' => self::statusLabel($status, 'ar'),

            // Who the customer is comes from OrderCustomer — the ONE definition the dashboard's
            // order screens use too (2026-09-26). The rules are the ones this builder always had.
            'customerName' => $customer->name ?? 'Guest',
            'customerEmail' => $customer?->email,
            'customerPhone' => $customer->phone ?? '',
            'isGuest' => Row::nint($order, 'user_id') === null,

            'addressLine' => $address['line'],
            'cityEn' => $address['city_en'],
            'cityAr' => $address['city_ar'],

            'items' => $items,
            'subtotal' => $totals === null ? 0.0 : $totals->list,
            'discount' => $totals === null ? 0.0 : $totals->saleDiscount,
            'promotion' => $totals === null ? 0.0 : $totals->promotion,
            'promotionName' => $totals?->promotionName,
            'freeShipping' => $totals !== null && $totals->freeShipping,
            'shippingCost' => $totals === null ? 0.0 : $totals->shipping,
            // the order's cart add-ons as charged (2026-11-29): one line each under delivery; [] when it has none
            'addons' => $totals === null ? [] : $totals->addons,
            'total' => $totals === null ? (float) Row::money($order, 'total_price_for_order') : $totals->total,
            // Whole pounds when every figure is whole, else two decimals for ALL of them: rounding
            // each line on its own could make a correct column add up one pound out.
            'moneyDecimals' => $totals === null ? 0 : self::moneyDecimals($totals),
            'note' => Row::nstr($order, 'note'),

            // a PICKUP order (2026-11-14): the store, the code, the ready window — null for a delivery
            'pickup' => $pickup,
            'pickupHoldHours' => $pickup === null ? null : Pickup::settings(Row::int($order, 'storefront_id'))['hold_hours'],
            // when a READY pickup must be collected by, on the Cairo clock the customer reads (null before ready)
            'pickupCollectBy' => $pickup === null || $pickup['expires_at'] === null ? null : [
                'en' => PickupLifecycle::cairo($pickup['expires_at'], 'l j M Y, H:i'),
                'ar' => self::arabicTime($pickup['expires_at']),
            ],
            'paymentEn' => $pickup !== null && $pickup['pay_at_store'] ? 'Pay at the store' : self::paymentLabel($paymentMethod, 'en'),
            'paymentAr' => $pickup !== null && $pickup['pay_at_store'] ? 'الدفع في الفرع' : self::paymentLabel($paymentMethod, 'ar'),
            'paymentStatus' => self::paymentStatusLabel($orderId, $paymentMethod),

            // Branding + links, all from the ORDER'S OWN STOREFRONT row (W2, 2026-10-13): the name,
            // the wordmark, the WhatsApp number and the copyright line, through StorefrontIdentity;
            // the order-list link on that storefront's site. No fallback: an order with no
            // storefront, or a storefront with no identity, throws and the mailer PARKS the row.
            // This used to read "Watchizer" when the row had no name, Watchizer's config for the
            // number and the copyright, and `watchizereg.com` when the order had no domain.
            ...$identity->viewData(),
            'trackUrl' => self::trackUrl($storefrontId),
            // the shop's front page — "order again" after a pickup reservation expired
            'shopUrl' => StorefrontUrls::frontend($storefrontId),
            'dashboardUrl' => self::dashboardUrlFor(Row::int($order, 'id')),
            // W3 (2026-10-13): which storefront's MAILBOX the message leaves from. Not a template
            // key; the mailer reads it. Every mailable receives it and none renders it.
            'storefrontId' => $storefrontId,
        ];
    }

    /**
     * The keys every template may read. Public because the contract test asserts on it, and
     * because a key missing from a Blade view is a silent empty string, not an error.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return [
            'orderNumber', 'orderId', 'createdAt', 'status', 'statusEn', 'statusAr',
            'customerName', 'customerEmail', 'customerPhone', 'isGuest',
            'addressLine', 'cityEn', 'cityAr',
            // 2026-11-14 (click & collect): a pickup order's store, code and ready window (null for a delivery), and the hold
            'pickup', 'pickupHoldHours', 'pickupCollectBy', 'shopUrl',
            'items', 'subtotal', 'discount', 'promotion', 'promotionName', 'freeShipping', 'shippingCost', 'addons', 'total', 'moneyDecimals', 'note',
            'paymentEn', 'paymentAr', 'paymentStatus',
            'brandName', 'copyright', 'whatsappUrl', 'trackUrl', 'dashboardUrl',
            // W2 (2026-10-13): the storefront's wordmark image, on its own asset host.
            'wordmarkUrl',
            // 2026-11-25: the shop's support e-mail, the footer's contact line (null when the shop has none).
            'supportEmail',
            // W3 (2026-10-13): the storefront whose mailbox sends it (read by OrderMailer, not a view).
            'storefrontId',
        ];
    }

    // ── the pieces ───────────────────────────────────────────────────────────────────────────

    private static function moneyDecimals(OrderTotals $t): int
    {
        foreach ([$t->list, $t->saleDiscount, $t->promotion, $t->shipping, $t->addonsTotal, $t->total, ...array_map(fn (array $a): float => $a['price'], $t->addons)] as $v) {
            if (abs($v - round($v)) > 0.001) {
                return 2;
            }
        }

        return 0;
    }

    /**
     * The address, its city in BOTH locales, and the shipping cost the totals are derived from.
     *
     * The city NAME lives in `shipping_city_translations` and the COST on the city row — measured,
     * not assumed (`shipping_cities` carries an id, a cost and timestamps and nothing else).
     *
     * @return array{line: string, phone: string, phone_alt: string, city_en: string, city_ar: string, shipping_cost: float}
     */
    private static function address(?int $addressId): array
    {
        $empty = ['line' => '', 'phone' => '', 'phone_alt' => '', 'city_en' => '', 'city_ar' => '', 'shipping_cost' => 0.0];
        if ($addressId === null) {
            return $empty;
        }

        $row = DB::table('addresses as a')
            ->leftJoin('shipping_cities as c', 'c.id', '=', 'a.shipping_city_id')
            ->leftJoin('shipping_city_translations as ten', function (JoinClause $join): void {
                $join->on('ten.shipping_city_id', '=', 'a.shipping_city_id')->where('ten.locale', '=', 'en');
            })
            ->leftJoin('shipping_city_translations as tar', function (JoinClause $join): void {
                $join->on('tar.shipping_city_id', '=', 'a.shipping_city_id')->where('tar.locale', '=', 'ar');
            })
            ->where('a.id', $addressId)
            ->first([
                'a.address_line', 'a.phone_number_one', 'a.phone_number_two',
                'c.shipping_cost', 'ten.city_name as city_en', 'tar.city_name as city_ar',
            ]);

        if (! is_object($row)) {
            return $empty;
        }
        $address = Row::cast($row);

        return [
            'line' => Row::nstr($address, 'address_line') ?? '',
            // Both phones, unmerged: the guest's number sits BETWEEN them in the legacy order of
            // preference, and only the caller has the order to supply it.
            'phone' => Row::nstr($address, 'phone_number_one') ?? '',
            'phone_alt' => Row::nstr($address, 'phone_number_two') ?? '',
            'city_en' => Row::nstr($address, 'city_en') ?? '',
            'city_ar' => Row::nstr($address, 'city_ar') ?? '',
            'shipping_cost' => (float) (Row::nmoney($address, 'shipping_cost') ?? '0'),
        ];
    }

    /**
     * The lines in the shape `partials/product-row.blade.php` reads. The totals are NOT derived here
     * any more — OrderTotals owns them, so the e-mail and the dashboard cannot disagree.
     *
     * An order line points at a PRODUCT or at an OFFER, never both, and offers are still on the
     * legacy-shaped `offers` table (the clean offers module is wave 4D) — so both are read, and a
     * line whose subject has since been deleted still renders with its stored price and quantity
     * rather than disappearing from the customer's own receipt.
     *
     * @return list<array<string, mixed>>
     */
    private static function items(int $orderId, ?OrderTotals $totals): array
    {
        $rows = DB::table('order_items as oi')
            ->leftJoin('catalog_products as p', 'p.id', '=', 'oi.product_id')
            ->leftJoin('catalog_product_translations as pen', function (JoinClause $join): void {
                $join->on('pen.product_id', '=', 'oi.product_id')->where('pen.locale', '=', 'en');
            })
            ->leftJoin('catalog_product_translations as par', function (JoinClause $join): void {
                $join->on('par.product_id', '=', 'oi.product_id')->where('par.locale', '=', 'ar');
            })
            ->leftJoin('catalog_product_variants as v', 'v.id', '=', 'oi.variant_id')
            ->leftJoin('offers as f', 'f.id', '=', 'oi.offer_id')
            ->leftJoin('offer_translations as fen', function (JoinClause $join): void {
                $join->on('fen.offer_id', '=', 'oi.offer_id')->where('fen.locale', '=', 'en');
            })
            ->leftJoin('offer_translations as far', function (JoinClause $join): void {
                $join->on('far.offer_id', '=', 'oi.offer_id')->where('far.locale', '=', 'ar');
            })
            ->where('oi.order_id', $orderId)
            ->orderBy('oi.id')
            /*
             * `select()` FIRST and then `selectRaw()`, never a column list passed to `get()`:
             * `get([...])` is silently ignored once the select list has been set, so the
             * sub-select alone would have been the whole projection. It threw on the first
             * accessor when this was run against a real order, which is how it was found.
             */
            ->select([
                'oi.id', 'oi.product_id', 'oi.offer_id', 'oi.quantity', 'oi.piece_price', 'oi.total_price',
                'oi.type_stock', 'oi.color_band', 'oi.color_dial', 'oi.is_reward',
                'p.wa_code', 'p.sku',
                'pen.title as title_en', 'par.title as title_ar',
                'v.label as variant_label', 'v.sku as variant_sku',
                'f.wa_code as offer_code', 'f.image as offer_image',
                'fen.offer_name as offer_name_en', 'far.offer_name as offer_name_ar',
            ])
            // The cover image, one sub-select in the projection rather than a query per line.
            ->selectRaw('(SELECT ci.path FROM catalog_product_images ci WHERE ci.product_id = oi.product_id AND ci.is_cover = 1 ORDER BY ci.sort, ci.id LIMIT 1) AS cover_path')
            ->get();

        $items = [];

        foreach ($rows as $raw) {
            $row = Row::cast($raw);
            $isProduct = Row::nint($row, 'product_id') !== null;

            $nameEn = $isProduct ? Row::nstr($row, 'title_en') : Row::nstr($row, 'offer_name_en');
            $nameAr = $isProduct ? Row::nstr($row, 'title_ar') : Row::nstr($row, 'offer_name_ar');

            $qty = Row::int($row, 'quantity');
            $unit = (float) Row::money($row, 'piece_price');
            $lineTotal = (float) (Row::nmoney($row, 'total_price') ?? '0');
            $lineTotal = $lineTotal > 0.0 ? $lineTotal : $unit * $qty;

            /*
             * The VARIANT is named in the English line when the order carries one — core sells a
             * size/colour the warehouse has to pick, and the legacy trait had no variant to name.
             * Appended rather than replacing, so a customer who reads Arabic still gets the
             * Arabic title unchanged on the second line.
             */
            $variant = Row::nstr($row, 'variant_label');

            $items[] = [
                'name_en' => self::itemName($nameEn, $nameAr, $variant, 'Item'),
                'name_ar' => self::itemName($nameAr, $nameEn, $variant, 'منتج'),
                'image' => self::itemImage($isProduct, Row::nstr($row, 'cover_path'), Row::nstr($row, 'offer_image')),
                'qty' => $qty,
                'unit_price' => $unit,
                'line_total' => $lineTotal,
                'code' => $isProduct
                    ? (Row::nstr($row, 'variant_sku') ?? Row::nstr($row, 'wa_code') ?? Row::nstr($row, 'sku'))
                    : Row::nstr($row, 'offer_code'),
                // One code, one column (item 4). `sku` is the survivor of the merge.
                'model' => $isProduct ? Row::nstr($row, 'sku') : null,
                'type_stock' => Row::nstr($row, 'type_stock'),
                // The line's FINISH as a list of hexes: one, or several for a two-tone finish stored
                // joined by '/' (2026-09-27) — so the template draws one dot per colour instead of
                // pasting "#C0C0C0/#1F3A5F" into a CSS background.
                'color_band' => self::hexes(Row::nstr($row, 'color_band')),
                'color_dial' => self::hexes(Row::nstr($row, 'color_dial')),
                // A promotion's free item: a real line at zero price, shown as a GIFT so the
                // customer reads it as one rather than as a product priced at nothing.
                'is_gift' => Row::bool($row, 'is_reward'),
                // The list price of THIS line, when it sold below it — struck through beside what
                // was paid, so the rows explain the Subtotal/Discount block underneath them.
                'list_total' => $totals?->lineList[Row::int($row, 'id')] ?? $lineTotal,
            ];
        }

        return $items;
    }

    private static function itemName(?string $preferred, ?string $fallback, ?string $variant, string $last): string
    {
        $name = $preferred ?? $fallback ?? $last;
        if ($name === '') {
            $name = $fallback ?? $last;
        }

        return $variant === null || $variant === '' ? $name : $name.' — '.$variant;
    }

    /**
     * The thumbnail, through CORE's URL builder.
     *
     * `catalog_product_images.path` already carries its folder (`Product/x.webp`), which is why
     * `ImageUrl::src()` is the right door; an offer still stores a bare filename in the legacy
     * `Offer` folder, so that one is prefixed. Both resolve against `storefront.asset_base`, so
     * pointing the shared `Uploads_Images` tree at core on switch night moves these URLs with it
     * and nothing in this file changes.
     */
    private static function itemImage(bool $isProduct, ?string $coverPath, ?string $offerImage): ?string
    {
        if ($isProduct) {
            return $coverPath === null || $coverPath === '' ? null : ImageUrl::src($coverPath);
        }

        return $offerImage === null || $offerImage === '' ? null : ImageUrl::src('Offer/'.$offerImage);
    }

    /** `d M Y, H:i`, the legacy format exactly — the string a customer compares with their bank. */
    /** @return list<string> the '/'-joined finish split into hexes; [] when the line has none */
    private static function hexes(?string $stored): array
    {
        return array_values(array_filter(array_map('trim', explode('/', $stored ?? '')), fn (string $h): bool => $h !== ''));
    }

    /** A time on the app clock, in Arabic as the customer reads it on the Cairo clock: "الثلاثاء 17 نوفمبر 2026، 18:22". */
    private static function arabicTime(string $time): string
    {
        return Carbon::parse($time, config()->string('app.timezone'))->timezone('Africa/Cairo')->settings(['locale' => 'ar'])->translatedFormat('l j F Y، H:i');
    }

    private static function createdAt(?string $timestamp): string
    {
        if ($timestamp === null || $timestamp === '') {
            return '';
        }

        $time = strtotime($timestamp);

        return $time === false ? '' : date('d M Y, H:i', $time);
    }

    /**
     * The six labels, in both languages — the legacy map verbatim, including the two values M1i
     * added to the enum on 2026-09-12.
     *
     * `completed` keeps its legacy wording here ("Completed" / "مكتمل") on purpose, even though
     * core's own dashboard now labels it "مغلق": this is the CUSTOMER's copy, and it is the copy
     * `order-status-update.blade.php` was written around. The dashboard label describes the shop's
     * workflow; this one describes the customer's order.
     */
    private static function statusLabel(string $status, string $locale): string
    {
        $map = [
            'pending' => ['en' => 'Pending', 'ar' => 'قيد الانتظار'],
            'processing' => ['en' => 'Processing', 'ar' => 'قيد التجهيز'],
            'shipped' => ['en' => 'Shipped', 'ar' => 'تم الشحن'],
            'delivered' => ['en' => 'Delivered', 'ar' => 'تم التسليم'],
            'completed' => ['en' => 'Completed', 'ar' => 'مكتمل'],
            'cancelled' => ['en' => 'Cancelled', 'ar' => 'ملغي'],
        ];

        return $map[$status][$locale] ?? ucfirst($status);
    }

    private static function paymentLabel(string $method, string $locale): string
    {
        $en = ['cash' => 'Cash on Delivery', 'paymob' => 'Paid Online (Card / Wallet)', 'whatsapp' => 'WhatsApp Order'];
        $ar = ['cash' => 'الدفع عند الاستلام', 'paymob' => 'بطاقة / محفظة إلكترونية', 'whatsapp' => 'طلب عبر واتساب'];
        $map = $locale === 'ar' ? $ar : $en;

        return $map[$method] ?? $method;
    }

    /**
     * "Paid" / "Pending", for the admin notification's Order Information block.
     *
     * Legacy read `$order->paymentStatus->success` — the hasOne, i.e. whichever row the relation
     * happened to return. Core asks the question the operator means: is there a SUCCESSFUL attempt
     * on this order? A declined first attempt followed by a successful retry reads "Paid" here and
     * read "Pending" in legacy, which was a defect in an e-mail an operator uses to decide whether
     * to pack a parcel.
     */
    private static function paymentStatusLabel(int $orderId, string $method): string
    {
        if ($method === 'cash') {
            return 'Cash on Delivery (unpaid)';
        }
        if ($method === 'whatsapp') {
            return 'Pending (WhatsApp)';
        }

        $paid = DB::table('payment_statuses')
            ->where('order_id', $orderId)
            ->where('success', 'true')
            ->exists();

        return $paid ? 'Paid' : 'Pending';
    }

    /** The dashboard path an order opens at. Pinned beside the host it hangs on. */
    public const MANAGE_ORDER_PATH = '/manage/orders/';

    /**
     * The "track your order" link, on the order's OWN storefront's site — `StorefrontUrls::frontend()`,
     * which throws for a storefront with no host (A2, 2026-10-13). This used to fall back to
     * `watchizereg.com` for an order whose storefront had no domain: a Brand Fashion link to
     * Watchizer, which batch 1's "no fallback anywhere" did not yet cover.
     */
    private static function trackUrl(int $storefrontId): string
    {
        return StorefrontUrls::frontend($storefrontId).'/order-list';
    }

    /**
     * The "Open Order" button, on the dashboard's ONE address (review 🟠-5).
     *
     * Built from `notifications.manage_url` and not from `route()`. `route()` takes its host from
     * the current request, and this e-mail is composed while serving `add_order` on
     * **api.watchizereg.com** — where `.htaccess` §4 answers 404 for `/manage`. So every admin
     * order e-mail would have carried a button to a 404, and the sender would have been the one
     * application that knew the right address.
     *
     * The PATH is a literal for the same reason `CallbackDestination::path()` is, and
     * `OrderMailLinksTest` asserts it still matches the registered `manage.orders.show` route, so
     * the two cannot drift apart without a test failing.
     */
    public static function dashboardUrlFor(int $orderId): string
    {
        return config()->string('notifications.manage_url').self::MANAGE_ORDER_PATH.$orderId;
    }
}
