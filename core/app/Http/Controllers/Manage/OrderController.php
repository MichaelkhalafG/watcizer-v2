<?php

namespace App\Http\Controllers\Manage;

use App\Domain\Access\Preferences;
use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Domain\Addons\CartAddons;
use App\Domain\Inventory\Actor;
use App\Domain\Gifts\CartGift;
use App\Domain\Inventory\InventoryService;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Notifications\PickupWhatsApp;
use App\Domain\Orders\OrderCustomer;
use App\Domain\Orders\OrderFulfilment;
use App\Domain\Orders\OrderTotals;
use App\Domain\Orders\ProductPeek;
use App\Domain\Orders\TestOrders;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Payment\StartFailure;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupCheckout;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupLifecycle;
use App\Domain\Promotions\PromotionDiscounts;
use App\Models\User;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\LocalisedName;
use App\Support\ManageText;
use App\Support\Table\TableExport;
use App\Support\Table\TableQuery;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Orders — the shop floor (wave 4C, AGENTS §2.7).
 *
 * ── Three abilities, not one ─────────────────────────────────────────────────────────────────
 *
 * `view-orders` reads, `manage-order-fulfilment` moves an order forward, `cancel-orders` cancels
 * and refunds. Data-entry holds the first two and not the third, because a cancellation moves
 * MONEY and returns STOCK. The split is enforced on the ROUTE (the gates) and again here for the
 * per-action buttons the screen renders, so a data-entry operator sees no cancel control AND is
 * refused by the server if they post one anyway — `OrderAuthorizationTest` proves the second by
 * direct HTTP, because a hidden menu is not a permission.
 *
 * ── What the list must not do ────────────────────────────────────────────────────────────────
 *
 * No correlated sub-select in the SELECT list (AGENTS §2.24): the item count and the payment
 * summary are read once for the page's ids through `TableQuery::paginate()`'s prepare callback.
 * At 9 orders that is invisible; the rule exists because it was measured at 7 000 products.
 */
final class OrderController
{
    public function __construct(private readonly OrderFulfilment $fulfilment) {}

    /**
     * The list, with the filters the brief names: storefront, status, date range, provider,
     * method, and a search over order number or phone.
     */
    public function index(Request $request): Response|StreamedResponse
    {
        /** @var array{items: array<int, int>, attempts: array<int, array<string, mixed>>} $extras */
        $extras = ['items' => [], 'attempts' => []];

        /*
         * ── The filter dropdowns, read ONCE ──────────────────────────────────────────────────
         *
         * Each of these lists is needed twice in this method: once as the filter's ALLOW-LIST (a
         * value outside it is discarded by `resolvedFilters()`) and once as the OPTIONS the screen
         * renders. They used to be called in both places, and each call is a separate read — three
         * for a `distinct()` (orders, attempts, configured) and one for the storefronts. Fourteen
         * queries per page load to populate three dropdowns, all of them asking the same question
         * in the same request and getting the same answer.
         *
         * Two of those reads are `SELECT DISTINCT` over `orders` on `paid_via_provider` and
         * `paid_via_method`, and NEITHER column is indexed: at 67 orders that is invisible, at the
         * 7,000 this screen is being built for it is a full scan and a filesort, twice over, for
         * nothing. Hoisting to a local is the whole fix — no cache, no memo, nothing with a
         * lifetime to get wrong, and the values cannot drift between the allow-list and the options
         * because there is now only one of each.
         */
        $storefronts = self::storefrontOptions();
        $providers = self::distinct('paid_via_provider');
        $methods = self::distinct('paid_via_method');
        // click & collect (2026-11-14): delivery or pickup, which store, and where the pickup stands
        $pickupStores = self::pickupStoreOptions();

        $table = TableQuery::for($request)
            ->sortable(['o.created_at', 'o.total_price_for_order', 'o.status', 'o.order_number'], default: 'o.created_at', direction: 'desc')
            // Every filter this screen offers is declared, so it gets a whitelist, a place in the
            // query string and a seat in the reset button — and the ones that are not a plain
            // `where(column, value)` are declared VIRTUAL and applied by `applyFilters()`.
            ->filterable([
                'storefront_id' => array_map(fn (array $o): string => $o['value'], $storefronts),
                'status' => OrderFulfilment::STATUSES,
                'provider' => array_map(fn (array $o): string => $o['value'], $providers),
                'method' => array_map(fn (array $o): string => $o['value'], $methods),
                // `null` = any scalar. An empty ARRAY would be an allow-list of nothing, and
                // `resolvedFilters()` drops a value that is not in it — so `[]` silently discards
                // every date the operator picks.
                'from' => null,
                'to' => null,
                'fulfilment' => ['delivery', 'pickup'],
                'pickup_store' => array_map(fn (array $o): string => $o['value'], $pickupStores),
                'pickup_state' => self::PICKUP_STATES,
            ])
            ->virtual(['storefront_id', 'status', 'provider', 'method', 'from', 'to', 'fulfilment', 'pickup_store', 'pickup_state'])
            /*
             * ── THE ONE EXPORT THAT CARRIES PERSONAL DATA ──────────────────────────────────
             *
             * `customer` and `phone` are here because the ORDER QUEUE already shows them: the
             * export rule is "what this operator can see", and a fulfilment sheet without a phone
             * number is useless in Egypt, where the courier's whole workflow is a phone call.
             *
             * What is deliberately NOT here, and why:
             *   • the street address, the second phone and the e-mail — they live on the order
             *     DETAIL screen, not the queue, so they are not in this payload to pick from;
             *   • the customer's account id, so an export cannot be joined back to `users`;
             *   • every payment identifier beyond "who took it and how" — no token, no card, no
             *     provider reference. `SettlementExport` is the reconciliation file and it is
             *     behind MANAGE_PAYMENTS, a different ability on purpose.
             *
             * A scoped grant exports only its own storefronts' orders, because `applyScope()`
             * narrowed the QUERY before this ever runs (§2.18) — not because the file filters.
             *
             * FLAGGED FOR THE DEVELOPER (2026-09-14): if a customer phone in a downloadable file
             * is not acceptable, the single change is to drop the two lines below; nothing else
             * moves. See docs/wave4d.
             */
            ->exportable([
                'order_number' => ManageText::t('common.order_number', 'رقم الطلب'),
                'created_at' => ManageText::t('common.date', 'التاريخ'),
                'status_label' => ManageText::t('common.status', 'الحالة'),
                'total' => ManageText::t('common.total', 'الإجمالي'),
                'payment_method' => ManageText::t('orders.payment_method', 'طريقة الدفع'),
                'paid_via_provider' => ManageText::t('orders.payment_provider', 'مزوّد الدفع'),
                // NOT `orders.payment_method`: that column is what the customer CHOSE, this one is
                // what the money actually came through. Same word in English until you read both
                // columns side by side in the file, which is exactly when it matters.
                'paid_via_method' => ManageText::t('orders.payment_channel', 'وسيلة الدفع'),
                'customer' => ManageText::t('common.customer', 'العميل'),
                'phone' => ManageText::t('common.phone', 'الهاتف'),
                'items' => ManageText::t('orders.item_count', 'عدد الأصناف'),
                'storefront' => ManageText::t('common.storefront', 'المتجر'),
                'fulfilment_label' => ManageText::t('pickup.fulfilment', 'الاستلام'),
                'last_attempt' => [ManageText::t('orders.last_attempt', 'آخر محاولة دفع'), fn (array $row): string => Coerce::str(
                    Coerce::arr($row['last_attempt'] ?? null)['status'] ?? null
                )],
            ], 'orders');

        $query = DB::table('orders as o')
            ->leftJoin('storefronts as s', 's.id', '=', 'o.storefront_id')
            // one row per order at most (order_pickups.order_id is UNIQUE), so the join never multiplies the queue
            ->leftJoin('order_pickups as p', 'p.order_id', '=', 'o.id')
            ->select([
                'o.id', 'o.order_number', 'o.status', 'o.total_price_for_order', 'o.payment_method',
                'o.paid_via_provider', 'o.paid_via_method', 'o.guest_name', 'o.guest_phone',
                'o.payment_started_provider', 'o.payment_started_method', 'o.'.TestOrders::COLUMN,
                'o.storefront_id', 'o.created_at', 's.name as storefront_name', 'o.fulfilment',
                'p.status as pickup_status', 'p.store_name_en as pickup_store_en', 'p.store_name_ar as pickup_store_ar',
                'p.expires_at as pickup_expires_at', 'p.reserved_at as pickup_reserved_at', 'p.ready_max_days as pickup_max_days',
            ]);

        // 🟠-3: a SCOPED grant sees only its own storefronts' orders, constrained in the QUERY.
        // AGENTS §2.18 promises a scoped grant cannot read another storefront's data; before this
        // the promise held for every catalogue screen and not for this one, because the queue is
        // deliberately cross-storefront and nothing narrowed it. The UI stays one queue — a scoped
        // operator simply has a smaller one.
        self::applyScope($query);

        self::applyFilters($query, $table->resolvedFilters(), $request);

        $prepare = function (array $rows) use (&$extras): void {
            $extras = self::pageExtras(Coerce::objectList($rows));
        };

        $map = function (object $raw) use (&$extras): array {
            $row = Row::cast($raw);
            $id = Row::int($row, 'id');
            $status = Row::str($row, 'status');
            $customer = $extras['customers'][$id] ?? null;

            return [
                'id' => $id,
                'order_number' => Row::str($row, 'order_number'),
                'status' => $status,
                'status_label' => OrderFulfilment::label($status),
                'total' => Row::str($row, 'total_price_for_order'),
                'payment_method' => Row::nstr($row, 'payment_method'),
                // Who took the money, from the attempt that succeeded (§3.9.6). A plain
                // column, NOT an append-only record: `CallbackPolicy` is what stops a
                // second success from overwriting it.
                'paid_via_provider' => Row::nstr($row, 'paid_via_provider'),
                'paid_via_method' => Row::nstr($row, 'paid_via_method'),
                // whose payment page was opened (30 Dec 2026): what the screens say while the order is not paid
                'started_provider' => Row::nstr($row, 'payment_started_provider'),
                'started_method' => Row::nstr($row, 'payment_started_method'),
                'is_test' => Row::nint($row, TestOrders::COLUMN) !== null,
                'customer' => $customer instanceof OrderCustomer ? ($customer->name ?? '—') : '—',
                'phone' => $customer instanceof OrderCustomer ? $customer->phone : null,
                'storefront' => Row::nstr($row, 'storefront_name'),
                'storefront_id' => Row::nint($row, 'storefront_id'),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
                'items' => Coerce::int($extras['items'][$id] ?? null),
                // the order's cart add-ons by name (gift wrapping and the like, 2026-11-29): a badge on the row, so
                // whoever packs the order sees it from the list. Empty for an order with none.
                'addons' => $extras['addons'][$id] ?? [],
                // The last attempt's outcome, so a "paid but pending" order is visible
                // from the list rather than only from the detail.
                'last_attempt' => $extras['attempts'][$id] ?? null,
                'url' => route('manage.orders.show', ['order' => $id]),
                // click & collect: the badge ("Pickup · Arkadia Mall", its state) — null for a delivery
                'pickup' => self::pickupBadge($row),
                'fulfilment_label' => Row::nstr($row, 'pickup_status') === null
                    ? ManageText::t('pickup.delivery', 'توصيل')
                    : ManageText::t('pickup.pickup_at', 'استلام · :store', ['store' => Row::str($row, 'pickup_store_ar')]),
            ];
        };

        if ($table->wantsExport()) {
            // The file is counted and added up, so it holds real orders only: the queue shows a TEST order with its badge,
            // the export leaves it out (30 Dec 2026). And its words are the screen's: "paymob" was every online payment.
            TestOrders::exclude($query);

            return $table->export($query, fn (object $raw): array => self::exportWords($map($raw)), $prepare);
        }

        /*
         * Opening the queue discharges the badge's promise — "there is something here you have not
         * looked at" — so the stamp moves now, for THIS operator only.
         *
         * After the render data is built, and not on the export path: a CSV download is not looking
         * at the queue, and clearing somebody's badge because they exported a file would hide the
         * orders they were about to work.
         */
        $actor = $request->user();
        if ($actor instanceof User) {
            Preferences::markOrdersSeen($actor);
        }

        return Inertia::render('Manage/Orders/Index', [
            'table' => $table->paginate($query, $map, $prepare),
            'filters' => [
                'storefronts' => $storefronts,
                'statuses' => array_map(
                    fn (string $s): array => ['value' => $s, 'label' => OrderFulfilment::label($s)],
                    OrderFulfilment::STATUSES,
                ),
                'providers' => $providers,
                'methods' => $methods,
                'pickup_stores' => $pickupStores,
                'pickup_states' => array_map(
                    fn (string $s): array => ['value' => $s, 'label' => self::pickupStateLabel($s)],
                    self::PICKUP_STATES,
                ),
            ],
            'abilities' => [
                'fulfil' => Gate::allows(Role::MANAGE_ORDER_FULFILMENT),
                'cancel' => Gate::allows(Role::CANCEL_ORDERS),
                // The settlement export is payment reconciliation, not order work: its route sits
                // behind `manage-payments`, so the button must ask for that ability and not guess
                // from a neighbouring one.
                'settle' => Gate::allows(Role::MANAGE_PAYMENTS),
            ],
            // Customers who were CHARGED while their order does not show it (2026-11-05): the
            // queue opens with them, because a finding that lives only on one order's page is a
            // charged customer waiting for somebody to stumble on it (order 000092).
            'money_alerts' => self::moneyAlerts([CallbackPolicy::OUTCOME_SUCCESS]),
            // …and the money that went BACK to a customer while its order stands as it was (30 Dec 2026)
            'refund_alerts' => self::moneyAlerts([CallbackPolicy::OUTCOME_REFUNDED, CallbackPolicy::OUTCOME_VOIDED]),
        ]);
    }

    /**
     * One order: its lines with variants, the addresses, every payment attempt, the ledger
     * movements THIS order caused, and what the screen may offer next.
     */
    public function show(Request $request, int $order): Response
    {
        $row = DB::table('orders as o')
            ->leftJoin('storefronts as s', 's.id', '=', 'o.storefront_id')
            ->where('o.id', $order)
            ->first([
                'o.id', 'o.order_number', 'o.status', 'o.total_price_for_order', 'o.payment_method',
                'o.paid_via_provider', 'o.paid_via_method', 'o.note', 'o.guest_name', 'o.guest_email',
                'o.guest_phone', 'o.user_id', 'o.address_id', 'o.storefront_id', 'o.created_at',
                'o.updated_at', 's.name as storefront_name', 'o.fulfilment',
                'o.payment_started_provider', 'o.payment_started_method', 'o.'.TestOrders::COLUMN,
            ]);

        // 404, never 403: a 403 would confirm the order exists (§3.11.14).
        abort_if(! is_object($row), 404);
        $orderRow = Row::cast($row);

        // …and the same 404 for an order OUTSIDE the acting grant's storefronts (🟠-3).
        self::requireInScope($order);
        $status = Row::str($orderRow, 'status');
        $customer = OrderCustomer::of($order);

        // Built once and read twice: the lines carry the ids the product panel is keyed on.
        $items = self::items($order);
        $productIds = [];
        foreach ($items as $item) {
            $id = Coerce::nint($item['product_id'] ?? null);
            if ($id !== null) {
                $productIds[] = $id;
            }
        }

        return Inertia::render('Manage/Orders/Show', [
            'order' => [
                'id' => Row::int($orderRow, 'id'),
                'order_number' => Row::str($orderRow, 'order_number'),
                'status' => $status,
                'status_label' => OrderFulfilment::label($status),
                'total' => Row::str($orderRow, 'total_price_for_order'),
                'payment_method' => Row::nstr($orderRow, 'payment_method'),
                'paid_via_provider' => Row::nstr($orderRow, 'paid_via_provider'),
                'paid_via_method' => Row::nstr($orderRow, 'paid_via_method'),
                'started_provider' => Row::nstr($orderRow, 'payment_started_provider'),
                'started_method' => Row::nstr($orderRow, 'payment_started_method'),
                'is_test' => Row::nint($orderRow, TestOrders::COLUMN) !== null,
                'note' => Row::nstr($orderRow, 'note'),
                // OrderCustomer, not the guest_* columns: those are empty for a registered buyer,
                // whose details are on their account and on the order's address.
                'customer' => [
                    'name' => $customer?->name,
                    'email' => $customer?->email,
                    'phone' => $customer?->phone,
                    'user_id' => Row::nint($orderRow, 'user_id'),
                ],
                'storefront' => Row::nstr($orderRow, 'storefront_name'),
                'storefront_id' => Row::nint($orderRow, 'storefront_id'),
                'created_at' => CairoTime::show(Row::nstr($orderRow, 'created_at')),
                'updated_at' => CairoTime::show(Row::nstr($orderRow, 'updated_at')),
            ],
            'items' => $items,
            'totals' => self::totals($orderRow, $items),
            /*
             * The products behind those lines, in enough detail to CONFIRM one (item 12).
             *
             * Keyed by product id and loaded with the page rather than fetched when the panel
             * opens: an order has a handful of lines, so the cost is four grouped queries and
             * nothing that can fail halfway. {@see ProductPeek}.
             */
            'products' => ProductPeek::forProducts($productIds),
            /*
             * Why this order's total is lower than its lines (M1r).
             *
             * NULL for the overwhelming majority of orders, which is the honest shape. When it is
             * set, the screen owes the operator an explanation rather than a number: a total that
             * does not match the lines, with nothing saying why, is the thing somebody telephones
             * about.
             */
            'discount' => PromotionDiscounts::forOrder($order),
            'address' => self::address(Row::nint($orderRow, 'address_id')),
            'attempts' => self::attempts($order),
            // The ledger rows this order caused — the reservation AND any release. This is what
            // makes "cancel returned the stock" visible to a human instead of asserted in a test.
            'movements' => self::movements($order),
            // units of this order that came back to a RETIRED old option (2 Jan 2027): on no shelf, added by hand
            'came_back' => self::cameBack($order),
            /*
             * What this order e-mailed, to whom, and whether it got there (prerequisite (a)).
             *
             * On the ORDER screen because "did the customer get told?" is asked about ONE order,
             * on the telephone, while somebody waits. The global queue view is
             * `php artisan mail:drain --report`, which exits non-zero while anything is failed —
             * the same split as findings: per-order here, a loud list there.
             */
            'notifications' => OrderMailer::forOrder($order),
            // a TEST order (30 Dec 2026) is only ever cancelled: no step forward is offered, and the server refuses one
            'options' => Row::nint($orderRow, TestOrders::COLUMN) === null
                ? OrderFulfilment::options($status, Row::str($orderRow, 'fulfilment'))
                : ['advance' => []] + OrderFulfilment::options($status, Row::str($orderRow, 'fulfilment')),
            // click & collect (2026-11-14): the store, the code, the clock, the actions, the WhatsApp message — null for a delivery
            'pickup' => self::pickupPanel($order, $status, $customer),
            // The callbacks that need a human (🔴-1). On the ORDER screen because that is where
            // someone can actually judge one; `php artisan payments:findings` is the queue view,
            // because a finding that only lives on one order's page is one nobody goes looking for.
            'findings' => self::findings($order),
            'abilities' => [
                'fulfil' => Gate::allows(Role::MANAGE_ORDER_FULFILMENT),
                'cancel' => Gate::allows(Role::CANCEL_ORDERS),
                // Clearing a money finding is payment work, not shop-floor work.
                'resolve_findings' => Gate::allows(Role::MANAGE_PAYMENTS),
                /*
                 * Whether the product panel may offer a link to the product SCREEN (item 12).
                 *
                 * The panel's facts are order data, and everyone who can read the order can read
                 * them. Editing the product is catalogue work, so the link is offered only to
                 * somebody the product route would actually admit — a link that 403s teaches the
                 * team to distrust the ones that work.
                 */
                'catalog' => Gate::allows(Role::MANAGE_CATALOG),
                // The settlement export is payment reconciliation, not order work: its route sits
                // behind `manage-payments`, so the button must ask for that ability and not guess
                // from a neighbouring one.
                'settle' => Gate::allows(Role::MANAGE_PAYMENTS),
            ],
        ]);
    }

    /**
     * Clear a payment finding: who, when, and why — never a silent delete.
     *
     * The row stays. "Resolved" is a decision someone made and signed, and deleting it would erase
     * the only evidence that a refund or a decline-after-payment was ever looked at.
     */
    public function resolveFinding(Request $request, int $order, int $finding): RedirectResponse
    {
        self::requireInScope($order);

        $data = Coerce::arr($request->validate([
            'note' => ['required', 'string', 'min:3', 'max:255'],
        ]));

        $row = DB::table('payment_reconciliation_findings')
            ->where('id', $finding)->where('order_id', $order)->first(['id', 'resolved_at']);
        abort_if(! is_object($row), 404);

        if (Row::nstr(Row::cast($row), 'resolved_at') !== null) {
            throw ValidationException::withMessages([
                'note' => ManageText::t('orders.finding_already_resolved', 'هذه المطابقة مُصفّاة بالفعل.'),
            ]);
        }

        DB::table('payment_reconciliation_findings')->where('id', $finding)->update([
            'resolved_at' => now(),
            'resolved_by' => Coerce::nint($request->user()?->getAuthIdentifier()),
            'note' => Coerce::str($data['note']),
        ]);

        return back()->with('status', ManageText::t(
            'orders.finding_resolved',
            'تم تصفية المطابقة مع تسجيل السبب.',
        ));
    }

    /** Move an order forward — the `manage-order-fulfilment` ability's whole purpose. */
    public function advance(Request $request, int $order): RedirectResponse
    {
        // Before anything else: an order outside the acting grant's storefronts does not exist for
        // this session, at a write verb exactly as at a read (🟠-3). Scoping the list and the
        // detail while leaving the verbs open would have been a half fix — and was, until a test
        // drove a PUT at another storefront's order and got a redirect instead of a 404.
        self::requireInScope($order);

        $data = Coerce::arr($request->validate([
            'status' => ['required', 'string', Rule::in(OrderFulfilment::STATUSES)],
        ]));

        try {
            $this->fulfilment->advance($order, Coerce::str($data['status']), self::actor($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('orders.status_updated', 'تم تحديث حالة الطلب.'));
    }

    /** Pickup: the order is at its store — start the hold clock and e-mail the customer. */
    public function pickupReady(Request $request, int $order, PickupLifecycle $pickups): RedirectResponse
    {
        self::requireInScope($order);
        try {
            $until = $pickups->ready($order, self::actor($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['pickup' => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('pickup.ready_done', 'الطلب جاهز للاستلام حتى :until. أُرسل بريد للعميل.', [
            'until' => PickupLifecycle::cairo($until) ?? $until,
        ]));
    }

    /** Pickup: the one extension, on the customer's request. */
    public function pickupExtend(Request $request, int $order, PickupLifecycle $pickups): RedirectResponse
    {
        self::requireInScope($order);
        try {
            $until = $pickups->extend($order, self::actor($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['pickup' => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('pickup.extend_done', 'تم تمديد الحجز حتى :until. أُرسل بريد للعميل.', [
            'until' => PickupLifecycle::cairo($until) ?? $until,
        ]));
    }

    /** Pickup: handed over against the code — the order becomes delivered. */
    public function pickupCollect(Request $request, int $order, PickupLifecycle $pickups): RedirectResponse
    {
        self::requireInScope($order);
        $data = Coerce::arr($request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{4}$/']], [
            'code.regex' => ManageText::t('pickup.code_format', 'كود الاستلام ٤ أرقام.'),
        ]));
        try {
            $pickups->collect($order, Coerce::str($data['code']), self::actor($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('pickup.collect_done', 'تم تسليم الطلب للعميل. حالته الآن: تم التوصيل.'));
    }

    /** Pickup: the printable slip the store keeps with the parcel. */
    public function pickupSlip(int $order): \Illuminate\Contracts\View\View
    {
        self::requireInScope($order);
        $row = DB::table('orders as o')->leftJoin('storefronts as s', 's.id', '=', 'o.storefront_id')
            ->where('o.id', $order)->first(['o.id', 'o.order_number', 'o.status', 'o.created_at', 'o.note', 's.name as storefront_name']);
        abort_if(! is_object($row), 404);
        $pickup = PickupLifecycle::row($order);
        abort_if($pickup === null, 404);
        $orderRow = Row::cast($row);
        $customer = OrderCustomer::of($order);
        $facts = PickupCheckout::facts($order);
        abort_if($facts === null, 404);
        $items = self::items($order);

        return view('manage.pickup-slip', [
            'number' => Row::str($orderRow, 'order_number'),
            'storefront' => Row::nstr($orderRow, 'storefront_name'),
            'placed' => CairoTime::show(Row::nstr($orderRow, 'created_at')),
            'note' => Row::nstr($orderRow, 'note'),
            'customer' => ['name' => $customer?->name, 'phone' => $customer?->phone],
            'pickup' => $facts,
            'status' => PickupLifecycle::label($facts['status']),
            'readyAt' => PickupLifecycle::cairo($facts['ready_at']),
            'collectBy' => PickupLifecycle::cairo($facts['expires_at']),
            'items' => array_map(fn (array $i): array => [
                'title' => Coerce::str($i['title'] ?? ''),
                'variant' => Coerce::nstr($i['variant'] ?? null),
                'quantity' => Coerce::int($i['quantity'] ?? 0),
                'total' => Coerce::str($i['total_price'] ?? '0'),
                'gift' => ($i['is_gift'] ?? false) === true,
                'giftFor' => Coerce::nstr($i['gift_for'] ?? null),
                'giftUnit' => Coerce::nstr($i['gift_unit'] ?? null),
            ], $items),
            'totals' => self::totals($orderRow, $items),
            'printed' => PickupLifecycle::cairo(now()->toDateTimeString()),
        ]);
    }

    /**
     * Cancel an order and return its stock. Admin only, by the route gate AND by this check.
     *
     * The stock return is `InventoryService::releaseOrder()` inside the domain service — there is
     * no direct column write anywhere on this path (D-21).
     */
    public function cancel(Request $request, int $order): RedirectResponse
    {
        self::requireInScope($order);

        $data = Coerce::arr($request->validate(['note' => ['nullable', 'string', 'max:255']]));

        try {
            $result = $this->fulfilment->cancel($order, self::actor($request), Coerce::nstr($data['note'] ?? null));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['cancel' => $e->getMessage()]);
        }

        /*
         * Somebody else cancelled it a moment ago (🔵). A STATUS, not an error: the order is
         * cancelled, which is what this operator wanted, and refusing them for a thing that
         * succeeded would send them back to look at a screen that already agrees with them.
         */
        if ($result['already_cancelled']) {
            return back()->with('status', ManageText::t('orders.already_cancelled', 'هذا الطلب ملغى بالفعل.'));
        }

        // `:count`, not `{$…}` interpolation: the number has to be able to move inside the sentence
        // when the sentence is English, and a placeholder is the only thing that lets it.
        return back()->with('status', $result['released']
            ? ManageText::t(
                'orders.cancelled_with_release',
                'تم إلغاء الطلب وإرجاع المخزون (:count حركة في السجل).',
                ['count' => $result['movements']],
            )
            : ManageText::t(
                'orders.cancelled_already_released',
                'تم إلغاء الطلب. المخزون كان قد أُرجع سابقًا، فلم تُسجَّل حركة جديدة.',
            ));
    }

    /** One watch came back: its free perfume goes back on the shelf, nothing else moves. Behind the cancel ability: it is stock. */
    public function returnGift(Request $request, int $order, int $item): RedirectResponse
    {
        self::requireInScope($order);
        if (! $this->fulfilment->returnGift($order, $item, self::actor($request))) {
            throw ValidationException::withMessages(['gift' => ManageText::t('orders.gift_return_nothing', 'لا شيء ليُعاد: العطر عاد إلى المخزون من قبل، أو الطلب ملغى.')]);
        }

        return back()->with('status', ManageText::t('orders.gift_returned', 'عاد العطر إلى المخزون. باقي الطلب كما هو.'));
    }

    /**
     * The settlement CSV (§3.9.6, developer decision 2026-09-11): one row per payment ATTEMPT, so
     * a failed attempt and its successful retry both appear.
     *
     * Exactly seven columns and nothing richer — no grouping, no totals, no per-provider sheet —
     * until whoever does the reconciliation asks. The earlier grouped-report proposal was a guess
     * about what finance opens in the morning and was withdrawn in favour of raw rows they can
     * pivot themselves.
     */
    public function settlement(Request $request): StreamedResponse
    {
        $from = Coerce::nstr($request->input('from'));
        $to = Coerce::nstr($request->input('to'));

        $query = DB::table('payment_statuses as ps')
            ->leftJoin('orders as o', 'o.id', '=', 'ps.order_id')
            ->select([
                'ps.created_at', 'o.order_number', 'ps.provider', 'ps.method',
                'ps.pay_transaction_id', 'ps.amount_cents', 'ps.success', 'ps.outcome',
            ])
            /*
             * One correlated sub-select, deliberately — and it is the exception AGENTS §2.24's rule
             * allows for: this query is `chunk()`ed for a streamed download, not a paginated screen,
             * so there is no page of ids to prepare extras for. It reads a tiny index range per row
             * and only for orders that HAVE reward lines.
             */
            ->selectRaw('(SELECT GROUP_CONCAT(DISTINCT oi.promotion_rule_id ORDER BY oi.promotion_rule_id) FROM order_items oi WHERE oi.order_id = o.id AND oi.is_reward = 1) AS reward_rules')
            /*
             * The MONEY half of the same question (M1r). `reward_rules` above names the promotions
             * that gave an ITEM away; these two name the one that took money OFF, and by how much.
             *
             * A LEFT JOIN rather than a third sub-select: `promotion_order_discounts` carries a
             * UNIQUE on `order_id`, so it cannot multiply the payment-attempt rows this query is
             * built from — which is exactly the reason the reward column had to be a sub-select.
             */
            ->leftJoin('promotion_order_discounts as pod', 'pod.order_id', '=', 'o.id')
            ->addSelect(['pod.amount as discount_amount', 'pod.promotion_rule_id as discount_rule'])
            /*
             * Delivery or pickup, and the store (click & collect, 2026-11-14). `order_pickups.order_id` is UNIQUE, so the
             * join cannot multiply the attempt rows, for the same reason as the discount's.
             */
            ->leftJoin('order_pickups as opk', 'opk.order_id', '=', 'o.id')
            ->addSelect(['o.fulfilment', 'opk.store_name_en as pickup_store_en', 'opk.store_name_ar as pickup_store_ar'])
            ->orderBy('ps.created_at')->orderBy('ps.id');

        if ($from !== null && $from !== '') {
            $query->where('ps.created_at', '>=', CairoTime::dayStart($from) ?? $from.' 00:00:00');
        }
        if ($to !== null && $to !== '') {
            $query->where('ps.created_at', '<=', CairoTime::dayEnd($to) ?? $to.' 23:59:59');
        }

        /*
         * ── The SAME scope the list applies (🟠-1, 2026-09-17) ────────────────────────────────
         *
         * This export carried no storefront scope at all. The route is gated on `manage-payments`,
         * but that ability can be granted SCOPED — and a scoped holder was downloading every
         * storefront's payment history: transaction ids, amounts and order numbers for a shop they
         * cannot open a single order of.
         *
         * The screen had `applyScope()` from the day the scope existed; the export is the same
         * question asked in a different verb and simply never got it. It is applied here through
         * the same helper rather than a second copy of the rule, because two copies of an
         * authorisation rule agree only by coincidence — which is the finding that produced
         * `Navigation`'s admin short-circuit fix as well.
         */
        self::applyScope($query);
        // a TEST order's attempts are not takings (30 Dec 2026); an attempt that names no order still shows
        TestOrders::exclude($query);

        $storefrontId = Coerce::nint($request->input('storefront_id'));
        if ($storefrontId !== null) {
            /*
             * …and a NAMED storefront outside the grant is a 404, not a silently empty file.
             *
             * `applyScope()` alone would already return nothing for such a request, but "no rows"
             * and "not yours" read identically to the caller, and a finance operator handed an
             * empty CSV concludes the day had no takings. 404 rather than 403 for the reason
             * §3.11.14 gives everywhere else: a 403 confirms the storefront exists.
             */
            $scope = self::storefrontScope();
            abort_if($scope !== null && ! in_array($storefrontId, $scope, true), 404);

            $query->where('o.storefront_id', $storefrontId);
        }

        /*
         * `rewards` since wave 4D (study §3.16.5): which promotion, if any, gave something away on
         * this order. Finance opens this file to reconcile takings, and a sale that carried a gift
         * is a different sale — without the column the only way to know is to join `order_items`
         * by hand, which nobody does.
         *
         * Empty for the overwhelming majority of rows, which is the honest shape: most orders
         * carry no promotion.
         */
        /*
         * ── The headings are TRANSLATED now (🟡-5, 2026-09-17) ────────────────────────────────
         *
         * They used to be the raw column keys — `order_number`, `transaction_id` — in every locale,
         * on the one file an Egyptian accountant opens every morning. Every other export in the
         * dashboard names its columns in the operator's language; this one shipped its database
         * identifiers and nobody noticed because the developers reading it could read them.
         *
         * The keys are unchanged, so nothing that reads the file by key moves. Only the first row
         * does — which is what a person reads.
         */
        $columns = [
            ['key' => 'date', 'label' => ManageText::t('common.date', 'التاريخ'), 'value' => null],
            ['key' => 'order_number', 'label' => ManageText::t('common.order_number', 'رقم الطلب'), 'value' => null],
            ['key' => 'provider', 'label' => ManageText::t('orders.payment_provider', 'مزوّد الدفع'), 'value' => null],
            ['key' => 'method', 'label' => ManageText::t('orders.payment_method', 'طريقة الدفع'), 'value' => null],
            ['key' => 'transaction_id', 'label' => ManageText::t('orders.transaction_id', 'رقم العملية'), 'value' => null],
            ['key' => 'amount', 'label' => ManageText::t('orders.amount', 'المبلغ'), 'value' => null],
            ['key' => 'status', 'label' => ManageText::t('common.status', 'الحالة'), 'value' => null],
            ['key' => 'rewards', 'label' => ManageText::t('orders.settlement_rewards', 'عروض الهدايا'), 'value' => null],
            /*
             * `discount` is the column finance needs most of the three. The `amount` above is what
             * the PROVIDER took; when a promotion reduced the order, that figure is already the
             * discounted one — so without this column a reconciled day's takings look simply lower
             * than the catalogue says, with no line explaining it.
             */
            ['key' => 'discount', 'label' => ManageText::t('orders.discount', 'الخصم'), 'value' => null],
            ['key' => 'discount_rule', 'label' => ManageText::t('orders.settlement_discount_rule', 'رقم عرض الخصم'), 'value' => null],
            // click & collect (2026-11-14): appended, never inserted — a spreadsheet built on this file reads by position
            ['key' => 'fulfilment', 'label' => ManageText::t('pickup.fulfilment', 'الاستلام'), 'value' => null],
            ['key' => 'pickup_store', 'label' => ManageText::t('pickup.settlement_store', 'فرع الاستلام'), 'value' => null],
        ];
        $english = app()->getLocale() === 'en';
        $delivery = ManageText::t('pickup.delivery', 'توصيل');
        $pickupWord = ManageText::t('pickup.pickup', 'استلام من الفرع');

        /*
         * Chunked through a generator: a settlement export must not hold a year of attempts in
         * memory, and `TableExport` writes what it yields a row at a time.
         *
         * @return iterable<int, array<string, mixed>>
         */
        $rows = (function () use ($query, $english, $delivery, $pickupWord): iterable {
            foreach ($query->orderBy('ps.id')->cursor() as $raw) {
                $row = Row::cast($raw);
                $minor = Row::nint($row, 'amount_cents');

                yield [
                    'date' => CairoTime::show(Row::nstr($row, 'created_at')),
                    'order_number' => Row::nstr($row, 'order_number') ?? '',
                    'provider' => Row::nstr($row, 'provider') ?? '',
                    'method' => Row::nstr($row, 'method') ?? '',
                    'transaction_id' => Row::nstr($row, 'pay_transaction_id') ?? '',
                    'amount' => $minor === null ? '' : number_format($minor / 100, 2, '.', ''),
                    /*
                     * The real outcome, not `success`/`failed` (🟡-4). Paymob sends a refund as
                     * `success=true` with `is_refunded=true`, so this column used to call a refund
                     * a sale — and a finance sheet that adds a refund to the day's takings is a
                     * reconciliation error found months after the fact. Rows written before the
                     * `outcome` column existed fall back to what they DO claim rather than to an
                     * invented distinction.
                     */
                    'status' => CallbackPolicy::outcomeOf(Row::nstr($row, 'outcome'), Row::nstr($row, 'success')),
                    // The promotion(s) this order's reward lines were granted by, or ''.
                    'rewards' => Row::nstr($row, 'reward_rules') ?? '',
                    // What a money reward took off this order, and which rule took it. Empty for
                    // every order that carried no discount, which is nearly all of them.
                    'discount' => Row::nmoney($row, 'discount_amount') ?? '',
                    'discount_rule' => ($ruleId = Row::nint($row, 'discount_rule')) === null ? '' : (string) $ruleId,
                    'fulfilment' => Row::nstr($row, 'fulfilment') === 'pickup' ? $pickupWord : $delivery,
                    'pickup_store' => Row::nstr($row, $english ? 'pickup_store_en' : 'pickup_store_ar') ?? '',
                ];
            }
        })();

        /*
         * Through the SHARED writer since wave 4D. It was already streamed and already carried the
         * BOM; what it gained is the row count in the filename and — the one that matters here —
         * the leading-character defusing. An order number or a provider reference beginning `=` or
         * `-` is a cell Excel EXECUTES, and this is the file finance opens every morning.
         */
        return TableExport::respond('settlement', $query->count(), $columns, $rows);
    }

    /**
     * The payment columns of the orders file, in the screen's words (30 Dec 2026). `payment_method` holds "paymob" for every
     * online payment whoever takes it, so the file says "Online payment"; an unpaid order names the provider whose page
     * was opened, with "not paid" beside it. A paid order keeps its real provider and method, as before.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function exportWords(array $row): array
    {
        if (($row['payment_method'] ?? null) !== 'paymob') {
            return $row;
        }
        $row['payment_method'] = ManageText::t('payments.method_online', 'دفع إلكتروني');
        $started = Coerce::nstr($row['started_provider'] ?? null);
        if (Coerce::nstr($row['paid_via_provider'] ?? null) === null && $started !== null) {
            $row['paid_via_provider'] = $started.' ('.ManageText::t('orders.not_paid', 'لم يُدفع').')';
            $row['paid_via_method'] = Coerce::nstr($row['started_method'] ?? null);
        }

        return $row;
    }

    // ── reads ────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, string|null>  $filters */
    /**
     * The storefront ids the acting grant may see, or NULL for an unscoped grant (see anything).
     *
     * An unscoped administrator's behaviour is unchanged: this returns NULL and no clause is added.
     *
     * @return list<int>|null
     */
    private static function storefrontScope(): ?array
    {
        $user = request()->user();
        if ($user === null) {
            return [];
        }

        $scope = app(Roles::class)->storefrontScope($user);

        /*
         * `storefrontScope()` answers NULL for "every storefront" (an unscoped grant) and a LIST
         * for a scoped one. An empty list means grants that name no storefront at all — which is
         * "see nothing", not "see everything". Mapping `[]` to unscoped, as the first version of
         * this helper did, inverts the control: the account with the least access would get the
         * most. The route's gate already refuses such an account, so this is a belt behind a brace,
         * and it is the belt that has to be the right way round.
         */
        if ($scope === null) {
            return null;
        }

        $out = [];
        foreach ($scope as $id) {
            $out[] = Coerce::int($id);
        }

        return $out;
    }

    /**
     * 404 unless this order is inside the acting grant's storefronts.
     *
     * Used by every path that names an order id — the detail, both fulfilment verbs and the finding
     * resolver — because the scope has to hold wherever the id can be typed, not only where the
     * list happens to render it.
     *
     * A 404 and never a 403: an order number is guessable, and a 403 would confirm the guess
     * (§3.11.14). An order that does not exist and an order that is not yours answer identically.
     */
    private static function requireInScope(int $orderId): void
    {
        $scope = self::storefrontScope();
        if ($scope === null) {
            return;             // unscoped grant: unchanged behaviour
        }

        $storefrontId = DB::table('orders')->where('id', $orderId)->value('storefront_id');
        $storefrontId = is_numeric($storefrontId) ? (int) $storefrontId : null;

        abort_if($storefrontId === null || ! in_array($storefrontId, $scope, true), 404);
    }

    /** Narrow a query to the acting grant's storefronts, if it has any. */
    private static function applyScope(Builder $query): void
    {
        $scope = self::storefrontScope();
        if ($scope === null) {
            return;
        }

        /*
         * A scoped grant sees its own storefronts. `orders.storefront_id` has been written since
         * 2026-09-13 and the pre-column rows were backfilled to the primary storefront, so there is
         * no NULL to make an exception for — and deliberately none is made: a NULL row appearing
         * later would be invisible to a scoped operator rather than silently visible to everyone.
         */
        // `[0]` for an empty scope: no order carries storefront 0, so the query returns nothing —
        // which is what "grants that name no storefront" must mean.
        $query->whereIn('o.storefront_id', $scope === [] ? [0] : $scope);
    }

    /** @param  array<string, string|null>  $filters */
    private static function applyFilters(Builder $query, array $filters, Request $request): void
    {
        $storefrontId = Coerce::nint($filters['storefront_id'] ?? null);
        if ($storefrontId !== null) {
            $query->where('o.storefront_id', $storefrontId);
        }

        $status = Coerce::nstr($filters['status'] ?? null);
        if ($status !== null && in_array($status, OrderFulfilment::STATUSES, true)) {
            $query->where('o.status', $status);
        }

        $fulfilment = Coerce::nstr($filters['fulfilment'] ?? null);
        if ($fulfilment !== null) {
            $query->where('o.fulfilment', $fulfilment);
        }
        $pickupStore = Coerce::nint($filters['pickup_store'] ?? null);
        if ($pickupStore !== null) {
            $query->where('p.store_id', $pickupStore);
        }
        self::applyPickupState($query, Coerce::nstr($filters['pickup_state'] ?? null));

        $from = Coerce::nstr($filters['from'] ?? null);
        if ($from !== null && $from !== '') {
            $query->where('o.created_at', '>=', CairoTime::dayStart($from) ?? $from.' 00:00:00');
        }
        $to = Coerce::nstr($filters['to'] ?? null);
        if ($to !== null && $to !== '') {
            $query->where('o.created_at', '<=', CairoTime::dayEnd($to) ?? $to.' 23:59:59');
        }

        $provider = Coerce::nstr($filters['provider'] ?? null);
        if ($provider !== null && $provider !== '') {
            // An order is matched by who TOOK the money, and also by an attempt that named the
            // provider — a failed card attempt is exactly what someone filtering by provider is
            // looking for, and it never reaches `orders.paid_via_provider`.
            $query->where(function (Builder $outer) use ($provider): void {
                $outer->where('o.paid_via_provider', $provider)
                    // …and by whose page was opened, for an order nobody has paid yet (30 Dec 2026)
                    ->orWhere('o.payment_started_provider', $provider)
                    ->orWhereExists(function (Builder $sub) use ($provider): void {
                        $sub->from('payment_statuses as psf')
                            ->whereColumn('psf.order_id', 'o.id')
                            ->where('psf.provider', $provider)
                            ->selectRaw('1');
                    });
            });
        }

        $method = Coerce::nstr($filters['method'] ?? null);
        if ($method !== null && $method !== '') {
            $query->where(function (Builder $outer) use ($method): void {
                $outer->where('o.paid_via_method', $method)->orWhere('o.payment_method', $method)->orWhere('o.payment_started_method', $method);
            });
        }

        $term = trim(Coerce::str($request->input('q')));
        if ($term !== '') {
            // Order number or phone — the two things a customer says on the telephone. Every phone
            // OrderCustomer can answer with, not only the guest's: a registered buyer's number is
            // on the order's address or on their account.
            $query->where(function (Builder $outer) use ($term): void {
                $like = '%'.$term.'%';
                $outer->where('o.order_number', 'like', $term.'%')
                    ->orWhere('o.guest_phone', 'like', $like)
                    ->orWhereExists(fn (Builder $a) => $a->selectRaw('1')->from('addresses as sa')
                        ->whereColumn('sa.id', 'o.address_id')
                        ->where(fn (Builder $p) => $p->where('sa.phone_number_one', 'like', $like)->orWhere('sa.phone_number_two', 'like', $like)))
                    ->orWhereExists(fn (Builder $u) => $u->selectRaw('1')->from('users as su')
                        ->whereColumn('su.id', 'o.user_id')->where('su.phone_number', 'like', $like))
                    // M1x (2026-10-30): …and the customer's NAME and E-MAIL — a guest's on the order, a registered buyer's
                    // on the account — the other two things a team member is given to find an order with
                    ->orWhere('o.guest_name', 'like', $like)
                    ->orWhere('o.guest_email', 'like', $like)
                    ->orWhereExists(fn (Builder $u) => $u->selectRaw('1')->from('users as sn')
                        ->whereColumn('sn.id', 'o.user_id')
                        ->where(fn (Builder $n) => $n->where('sn.email', 'like', $like)
                            ->orWhereRaw("CONCAT(sn.first_name, ' ', sn.last_name) LIKE ?", [$like])));
            });
        }
    }

    /**
     * Per-page extras, read once for the page's ids (AGENTS §2.24).
     *
     * @param  list<object>  $rows
     * @return array{items: array<int, int>, attempts: array<int, array<string, mixed>>, customers: array<int, OrderCustomer>, addons: array<int, list<string>>}
     */
    private static function pageExtras(array $rows): array
    {
        $ids = [];
        foreach ($rows as $raw) {
            $ids[] = Row::int(Row::cast($raw), 'id');
        }
        if ($ids === []) {
            return ['items' => [], 'attempts' => [], 'customers' => [], 'addons' => []];
        }

        $items = [];
        foreach (
            // `line_count`, not `lines`: LINES is a reserved word in MariaDB and the unquoted
            // alias made this whole list answer a 1064 the moment a page held an order with
            // items. Caught by `Wave4CAuthorizationTest`, which opens the list against the real
            // database rather than an empty one.
            DB::table('order_items')->whereIn('order_id', $ids)
                ->groupBy('order_id')->get(['order_id', DB::raw('COUNT(*) as line_count')]) as $raw
        ) {
            $row = Row::cast($raw);
            $items[Row::int($row, 'order_id')] = Row::int($row, 'line_count');
        }

        // The LAST attempt per order: one ordered read, first row per order wins.
        $attempts = [];
        foreach (
            DB::table('payment_statuses')->whereIn('order_id', $ids)
                ->orderBy('order_id')->orderByDesc('id')
                ->get(['order_id', 'provider', 'method', 'success', 'outcome', 'detail']) as $raw
        ) {
            $row = Row::cast($raw);
            $orderId = Row::int($row, 'order_id');
            if (! array_key_exists($orderId, $attempts)) {
                $attempts[$orderId] = [
                    'provider' => Row::nstr($row, 'provider'),
                    'method' => Row::nstr($row, 'method'),
                    'success' => Row::nstr($row, 'success') === 'true',
                    // a payment that could not be STARTED (2026-12-04), and what the provider answered
                    'start_failed' => Row::nstr($row, 'outcome') === StartFailure::OUTCOME,
                    'detail' => Row::nstr($row, 'detail'),
                ];
            }
        }

        // Who each order's customer is, from the ONE definition (OrderCustomer) — for a guest and
        // for a registered buyer alike, in one query for the page.
        // Each order's cart add-ons, named in the operator's language (one query for the page).
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $addons = [];
        foreach (CartAddons::forOrders($ids) as $orderId => $lines) {
            $addons[$orderId] = array_map(fn (array $line): string => $line['name'][$locale], $lines);
        }

        return ['items' => $items, 'attempts' => $attempts, 'customers' => OrderCustomer::forOrders($ids), 'addons' => $addons];
    }

    /**
     * The lines, with the VARIANT named — a size/colour the warehouse has to pick.
     *
     * @return list<array<string, mixed>>
     */
    private static function items(int $orderId): array
    {
        $out = [];
        $hexes = [];
        $gifts = CartGift::linkOf($orderId);
        foreach (
            DB::table('order_items as oi')
                ->leftJoin('catalog_products as p', 'p.id', '=', 'oi.product_id')
                ->leftJoin('catalog_product_translations as pt', function (JoinClause $join): void {
                    $join->on('pt.product_id', '=', 'oi.product_id')->where('pt.locale', '=', 'ar');
                })
                // The English name too (2026-10-05): this query joined the Arabic translation
                // alone, so an order opened in English listed its lines in Arabic.
                ->leftJoin('catalog_product_translations as pte', function (JoinClause $join): void {
                    $join->on('pte.product_id', '=', 'oi.product_id')->where('pte.locale', '=', 'en');
                })
                ->leftJoin('catalog_product_variants as v', 'v.id', '=', 'oi.variant_id')
                ->where('oi.order_id', $orderId)
                ->orderBy('oi.id')
                ->get([
                    'oi.id', 'oi.product_id', 'oi.variant_id', 'oi.offer_id', 'oi.quantity',
                    'oi.piece_price', 'oi.total_price', 'oi.type_stock', 'oi.color_band', 'oi.color_dial', 'oi.is_reward',
                    'p.wa_code', 'pt.title as title_ar', 'pte.title as title_en',
                    'v.label as variant_label', 'v.sku as variant_sku',
                ]) as $raw
        ) {
            $row = Row::cast($raw);
            $out[] = [
                'id' => Row::int($row, 'id'),
                'product_id' => Row::nint($row, 'product_id'),
                'wa_code' => Row::nstr($row, 'wa_code'),
                /*
                 * The product's CURRENT name, in the reader's language.
                 *
                 * An order line is a historical record, but the product's NAME is not part of what
                 * it records — the line stores the price, the quantity and the codes, which are the
                 * things that must not drift. The name is looked up so it reads for whoever is
                 * looking, and it falls back to the internal code when the product is gone, which
                 * is what an operator would search for anyway.
                 */
                'title' => LocalisedName::pick(
                    Row::nstr($row, 'title_ar'),
                    Row::nstr($row, 'title_en'),
                    Row::nstr($row, 'wa_code') ?? '',
                ),
                'variant_id' => Row::nint($row, 'variant_id'),
                'variant' => Row::nstr($row, 'variant_label'),
                'variant_sku' => Row::nstr($row, 'variant_sku'),
                'offer_id' => Row::nint($row, 'offer_id'),
                'quantity' => Row::int($row, 'quantity'),
                'piece_price' => Row::str($row, 'piece_price'),
                'total_price' => Row::str($row, 'total_price'),
                /*
                 * The CANONICAL bucket key, not the legacy column's casing (D-10, 2026-09-19).
                 *
                 * `order_items.type_stock` holds `Express` / `Market` with a capital, while the
                 * whole rest of the system — the stock screen, the ledger, the home tiles — speaks
                 * `express` / `market`. The client's label map is keyed lowercase, so a capitalised
                 * value fell straight through it and the order line printed the raw `Market` beside
                 * a stock screen calling the same shelf «ماركت». Mapped through the one function
                 * that owns this translation, which is the same one the checkout used.
                 */
                'bucket' => Row::nstr($row, 'type_stock') === null
                    ? null
                    : InventoryService::bucketForTypeStock(Row::nstr($row, 'type_stock')),
                'color_band' => self::colour(Row::nstr($row, 'color_band')),
                'color_dial' => self::colour(Row::nstr($row, 'color_dial')),
                // a free item (a promotion's, or the gift offer's perfume), and for the latter the watch it belongs to
                'is_gift' => Row::bool($row, 'is_reward'),
                'gift_for' => null,
                'gift_unit' => null,         // "2 of 3", when the watch line holds several
                'gift_returned_at' => null,
                'gift_returnable' => false,
            ];

            foreach (['color_band', 'color_dial'] as $slot) {
                foreach (self::colour(Row::nstr($row, $slot)) ?? [] as $part) {
                    $hexes[] = $part['hex'];
                }
            }
        }

        if ($gifts !== []) {
            $watches = array_column($out, null, 'id');
            $beside = [];
            foreach ($out as $line) {
                $gift = $gifts[$line['id']] ?? null;
                $watch = $gift === null ? null : ($watches[$gift['watch'] ?? 0] ?? null);
                if ($gift === null || $watch === null) {
                    continue;
                }
                $beside[$watch['id']][$gift['unit']] = [
                    'gift_for' => $watch['title'],
                    'gift_unit' => $watch['quantity'] > 1 ? $gift['unit'].' / '.$watch['quantity'] : null,
                    'gift_returned_at' => CairoTime::show($gift['returned_at']),
                    'gift_returnable' => $gift['returned_at'] === null,
                ] + $line;
            }
            // each gift stands under its own watch, on the screen and on the slip (30 Dec 2026)
            $placed = array_column(array_merge(...array_values($beside)), 'id');
            $ordered = [];
            foreach ($out as $line) {
                if (! in_array($line['id'], $placed, true)) {
                    $own = $beside[$line['id']] ?? [];
                    ksort($own);
                    $ordered = [...$ordered, $line, ...array_values($own)];
                }
            }
            $out = $ordered;
        }

        /*
         * ── The hex becomes a NAME (item 12, 2026-09-18) ─────────────────────────────────────
         *
         * `order_items.color_band` and `color_dial` store what the legacy cart stored: `#1F3A5F`.
         * The screen printed it, so a team member packing the order read "#1F3A5F / #1F3A5F" where
         * they needed to read "أزرق". Nobody picks a watch off a shelf by its hex code.
         *
         * Resolved in ONE grouped query after the lines are built, not per line — an order of six
         * watches would otherwise ask the colour table twelve times for four distinct answers.
         *
         * The hex is KEPT alongside the name, because it is what draws the swatch and it is what
         * the row actually stores. A colour the catalogue has never heard of keeps its hex and gets
         * no name: see {@see ProductPeek::colourNames()} for why that is not a near-match.
         */
        $names = ProductPeek::colourNames($hexes);
        foreach ($out as $index => $item) {
            foreach (['color_band', 'color_dial'] as $slot) {
                foreach (Coerce::arr($item[$slot] ?? null) as $part => $colour) {
                    $hex = Coerce::nstr(Coerce::arr($colour)['hex'] ?? null);
                    if ($hex !== null) {
                        $out[$index][$slot][$part]['name'] = $names[strtoupper($hex)] ?? null;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * A line's stored colour as a LIST of `{hex, name}` — or null when the line carries none.
     *
     * A list because a line's colour is the product's FINISH, and a two-tone finish is stored as
     * its hexes joined by '/' ("#C0C0C0/#1F3A5F", 2026-09-27); a legacy line's single hex is a
     * list of one. The names are filled in by the caller once every hex on the order has been
     * resolved together.
     *
     * @return list<array{hex: string, name: array{ar: string, en: string}|null}>|null
     */
    private static function colour(?string $stored): ?array
    {
        $out = [];
        foreach (explode('/', $stored ?? '') as $hex) {
            $hex = trim($hex);
            if ($hex !== '') {
                $out[] = ['hex' => $hex, 'name' => null];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Open findings with one of these outcomes, newest first, inside the acting grant's storefronts.
     *
     * "Open + success" is the whole definition: the provider says the money arrived, and the order
     * is cancelled, finished, of another amount, or back beside a newer order of the same shopper.
     * Twenty is a ceiling for the notice, not a page: more than a handful open at once is itself
     * the news, and the notice says how many there are.
     *
     * `refunded` / `voided` (30 Dec 2026) are asked for apart: there the money went the other way.
     *
     * @param  list<string>  $outcomes
     * @return array{count: int, rows: list<array{finding_id: int, order_id: int, order_number: string, kind: string, is_test: bool, refused: string|null, amount: string|null, status: string, created_at: string|null, url: string}>}
     */
    private static function moneyAlerts(array $outcomes): array
    {
        $base = fn (): Builder => tap(
            DB::table('payment_reconciliation_findings as f')
                ->join('orders as o', 'o.id', '=', 'f.order_id')
                ->whereNull('f.resolved_at')
                ->whereIn('f.outcome', $outcomes),
            fn (Builder $query) => self::applyScope($query),
        );

        $rows = [];
        foreach (
            $base()->orderByDesc('f.id')->limit(20)
                ->get(['f.id', 'f.order_id', 'f.kind', 'f.amount_cents', 'f.detail', 'f.created_at', 'o.order_number', 'o.status', 'o.'.TestOrders::COLUMN]) as $raw
        ) {
            $row = Row::cast($raw);
            $minor = Row::nint($row, 'amount_cents');
            $detail = json_decode(Row::nstr($row, 'detail') ?? '', true);
            $orderId = Row::int($row, 'order_id');
            $rows[] = [
                'finding_id' => Row::int($row, 'id'),
                'order_id' => $orderId,
                'order_number' => Row::nstr($row, 'order_number') ?? ('#'.$orderId),
                'kind' => Row::str($row, 'kind'),
                'is_test' => Row::nint($row, TestOrders::COLUMN) !== null,
                'refused' => is_array($detail) && is_string($detail['refused'] ?? null) ? $detail['refused'] : null,
                'amount' => $minor === null ? null : number_format($minor / 100, 2, '.', ''),
                'status' => OrderFulfilment::label(Row::str($row, 'status')),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
                'url' => '/manage/orders/'.$orderId,
            ];
        }

        return ['count' => $base()->count(), 'rows' => $rows];
    }

    /**
     * Every payment finding for this order, open ones first.
     *
     * @return list<array<string, mixed>>
     */
    private static function findings(int $orderId): array
    {
        $out = [];
        foreach (
            DB::table('payment_reconciliation_findings as f')
                ->leftJoin('users as u', 'u.id', '=', 'f.resolved_by')
                ->where('f.order_id', $orderId)
                ->orderByRaw('f.resolved_at IS NOT NULL')
                ->orderByDesc('f.id')
                ->get([
                    'f.id', 'f.kind', 'f.outcome', 'f.order_status', 'f.amount_cents', 'f.detail',
                    'f.created_at', 'f.resolved_at', 'f.note', 'u.email as resolved_by_email',
                ]) as $raw
        ) {
            $row = Row::cast($raw);
            $minor = Row::nint($row, 'amount_cents');
            $detail = json_decode(Row::nstr($row, 'detail') ?? '', true);
            $detail = is_array($detail) ? $detail : [];
            $newer = [];
            foreach (is_array($detail['newer_orders'] ?? null) ? $detail['newer_orders'] : [] as $other) {
                if (is_scalar($other)) {
                    $newer[] = (string) $other;
                }
            }
            $out[] = [
                'id' => Row::int($row, 'id'),
                'kind' => Row::str($row, 'kind'),
                'outcome' => Row::nstr($row, 'outcome'),
                // What the screen needs to say the right sentence (2026-11-05): why the order could
                // not be brought back, the provider's transaction, and the shopper's newer orders.
                'refused' => is_string($detail['refused'] ?? null) ? $detail['refused'] : null,
                'transaction' => is_scalar($detail['transaction'] ?? null) ? (string) $detail['transaction'] : null,
                'newer_orders' => $newer,
                'order_status' => Row::nstr($row, 'order_status'),
                'amount' => $minor === null ? null : number_format($minor / 100, 2, '.', ''),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
                'resolved_at' => CairoTime::show(Row::nstr($row, 'resolved_at')),
                'resolved_by' => Row::nstr($row, 'resolved_by_email'),
                'note' => Row::nstr($row, 'note'),
            ];
        }

        return $out;
    }

    /**
     * What the order's total is MADE OF (D-22, 2026-09-19).
     *
     * ── The problem ─────────────────────────────────────────────────────────────────────────
     *
     * Order 000009 showed `الإجمالي 4300.00` against a single line of `4200.00 × 1`; order 000008
     * showed 1099.00 against 999.00. The difference is the Cairo delivery price and nothing on the
     * screen said so — somebody checking an invoice saw a total that contradicted the only line on
     * the page, with no account of the gap.
     *
     * ── Why this is DERIVED and says so ─────────────────────────────────────────────────────
     *
     * `orders` carries one money column: `total_price_for_order`. There is no subtotal, no
     * shipping and no discount column — measured on the live schema, not assumed. So the block
     * cannot report a stored breakdown, because there is not one. What it can do honestly is:
     *
     *   • add the lines up,
     *   • look up what delivery to this order's city costs TODAY,
     *   • and show whatever is left over as exactly that — unexplained — rather than silently
     *     labelling it "shipping" and being wrong the day a discount or a price change is the
     *     real cause.
     *
     * The shipping price is today's, not the one charged at checkout: nothing stored it. The
     * screen says that too, in `shipping_is_current`, rather than presenting a current number as
     * a historical fact.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private static function totals(\stdClass $orderRow, array $items): array
    {
        /*
         * One definition, shared with both order e-mails (OrderTotals, 2026-09-26). This used to be
         * its own arithmetic — lines, today's city price, and a remainder — while the e-mail did
         * something else, and the two could disagree about what one order cost.
         *
         * `shipping` stays what the order SHOULD have cost to deliver (the city's price today, or 0
         * under free shipping) and `unexplained` whatever the charged delivery differs from it by:
         * so items − promotion + shipping + unexplained = total, on every order.
         */
        $totals = OrderTotals::of(Row::int(Row::cast($orderRow), 'id'));
        if ($totals === null) {
            return ['items' => '0.00', 'shipping' => null, 'total' => '0.00', 'unexplained' => '0.00',
                'shipping_is_current' => false, 'promotion' => '0.00', 'free_shipping' => false, 'addons' => [], 'addons_total' => '0.00'];
        }

        $money = fn (float $v): string => number_format($v, 2, '.', '');

        return [
            'items' => $money($totals->paid()),
            'shipping' => $totals->expectedShipping === null ? null : $money($totals->expectedShipping),
            'total' => $money($totals->total),
            // What the lines, the promotion and the expected delivery price still do not account
            // for. Zero on a healthy order; a number here means a manual adjustment or a price that
            // moved since — and both are worth seeing rather than hiding.
            'unexplained' => $money($totals->unexplained()),
            'shipping_is_current' => $totals->expectedShipping !== null && ! $totals->freeShipping,
            'promotion' => $money($totals->promotion),
            'free_shipping' => $totals->freeShipping,
            // the order's cart add-ons as charged (2026-11-29): each its own line, both names (the screen highlights
            // them at the top of the order and lists them under delivery; the pickup slip lists them too)
            'addons' => array_map(fn (array $a): array => ['name_ar' => $a['name']['ar'], 'name_en' => $a['name']['en'], 'price' => $money($a['price'])], $totals->addons),
            'addons_total' => $money($totals->addonsTotal),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function address(?int $addressId): ?array
    {
        if ($addressId === null) {
            return null;
        }
        // The city NAME lives in `shipping_city_translations`, not on the city row — measured,
        // not assumed: `shipping_cities` carries an id and a cost and nothing else.
        $row = DB::table('addresses as a')
            ->leftJoin('shipping_city_translations as ct', function (JoinClause $join): void {
                $join->on('ct.shipping_city_id', '=', 'a.shipping_city_id')->where('ct.locale', '=', 'ar');
            })
            /*
             * The English name of the city too (2026-10-05).
             *
             * This query joined the Arabic translation alone, so an order opened in English showed
             * its delivery city as «القاهرة». Both locales exist for all 27 cities — checked,
             * not assumed — so there was nothing to add to the data, only a join to write.
             */
            ->leftJoin('shipping_city_translations as cte', function (JoinClause $join): void {
                $join->on('cte.shipping_city_id', '=', 'a.shipping_city_id')->where('cte.locale', '=', 'en');
            })
            ->where('a.id', $addressId)
            ->first([
                'a.id', 'a.address_line', 'a.phone_number_one', 'a.phone_number_two',
                'a.shipping_city_id', 'ct.city_name', 'cte.city_name as city_name_en',
            ]);

        if (! is_object($row)) {
            return null;
        }
        $address = Row::cast($row);

        return [
            'id' => Row::int($address, 'id'),
            'line' => Row::nstr($address, 'address_line'),
            'phone' => Row::nstr($address, 'phone_number_one'),
            'phone_alt' => Row::nstr($address, 'phone_number_two'),
            'city' => LocalisedName::pick(
                Row::nstr($address, 'city_name'),
                Row::nstr($address, 'city_name_en'),
            ) ?: null,
        ];
    }

    /**
     * Every payment ATTEMPT, newest first — provider, method, transaction id and amount, so a
     * human can find the row in that merchant's portal (§3.9.6).
     *
     * @return list<array<string, mixed>>
     */
    private static function attempts(int $orderId): array
    {
        $out = [];
        // What the order costs, to show what a provider took OVER it (its own fee, 2026-12-03).
        $total = DB::table('orders')->where('id', $orderId)->value('total_price_for_order');
        $totalMinor = is_numeric($total) ? (int) round((float) $total * 100) : null;
        // the attempts whose money came in BESIDE the payment that pays the order (30 Dec 2026): marked even once resolved
        $extra = array_flip(array_map(Coerce::int(...), DB::table('payment_reconciliation_findings')->where('order_id', $orderId)
            ->whereIn('kind', [CallbackPolicy::KIND_SECOND_PAYMENT, CallbackPolicy::KIND_NOT_APPLIED])->where('outcome', CallbackPolicy::OUTCOME_SUCCESS)
            ->whereNotNull('payment_status_id')->pluck('payment_status_id')->all()));
        foreach (
            DB::table('payment_statuses as ps')
                ->leftJoin('storefront_payment_methods as m', 'm.id', '=', 'ps.storefront_payment_method_id')
                ->where('ps.order_id', $orderId)
                ->orderByDesc('ps.id')
                ->get([
                    'ps.id', 'ps.provider', 'ps.method', 'ps.pay_transaction_id', 'ps.pay_order_id',
                    'ps.amount_cents', 'ps.success', 'ps.outcome', 'ps.detail', 'ps.created_at', 'm.integration_id',
                ]) as $raw
        ) {
            $row = Row::cast($raw);
            $minor = Row::nint($row, 'amount_cents');
            $out[] = [
                'id' => Row::int($row, 'id'),
                'provider' => Row::nstr($row, 'provider'),
                'method' => Row::nstr($row, 'method'),
                'transaction_id' => Row::nstr($row, 'pay_transaction_id'),
                'provider_order_id' => Row::nstr($row, 'pay_order_id'),
                'amount' => $minor === null ? null : number_format($minor / 100, 2, '.', ''),
                'success' => Row::nstr($row, 'success') === 'true',
                // a payment that could not be STARTED (2026-12-04), and what the provider answered
                'start_failed' => Row::nstr($row, 'outcome') === StartFailure::OUTCOME,
                'detail' => Row::nstr($row, 'detail'),
                // the provider's own fee on a paid attempt: charged minus the order's total, or null
                'over_total' => Row::nstr($row, 'success') === 'true' && $minor !== null && $totalMinor !== null && $minor > $totalMinor
                    ? number_format(($minor - $totalMinor) / 100, 2, '.', '')
                    : null,
                'extra' => isset($extra[Row::int($row, 'id')]),
                // NOT a credential: Paymob puts the integration id in the signed payload, and it is
                // what the admin needs to match a row in the portal.
                'integration_id' => Row::nstr($row, 'integration_id'),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
            ];
        }

        return $out;
    }

    /** @return list<array{units: int, name: string, product_id: int, wa_code: string}> */
    private static function cameBack(int $orderId): array
    {
        $out = [];
        foreach (
            DB::table('inventory_movements as im')
                ->join('catalog_product_variants as v', 'v.id', '=', 'im.variant_id')
                ->join('catalog_products as p', 'p.id', '=', 'im.product_id')
                ->where('im.reference_type', 'orders')->where('im.reference_id', $orderId)
                ->whereNotNull('v.retired_at')->whereColumn('im.created_at', '>', 'v.retired_at')
                ->groupBy('v.id', 'v.label', 'p.id', 'p.wa_code')->havingRaw('SUM(im.quantity_delta) > 0')->orderBy('v.id')
                ->get(['v.label', 'p.id', 'p.wa_code', DB::raw('SUM(im.quantity_delta) AS units')]) as $raw
        ) {
            $row = Row::cast($raw);
            $out[] = ['units' => (int) (Row::nfloat($row, 'units') ?? 0.0), 'name' => Row::str($row, 'label'), 'product_id' => Row::int($row, 'id'), 'wa_code' => Row::str($row, 'wa_code')];
        }

        return $out;
    }

    /**
     * The ledger rows this order caused. Read-only, always: nobody edits the ledger (wave 3).
     *
     * @return list<array<string, mixed>>
     */
    private static function movements(int $orderId): array
    {
        $out = [];
        foreach (
            DB::table('inventory_movements as im')
                ->leftJoin('catalog_products as p', 'p.id', '=', 'im.product_id')
                ->leftJoin('catalog_product_variants as v', 'v.id', '=', 'im.variant_id')
                // `orders`, plural: that is the string `Reference::order()`/`orderLine()` write
                // (wave 3). The singular guess matched nothing, so this panel rendered an empty
                // table for an order whose stock HAD moved — the exact opposite of the proof it
                // exists to give.
                ->where('im.reference_type', 'orders')->where('im.reference_id', $orderId)
                ->orderBy('im.id')
                ->get([
                    'im.id', 'im.product_id', 'im.variant_id', 'im.bucket', 'im.quantity_delta',
                    'im.quantity_after', 'im.reason', 'im.actor_type', 'im.actor_id', 'im.note',
                    'im.created_at', 'p.wa_code', 'v.label as variant_label',
                ]) as $raw
        ) {
            $row = Row::cast($raw);
            $out[] = [
                'id' => Row::int($row, 'id'),
                'product_id' => Row::nint($row, 'product_id'),
                'wa_code' => Row::nstr($row, 'wa_code'),
                'variant' => Row::nstr($row, 'variant_label'),
                'bucket' => Row::str($row, 'bucket'),
                'delta' => Row::int($row, 'quantity_delta'),
                'after' => Row::int($row, 'quantity_after'),
                'reason' => Row::str($row, 'reason'),
                'actor' => Row::nstr($row, 'actor_type'),
                'note' => Row::nstr($row, 'note'),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
            ];
        }

        return $out;
    }

    /** @return list<array{value: string, label: string}> */
    private static function storefrontOptions(): array
    {
        $query = DB::table('storefronts')->orderBy('id');

        /*
         * A scoped grant is not offered a storefront it cannot see. The QUERY already refuses those
         * rows (`applyScope()`), so offering the option was only ever a filter that returned an
         * empty list — a control that looks broken rather than absent. It also leaked one fact a
         * scoped operator has no business learning from this screen: that the other storefront
         * exists, and its name.
         */
        $scope = self::storefrontScope();
        if ($scope !== null) {
            $query->whereIn('id', $scope === [] ? [0] : $scope);
        }

        $out = [];
        foreach ($query->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $out[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::nstr($row, 'name') ?? ''];
        }

        return $out;
    }

    /**
     * The provider/method values a filter may offer — from `orders.paid_via_*` **and** from the
     * payment ATTEMPTS.
     *
     * Reading only `orders.paid_via_*` was wrong twice over. That column is written once, by the
     * attempt that SUCCEEDS, so a provider whose payments have only ever failed appeared nowhere —
     * and that is precisely the row an operator filtering by provider is hunting for. Worse, the
     * same list is the filter's ALLOW-LIST: `TableQuery::resolvedFilters()` drops a value that is
     * not in it, so before the first successful payment through the new path the list was EMPTY and
     * every provider filter was silently discarded. Measured, not theorised — a test asked for
     * `filters[provider]=paymob` with a failed attempt on record and got the unfiltered list back.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function distinct(string $column): array
    {
        $values = [];
        foreach (
            DB::table('orders')->whereNotNull($column)->distinct()->orderBy($column)->pluck($column) as $value
        ) {
            if (is_string($value) && $value !== '') {
                $values[$value] = true;
            }
        }

        // `paid_via_provider` → `payment_statuses.provider`, `paid_via_method` → `.method`.
        $attemptColumn = $column === 'paid_via_provider' ? 'provider' : 'method';
        foreach (
            DB::table('payment_statuses')->whereNotNull($attemptColumn)
                ->distinct()->orderBy($attemptColumn)->pluck($attemptColumn) as $value
        ) {
            if (is_string($value) && $value !== '') {
                $values[$value] = true;
            }
        }

        /*
         * …and what is CONFIGURED (🟠-2). Both sources above are HISTORY, and a freshly migrated
         * production database has none of it: no order has been paid through the new path and no
         * attempt has been recorded, so the allow-list was empty — and `resolvedFilters()` drops a
         * value that is not in its allow-list, which silently disabled the provider and method
         * filters on exactly the database where they are first used.
         */
        $configured = $column === 'paid_via_provider'
            ? DB::table('storefront_payment_providers')->distinct()->orderBy('provider')->pluck('provider')
            : DB::table('storefront_payment_methods')->distinct()->orderBy('method')->pluck('method');

        foreach ($configured as $value) {
            if (is_string($value) && $value !== '') {
                $values[$value] = true;
            }
        }

        $out = [];
        foreach (array_keys($values) as $value) {
            $out[] = ['value' => $value, 'label' => $value];
        }
        usort($out, fn (array $a, array $b): int => strcmp($a['value'], $b['value']));

        return $out;
    }

    /**
     * Where a pickup stands, for the queue's filter — the plan's per-store view: reserved, late (still reserved past
     * the slowest promised day), ready, expiring today (Cairo), overdue (ready and past its collect-by time), collected,
     * expired.
     */
    private const PICKUP_STATES = ['reserved', 'late', 'ready', 'expiring_today', 'overdue', 'collected', 'expired'];

    private static function pickupStateLabel(string $state): string
    {
        return match ($state) {
            'late' => ManageText::t('pickup.state_late', 'متأخر التجهيز'),
            'expiring_today' => ManageText::t('pickup.state_expiring_today', 'ينتهي اليوم'),
            'overdue' => ManageText::t('pickup.state_overdue', 'تجاوز موعد الاستلام'),
            default => PickupLifecycle::label($state),
        };
    }

    private static function applyPickupState(Builder $query, ?string $state): void
    {
        $now = now()->toDateTimeString();
        match ($state) {
            null => null,
            'reserved', 'ready', 'collected', 'expired' => $query->where('p.status', $state),
            // the same bound as PickupLifecycle::lateSince(): the promised business days, plus two calendar days per five
            'late' => $query->where('p.status', 'reserved')
                ->whereRaw('DATE_ADD(p.reserved_at, INTERVAL (p.ready_max_days + FLOOR((p.ready_max_days + 4) / 5) * 2) DAY) < ?', [$now]),
            'expiring_today' => $query->where('p.status', 'ready')->where('p.expires_at', '>=', $now)
                ->where('p.expires_at', '<=', now('Africa/Cairo')->endOfDay()->timezone(config()->string('app.timezone'))->toDateTimeString()),
            'overdue' => $query->where('p.status', 'ready')->where('p.expires_at', '<', $now),
            default => null,
        };
    }

    /**
     * Every pickup store the acting grant may see, as filter options ("Arkadia Mall — Watchizer").
     *
     * @return list<array{value: string, label: string}>
     */
    private static function pickupStoreOptions(): array
    {
        $query = DB::table('storefront_pickup_stores as ps')->join('storefronts as s', 's.id', '=', 'ps.storefront_id')
            ->orderBy('ps.storefront_id')->orderBy('ps.position');
        $scope = self::storefrontScope();
        if ($scope !== null) {
            $query->whereIn('ps.storefront_id', $scope === [] ? [0] : $scope);
        }
        $out = [];
        foreach ($query->get(['ps.id', 'ps.name_ar', 's.name as storefront']) as $raw) {
            $row = Row::cast($raw);
            $out[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name_ar').' — '.Row::str($row, 'storefront')];
        }

        return $out;
    }

    /**
     * @return array{status: string, label: string, store_en: string, store_ar: string, overdue: bool, late: bool}|null
     */
    private static function pickupBadge(\stdClass $row): ?array
    {
        $status = Row::nstr($row, 'pickup_status');
        if ($status === null) {
            return null;
        }
        $shape = new \stdClass;
        // the list's row is the ORDER's: its id is the pickup's order_id, which options() reads for a reserved pickup
        $shape->order_id = Row::int($row, 'id');
        $shape->status = $status;
        $shape->expires_at = Row::nstr($row, 'pickup_expires_at');
        $shape->reserved_at = Row::nstr($row, 'pickup_reserved_at');
        $shape->ready_max_days = Row::nint($row, 'pickup_max_days') ?? 0;
        $shape->extended_at = null;
        $options = PickupLifecycle::options($shape, Row::str($row, 'status'));

        return [
            'status' => $status,
            'label' => PickupLifecycle::label($status),
            'store_en' => Row::str($row, 'pickup_store_en'),
            'store_ar' => Row::str($row, 'pickup_store_ar'),
            'overdue' => $options['overdue'],
            'late' => $options['late'],
        ];
    }

    /**
     * The order page's pickup panel.
     *
     * @return array<string, mixed>|null
     */
    private static function pickupPanel(int $orderId, string $orderStatus, ?OrderCustomer $customer): ?array
    {
        $row = PickupLifecycle::row($orderId);
        $facts = PickupCheckout::facts($orderId);
        if ($row === null || $facts === null) {
            return null;
        }
        $options = PickupLifecycle::options($row, $orderStatus);
        $check = PickupChecks::row($orderId);
        $storefrontId = Row::int($row, 'storefront_id');
        $settings = Pickup::settings($storefrontId);
        $who = static function (?int $id): ?string {
            if ($id === null) {
                return null;
            }
            // first + last name, else the e-mail — the activity log's own rule for naming a person
            $user = DB::table('users')->where('id', $id)->first(['first_name', 'last_name', 'email']);
            if (! is_object($user)) {
                return '#'.$id;
            }
            $u = Row::cast($user);
            $name = trim((Row::nstr($u, 'first_name') ?? '').' '.(Row::nstr($u, 'last_name') ?? ''));

            return $name !== '' ? $name : (Row::nstr($u, 'email') ?? '#'.$id);
        };

        return [
            'status' => $facts['status'],
            'status_label' => PickupLifecycle::label($facts['status']),
            'code' => $facts['code'],
            'pay_at_store' => $facts['pay_at_store'],
            'store' => $facts['store'],
            'ready_sentence' => $facts['ready']['sentence'],
            'reserved_at' => PickupLifecycle::cairo(Row::nstr($row, 'reserved_at')),
            'ready_at' => PickupLifecycle::cairo($facts['ready_at']),
            'ready_by' => $who(Row::nint($row, 'ready_by')),
            'expires_at' => PickupLifecycle::cairo($facts['expires_at']),
            'extended_at' => PickupLifecycle::cairo(Row::nstr($row, 'extended_at')),
            'extended_by' => $who(Row::nint($row, 'extended_by')),
            'collected_at' => PickupLifecycle::cairo(Row::nstr($row, 'collected_at')),
            'collected_by' => $who(Row::nint($row, 'collected_by')),
            'hold_hours' => $settings['hold_hours'],
            'extend_hours' => $settings['extend_hours'],
            'actions' => ['ready' => $options['ready'], 'extend' => $options['extend'], 'collect' => $options['collect']],
            'overdue' => $options['overdue'],
            'late' => $options['late'],
            // the team has not called yet (29 Dec 2026): Confirm and Cancel are on the shop's list
            'awaiting' => $check !== null && Row::str($check, 'state') === PickupChecks::AWAITING ? [
                'until' => PickupLifecycle::cairo(Row::nstr($check, 'confirm_by')),
                'url' => route('manage.pickup_checks.index', ['storefront' => $storefrontId]),
            ] : null,
            'whatsapp_url' => PickupWhatsApp::url($orderId, $customer?->phone, $customer?->name),
            'slip_url' => route('manage.orders.pickup.slip', ['order' => $orderId]),
        ];
    }

    private static function actor(Request $request): Actor
    {
        $user = $request->user();

        return Actor::user($user === null ? null : Coerce::int($user->getAuthIdentifier()));
    }
}
