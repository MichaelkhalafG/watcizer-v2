<?php

use App\Domain\Notifications\MailFailure;
use App\Domain\Notifications\OrderEmailData;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Orders\OrderFulfilment;
use App\Mail\AdminOrderNotification;
use App\Mail\OrderConfirmation;
use App\Mail\OrderStatusUpdate;
use App\Storefront\StorefrontCache;
use App\Storefront\StorefrontIdentity;
use App\Storefront\StorefrontUrls;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Command\Command;
use Tests\Support\PaymentFixture;
use Tests\Support\StorefrontMailboxFixture;
use Tests\Support\T;

use function Pest\Laravel\artisan;

/*
 * The PORT itself: that the templates are the legacy templates, that the data they need is the
 * data core hands them, and that nothing in a rendered order e-mail reaches back to the legacy
 * application.
 *
 * ── Why a contract test and not "it renders without an exception" ────────────────────────────
 *
 * Blade does not fail on a missing variable in these templates — `{{ $cityEn }}` for a key that
 * was never passed is an empty string, not an error. The legacy builder produced thirty keys from
 * Eloquent models; core's produces them from query builders. A key that quietly stopped being
 * produced would show up as a blank line in a customer's receipt and in no test at all, so the
 * key list is asserted, and the RENDERED output is asserted to contain the actual values.
 */

beforeEach(function () {
    config([
        'notifications.send.inline' => true,
        'notifications.send.inside_transaction' => true,
    ]);
    StorefrontMailboxFixture::recipients(1, ['ops@watchizer.test']);
});

/**
 * `artisan()` returns `PendingCommand|int`, so the narrowing is explicit rather than a chain the
 * analyser has to guess at -- the same helper shape `EnvParityCheckTest` uses.
 *
 * @param  array<string, mixed>  $args
 */
function contractDrain(string $command, array $args = []): PendingCommand
{
    $pending = artisan($command, $args);
    if (! $pending instanceof PendingCommand) {
        throw new RuntimeException('artisan() did not return a PendingCommand');
    }

    return $pending;
}

/** An order with one line, a city and a note — enough for every panel of all three templates. */
function contractOrder(string $status = 'processing'): int
{
    $row = T::row(
        DB::table('catalog_products')
            ->whereNull('deleted_at')
            ->whereNotExists(function (Builder $q): void {
                $q->from('catalog_product_variants as v')->whereColumn('v.product_id', 'catalog_products.id')->selectRaw('1');
            })
            ->orderBy('id')->first(['id'])
    );

    $orderId = PaymentFixture::order(total: 1250.0, status: $status);
    DB::table('orders')->where('id', $orderId)->update([
        'guest_email' => 'shopper@example.test',
        'guest_name' => 'Contract Test',
        'guest_phone' => '01000000000',
        'payment_method' => 'cash',
        'note' => 'اتصل قبل التوصيل',
    ]);
    DB::table('order_items')->insert([
        'order_id' => $orderId, 'product_id' => Row::int($row, 'id'), 'offer_id' => null,
        'quantity' => 2, 'piece_price' => '500.00', 'total_price' => '1000.00',
        'type_stock' => 'Express', 'color_dial' => '#111111', 'color_band' => '#C8A45C',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $orderId;
}

// ── the templates are the legacy templates ───────────────────────────────────────────────────

it('carries the three templates and the three partials the legacy app renders', function () {
    foreach ([
        'emails.order-confirmation',
        'emails.admin-order-notification',
        'emails.order-status-update',
        'emails.partials.header',
        'emails.partials.footer',
        'emails.partials.product-row',
    ] as $view) {
        expect(view()->exists($view))->toBeTrue("missing ported view [{$view}]");
    }
});

it('renders ONE template for both shops, differing only in what the storefront row says (W2)', function () {
    /*
     * This replaces "ports them byte for byte" (2026-10-13). That test pinned the templates to the
     * LEGACY app's files and allowed only money lines to differ — and the legacy chrome was one
     * shop's: the WATCHIZER text wordmark, Watchizer's WhatsApp number and copyright from config,
     * "Watchizer" in every title. "The legacy app did it too" explains why they were there; it is
     * not a reason to keep them (AGENTS §3 harness note). The templates are now the SAME for both
     * shops and read their identity from the storefront row (StorefrontIdentity): one behaviour,
     * two presentations — which is the assertion below, measured on the rendered HTML.
     */
    $watchizer = contractOrder();
    $fashion = contractOrder();
    DB::table('orders')->where('id', $fashion)->update(['storefront_id' => 2]);
    app(StorefrontCache::class)->forgetStorefront(2, 'brandfashion');

    $w = (new OrderConfirmation(OrderEmailData::for($watchizer) ?? []))->render();
    $f = (new OrderConfirmation(OrderEmailData::for($fashion) ?? []))->render();
    $wi = StorefrontIdentity::for(1);
    $fi = StorefrontIdentity::for(2);

    // Each mail carries ITS shop's identity and nothing of the other's.
    expect($w)->toContain($wi->wordmarkUrl(), 'wa.me/'.$wi->whatsappSupport, $wi->copyright, '— '.$wi->brandName.'</title>')
        ->and($w)->not->toContain($fi->wordmarkUrl(), 'wa.me/'.$fi->whatsappSupport, $fi->copyright, 'Brand Fashion')
        ->and($f)->toContain($fi->wordmarkUrl(), 'wa.me/'.$fi->whatsappSupport, $fi->copyright, '— '.$fi->brandName.'</title>')
        ->and($f)->not->toContain($wi->wordmarkUrl(), 'wa.me/'.$wi->whatsappSupport, $wi->copyright, 'Watchizer')
        ->and($w)->not->toContain('WATCH<span')    // the text wordmark is gone, not hidden
        ->and($f)->not->toContain('WATCH<span');

    // …and with the identity tokens swapped out, the two renders are the SAME document: the order
    // numbers differ, nothing else does.
    $normalise = fn (string $html, StorefrontIdentity $i, int $orderId): string => str_replace(
        // the shop's support e-mail (2026-11-25) is one more identity token, swapped first (it holds the shop's name)
        [...($i->supportEmail === null ? [] : [$i->supportEmail]), $i->wordmarkUrl(), $i->whatsappSupport, $i->copyright, $i->brandName, StorefrontUrls::frontend($i->storefrontId), T::str(DB::table('orders')->where('id', $orderId)->value('order_number')), (string) $orderId],
        [...($i->supportEmail === null ? [] : ['{support}']), '{wordmark}', '{whatsapp}', '{copyright}', '{brand}', '{site}', '{number}', '{id}'],
        $html,
    );
    expect($normalise($f, $fi, $fashion))->toBe($normalise($w, $wi, $watchizer));
});

it('loads NO asset from the legacy application for its branding', function () {
    $files = glob(resource_path('views/emails').'/{*.blade.php,partials/*.blade.php}', GLOB_BRACE) ?: [];

    /*
     * The rule below applies to EVERY customer e-mail this application renders, not only to the
     * three ported order templates — so the glob is deliberately not narrowed, and the count is
     * not pinned.
     *
     * It was pinned at 6 until storefront Phase 1 piece 4 (2026-09-21) added the password-reset and
     * e-mail-verification templates, at which point the count failed on the FEATURE rather than on
     * the hazard — the same defect AGENTS records twice under “grep the hazard, not the word”. The
     * hazard was never “there are six files”; it is “a template pulls an asset from the legacy
     * host”, which the loop below is what actually checks. What replaces the pin is a floor, so a
     * glob that silently stops matching cannot turn this green.
     */
    expect(count($files))->toBeGreaterThanOrEqual(6);

    foreach ($files as $file) {
        $body = (string) file_get_contents($file);

        /*
         * Since W2 (2026-10-13) the header and footer DO carry a branding <img>: the storefront's
         * own wordmark, on the storefront's own asset host, as `{{ $wordmarkUrl }}` — never a host
         * written into a template. So the hazard is now two-fold: no legacy host, and no literal
         * host at all in any `src`.
         */
        expect($body)->not->toContain('dash.watchizereg')
            ->and($body)->not->toContain('watchizer.brand.logo')
            // Core has no `config/watchizer.php` at all; a reference to it would render empty.
            ->and($body)->not->toContain("config('watchizer.")
            ->and(preg_match('/src="https?:\/\//', $body))->toBe(0, basename($file).' names a host in an image src');
    }
});

// ── the data contract ────────────────────────────────────────────────────────────────────────

it('hands the templates every key they can read', function () {
    $orderId = contractOrder();
    $data = OrderEmailData::for($orderId);

    expect($data)->toBeArray();
    /** @var array<string, mixed> $data */
    expect(array_keys($data))->toEqualCanonicalizing(OrderEmailData::keys());

    // The keys the LEGACY trait produced, minus the two deliberately dropped (`order`, the
    // Eloquent model no template reads, and `logo`, a legacy-host URL no template reads). Listed
    // here rather than derived, so dropping a third one has to be a deliberate edit to this test.
    $legacyKeys = [
        'orderNumber', 'orderId', 'createdAt', 'status', 'statusEn', 'statusAr',
        'customerName', 'customerEmail', 'customerPhone', 'isGuest',
        'addressLine', 'cityEn', 'cityAr',
        'items', 'subtotal', 'shippingCost', 'discount', 'total', 'note',
        'paymentEn', 'paymentAr', 'paymentStatus',
        'brandName', 'copyright', 'whatsappUrl', 'trackUrl', 'dashboardUrl',
    ];
    // Added deliberately 2026-09-26 (OrderTotals): the promotion gets its own line, free shipping
    // reads as free, and every figure shares one decimals setting so the column adds up. And
    // 2026-10-13 (W2): the storefront's wordmark image. And 2026-11-14 (click & collect): a pickup order's store, code and
    // window (null for a delivery), and how long it is held. And 2026-11-25: the shop's support e-mail, the footer's contact line.
    $added = ['promotion', 'promotionName', 'freeShipping', 'moneyDecimals', 'wordmarkUrl', 'storefrontId', 'pickup', 'pickupHoldHours', 'pickupCollectBy', 'shopUrl', 'supportEmail',
        // 2026-11-29: the order's cart add-ons as charged (gift wrapping and the like), one line each under delivery
        'addons'];
    expect(OrderEmailData::keys())->toEqualCanonicalizing([...$legacyKeys, ...$added]);
});

it('gives every LINE the keys the product-row partial reads', function () {
    $orderId = contractOrder();
    $data = OrderEmailData::for($orderId);
    expect($data)->toBeArray();

    /** @var array<string, mixed> $data */
    $items = $data['items'];
    expect($items)->toBeArray()->toHaveCount(1);

    /** @var array<string, mixed> $line */
    $line = is_array($items) ? $items[0] : [];
    expect(array_keys($line))->toEqualCanonicalizing([
        'name_en', 'name_ar', 'image', 'qty', 'unit_price', 'line_total',
        'code', 'model', 'type_stock', 'color_band', 'color_dial',
        // Added deliberately 2026-09-26 (OrderTotals): a gift reads as a gift, and a line sold below
        // list shows its list price struck through, so the rows explain the Subtotal/Discount block.
        'is_gift', 'list_total',
    ])
        ->and($line['qty'])->toBe(2)
        ->and($line['line_total'])->toBe(1000.0);
});

it('returns null for an order that does not exist, instead of a half-built array', function () {
    expect(OrderEmailData::for(0))->toBeNull();
});

// ── the rendered output ──────────────────────────────────────────────────────────────────────

it('renders the customer confirmation with the order’s own numbers', function () {
    $orderId = contractOrder();
    $data = OrderEmailData::for($orderId);
    expect($data)->toBeArray();
    /** @var array<string, mixed> $data */
    $html = (new OrderConfirmation($data))->render();
    $number = PaymentFixture::orderNumber($orderId);

    expect($html)
        ->toContain('#'.$number)
        ->toContain('Order Confirmed')
        ->toContain('تم استلام طلبك')
        // The money, formatted as the template formats it.
        ->toContain('1,250 EGP')
        ->toContain('Cash on Delivery')
        // The note the shopper typed.
        ->toContain('اتصل قبل التوصيل')
        // The footer's support link and the wordmark — the storefront's own image since W2 (2026-10-13).
        ->toContain('wa.me/')
        ->toContain('watchizer-mail-wordmark@2x.png');

    // The tracking link points at the ORDER'S storefront, from core's own table.
    expect($html)->toContain('https://watchizereg.com/order-list');
});

it('renders the admin notification with what an operator triages on', function () {
    $orderId = contractOrder();
    $data = OrderEmailData::for($orderId);
    expect($data)->toBeArray();
    /** @var array<string, mixed> $data */
    $mail = new AdminOrderNotification($data);
    $html = $mail->render();

    expect($html)
        ->toContain('New Order Received')
        ->toContain('Guest')                            // the customer TYPE, which decides the call
        ->toContain('Cash on Delivery (unpaid)')        // the payment state
        ->toContain('1,250 EGP')
        // The dashboard button opens CORE's order screen, not the legacy dashboard's.
        ->toContain('/manage/orders/'.$orderId);

    /*
     * The subject carries the three things the legacy subject carried, in the same order. Read off
     * `build()` rather than `envelope()`: these mailables keep the legacy `build()` shape on
     * purpose, because the port is of working code and not an occasion to modernise it.
     */
    $subject = $mail->build()->subject;
    expect($subject)->toContain('طلب جديد')
        ->and($subject)->toContain(PaymentFixture::orderNumber($orderId))
        ->and($subject)->toContain('1,250 EGP');
});

it('draws one dot per colour of a two-tone finish in the admin e-mail', function () {
    // 2026-09-27: a line's colour is the product's finish, stored as hexes joined by '/'. The
    // product row used to paste the stored value into ONE CSS background, which for a two-tone
    // finish is not a colour at all.
    $orderId = contractOrder();
    $line = T::int(DB::table('order_items')->where('order_id', $orderId)->orderBy('id')->value('id'));
    DB::table('order_items')->where('id', $line)->update(['color_band' => '#C0C0C0/#1F3A5F', 'color_dial' => '#111111']);

    $data = OrderEmailData::for($orderId);
    expect($data)->toBeArray();
    /** @var array<string, mixed> $data */
    $html = (new AdminOrderNotification($data))->render();

    expect($html)->toContain('background:#C0C0C0;')
        ->and($html)->toContain('background:#1F3A5F;')
        ->and($html)->toContain('background:#111111;')
        ->and($html)->not->toContain('#C0C0C0/#1F3A5F');
});

it('renders each status’s own copy, in both languages', function () {
    $expected = [
        'pending' => ['Pending', 'awaiting confirmation', 'في انتظار التأكيد'],
        'processing' => ['Processing', 'being prepared for delivery', 'جاري تجهيز طلبك'],
        'shipped' => ['Shipped', 'on its way to you', 'طلبك في الطريق إليك'],
        'delivered' => ['Delivered', 'has been delivered', 'تم توصيل طلبك'],
        'completed' => ['Completed', 'is complete', 'تم اكتمال طلبك'],
        'cancelled' => ['Cancelled', 'has been cancelled', 'تم إلغاء طلبك'],
    ];

    // Every status the enum can hold has copy — including the two M1i added, which is WHY the
    // enum was widened rather than mapping shipment onto `completed`.
    expect(array_keys($expected))->toEqualCanonicalizing(OrderFulfilment::STATUSES);

    foreach ($expected as $status => $needles) {
        $orderId = contractOrder($status);
        $data = OrderEmailData::for($orderId);
        expect($data)->toBeArray();
        /** @var array<string, mixed> $data */
        $html = (new OrderStatusUpdate($data))->render();

        foreach ($needles as $needle) {
            expect($html)->toContain($needle);
        }
    }
});

// ── the empty-recipient cases, recorded and not dropped ──────────────────────────────────────

it('records a visible failure when no admin recipient is configured', function () {
    StorefrontMailboxFixture::recipients(1, []);                 // the storefront's mailbox row, no team address on it
    $orderId = contractOrder('pending');

    app(OrderMailer::class)->placedNow($orderId, notifyCustomer: false);

    /*
     * The legacy `foreach (config('watchizer.admin_emails', []) as $email)` over an empty array
     * is a silent no-op: nobody in the shop hears about the order and nothing says so. That is
     * the exact silence prerequisite (a) exists to close, so core writes a FAILED row naming the
     * missing setting (the storefront's mailbox row since W3; `ORDER_ADMIN_EMAILS` before it).
     */
    $rows = OrderMailer::forOrder($orderId);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['status'])->toBe('failed')
        ->and($rows[0]['recipient'])->toBeNull()
        /*
         * CONFIG, not `unknown`. 🟠-2 stopped `last_error` leaving the server, and the naive reading
         * of that would have classified this row — which we composed ourselves, from no transport at
         * all — as "failed for an unrecognised reason, needs a developer". It needs an administrator
         * and one screen, and the label has to say so or the finding made the screen worse than
         * it was.
         */
        ->and($rows[0]['error_kind'])->toBe(MailFailure::CONFIG)
        ->and($rows[0]['error_label'])->toMatch('/mailbox|صندوق بريد/');

    // …and `mail:drain --report` is non-zero while it stands, so a cron or a deploy check sees it.
    contractDrain('mail:drain', ['--report' => true, '--order' => $orderId])->assertExitCode(Command::FAILURE);
});

it('records a skip, not a silence, when the order has no customer address', function () {
    $orderId = contractOrder('processing');
    DB::table('orders')->where('id', $orderId)->update(['guest_email' => null]);

    app(OrderMailer::class)->statusChangedNow($orderId, 'shipped');

    $rows = OrderMailer::forOrder($orderId);
    expect($rows)->toHaveCount(1)
        // `skipped`, not `failed`: there was nobody to tell. That is information, not a fault,
        // and the two must not look the same to an operator.
        ->and($rows[0]['status'])->toBe('skipped')
        // …and the label says "not a fault" in as many words, for the same reason the status does.
        ->and($rows[0]['error_kind'])->toBe(MailFailure::NO_ADDRESS);

    // A skipped row is not a failure, so the report stays green.
    contractDrain('mail:drain', ['--report' => true, '--order' => $orderId])->assertExitCode(Command::SUCCESS);
});
