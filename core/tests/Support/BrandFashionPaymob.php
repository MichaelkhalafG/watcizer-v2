<?php

namespace Tests\Support;

use App\Domain\Payment\MyFatoorahProvider;
use App\Models\Storefront\StorefrontPaymentProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/**
 * Brand Fashion with BOTH providers, for the release-F tests (30 Dec 2026): a Paymob contract and a MyFatoorah contract
 * with made-up keys, both APIs faked, every other outside request an error. The orders go through the shop's real v2
 * routes; the callbacks are signed here, by PaymentFixture, not by the code under test.
 */
final class BrandFashionPaymob
{
    public const SECRET = 'bf-made-up-hmac';

    public const KEY = 'egy_sk_test_madeup0001';

    public const PUBLIC_KEY = 'egy_pk_test_madeup0002';

    public const INTEGRATION = '7001';

    private const MF = 'https://apitest.myfatoorah.test';

    /** Fake both providers. Paymob answers with the integration id it was asked for; anything else throws. */
    public static function fake(): void
    {
        config(['services.myfatoorah.base_url' => self::MF]);
        Http::preventStrayRequests();
        Http::fake([
            '*/intention/' => fn (ClientRequest $r) => Http::response(['client_secret' => 'cs_'.T::str(T::arr($r->data()['payment_methods'] ?? [])[0] ?? 'none'), 'id' => 'i1'], 200),
            self::MF.'/v2/InitiatePayment' => Http::response(['IsSuccess' => true, 'Data' => ['PaymentMethods' => [
                ['PaymentMethodId' => 2, 'PaymentMethodCode' => 'vm', 'PaymentMethodEn' => 'VISA/MASTER', 'CurrencyIso' => 'EGP'],
            ]]]),
            self::MF.'/v2/ExecutePayment' => Http::response(['IsSuccess' => true, 'Data' => ['InvoiceId' => 8881, 'PaymentURL' => 'https://demo.myfatoorah.test/pay/f']]),
        ]);
    }

    public static function contract(bool $test = false, bool $enabled = true, int $sf = 2): StorefrontPaymentProvider
    {
        $row = PaymentFixture::paymob($sf, self::SECRET, $enabled);
        $row->update(['is_test' => $test, 'settings' => ['callback_base' => 'https://api.brandfashionegy.com'],
            'credentials' => ['secret_key' => self::KEY, 'public_key' => self::PUBLIC_KEY, 'hmac_secret' => self::SECRET]]);

        return $row;
    }

    public static function myFatoorah(bool $enabled = true): StorefrontPaymentProvider
    {
        return StorefrontPaymentProvider::query()->updateOrCreate(['storefront_id' => 2, 'provider' => MyFatoorahProvider::KEY],
            ['is_enabled' => $enabled, 'credentials' => ['api_key' => 'mf-made-up', 'webhook_secret' => 'mf-made-up-wh'], 'settings' => ['callback_base' => 'https://api.brandfashionegy.com']]);
    }

    public static function method(StorefrontPaymentProvider $contract, string $method = 'card', string $integration = self::INTEGRATION, int $sort = 1): int
    {
        return T::int(PaymentFixture::method($contract, $method, $integration, $sort)->getAttribute('id'));
    }

    /** A plain product of the shop with stock on the express shelf. */
    public static function product(int $sf = 2): int
    {
        return T::int(DB::table('catalog_products as p')
            ->join('storefront_product as sp', fn (JoinClause $j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $sf)->where('sp.is_visible', '=', 1))
            ->where('p.is_active', 1)->whereNull('p.deleted_at')->where('p.stock_express', '>=', 4)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
            ->orderBy('p.id')->value('p.id'));
    }

    public static function stock(int $product): int
    {
        return T::int(DB::table('catalog_products')->where('id', $product)->value('stock_express'));
    }

    /**
     * One order for one unit through the shop's own route, paid by this method row. The answer as it came.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $extra
     * @return TestResponse<Response>
     */
    public static function order(int $product, int|string|null $methodId, array $headers = [], string $code = 'brandfashion', array $extra = [], string $legacy = 'card', ?int $gift = null): TestResponse
    {
        $token = (string) Str::uuid();
        $cart = postJson("/api/v2/{$code}/cart/items", ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $token])->assertOk();
        if ($gift !== null) {
            putJson("/api/v2/{$code}/cart/gift", ['product_id' => $gift], ['X-Guest-Token' => $token])->assertOk();
        }
        $city = T::row(DB::table('shipping_cities')->orderBy('id')->first(['id', 'shipping_cost']));
        $goods = T::float($cart->json('data.totals.subtotal'));
        $body = $extra + ['payment_method' => $legacy, 'payment_method_id' => $methodId, 'address_line' => '7 Test Street, Dokki', 'shipping_city_id' => T::int($city->id),
            'phone' => '01055556666', 'guest_name' => 'Real Buyer', 'guest_email' => 'real.buyer@example.invalid', 'total' => round($goods + T::float($city->shipping_cost), 2)];
        $res = postJson("/api/v2/{$code}/orders", $body, ['X-Guest-Token' => $token] + $headers);
        if ($res->json('error') === 'total_mismatch') {
            // free delivery over the shop's threshold: the server's own total, as the page would send it
            $res = postJson("/api/v2/{$code}/orders", ['total' => $res->json('server_total')] + $body, ['X-Guest-Token' => $token] + $headers);
        }

        return $res;
    }

    /** @param  TestResponse<Response>  $res */
    public static function idOf(TestResponse $res): int
    {
        return T::int(DB::table('orders')->where('order_number', T::str($res->json('data.order_number')))->value('id'));
    }

    public static function minor(int $orderId): int
    {
        return (int) round(T::float(DB::table('orders')->where('id', $orderId)->value('total_price_for_order')) * 100);
    }

    /**
     * Paymob's server notice (the POST), signed for a shop's secret.
     *
     * @param  array<string, mixed>  $over
     * @return TestResponse<Response>
     */
    public static function notice(int $orderId, int $tx, bool $success = true, ?int $minor = null, array $over = [], string $secret = self::SECRET, string $code = 'brandfashion'): TestResponse
    {
        $cb = PaymentFixture::processedCallback(PaymentFixture::orderNumber($orderId), $minor ?? self::minor($orderId), $success, $secret, $tx, (int) self::INTEGRATION, $over);

        return postJson("/api/pay/{$code}/paymob/callback?hmac=".$cb['hmac'], $cb['body']);
    }

    /**
     * The shopper's own return (the GET) for the same payment.
     *
     * @param  array<string, string>  $over
     * @return TestResponse<Response>
     */
    public static function back(int $orderId, int $tx, bool $success = true, array $over = []): TestResponse
    {
        return get('/api/pay/brandfashion/paymob/callback?'.http_build_query(PaymentFixture::callback(
            PaymentFixture::orderNumber($orderId), self::minor($orderId), $success, self::SECRET, $tx, self::INTEGRATION, $over)));
    }

    /** @return array{status: string, attempts: int, findings: int, alerts: int, stock_moves: int} */
    public static function state(int $orderId): array
    {
        return [
            'status' => T::str(DB::table('orders')->where('id', $orderId)->value('status')),
            'attempts' => DB::table('payment_statuses')->where('order_id', $orderId)->count(),
            'findings' => DB::table('payment_reconciliation_findings')->where('order_id', $orderId)->count(),
            'alerts' => count(array_unique(array_map(fn (string $k): string => preg_replace('/:[^:]*$/', '', $k) ?? $k, self::mails($orderId, 'payment_alert_admin')))),
            'stock_moves' => DB::table('inventory_movements')->where('reference_id', $orderId)->count(),
        ];
    }

    /** @return list<string> the dedupe keys of this order's e-mails of one kind */
    public static function mails(int $orderId, string $kind): array
    {
        return array_values(array_map(fn (mixed $k): string => T::str($k), DB::table('integration_outbox')->where('channel', 'mail')->where('aggregate_id', $orderId)
            ->where('payload', 'like', '%'.$kind.'%')->pluck('dedupe_key')->all()));
    }
}
