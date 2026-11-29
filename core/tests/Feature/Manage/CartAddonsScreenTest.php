<?php

use App\Domain\Access\Navigation;
use App\Domain\Addons\AddonWriter;
use App\Domain\Addons\CartAddons;
use App\Domain\Notifications\OrderEmailData;
use App\Mail\AdminOrderNotification;
use App\Mail\OrderConfirmation;
use App\Models\User;
use App\Support\FullReplace;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withoutMiddleware;

/*
 * CART ADD-ONS ON THE DASHBOARD (the Christmas release, 2026-11-29): the team's page (administrators only, scoped to the
 * shop), and where an order's add-ons show - loud at the top of the order, a badge in the orders list, a line in both
 * e-mails and on the pickup slip. Each reads the ORDER's own copy (order_addons), never the add-on as it is today.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    DB::table('storefront_addon_choices')->delete();
    DB::table('storefront_addons')->delete();
});

/**
 * A whole add-on form.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function casForm(array $over = []): array
{
    return $over + ['name_en' => 'Gift wrapping', 'name_ar' => 'تغليف الهدايا', 'line_en' => 'One wrap for the whole order', 'line_ar' => 'تغليفة واحدة للطلب كله',
        'image_path' => null, 'price' => '60', 'is_active' => true, 'sort_order' => 1, FullReplace::MARKER => 1];
}

/**
 * An order of a shop with the given add-on lines recorded on it (its total includes them).
 *
 * @param  list<array{id: int, name: array{en: string, ar: string}, price: float}>  $addons
 */
function casOrder(int $storefrontId, float $total, array $addons): int
{
    $orderId = PaymentFixture::order($total, $storefrontId, 'processing');
    CartAddons::record($orderId, $addons);

    return $orderId;
}

it('lets an administrator add, change, switch off and delete a shop\'s add-ons, and logs each', function () {
    $admin = Staff::admin();
    actingAs($admin)->get('/manage/storefronts/1/addons')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Manage/Addons/Index')->where('storefront.id', 1)->has('addons', 0)->has('storefronts'));

    actingAs($admin)->post('/manage/storefronts/1/addons', casForm())->assertRedirect()->assertSessionHasNoErrors();
    $id = T::int(DB::table('storefront_addons')->where('storefront_id', 1)->value('id'));
    $row = T::row(DB::table('storefront_addons')->where('id', $id)->first());
    expect(T::str($row->name_ar))->toBe('تغليف الهدايا')->and(T::float($row->price))->toBe(60.0)->and(T::int($row->is_active))->toBe(1)
        ->and(T::int($row->created_by))->toBe($admin->id);
    actingAs($admin)->get('/manage/storefronts/1/addons')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('addons', 1)->where('addons.0.name_en', 'Gift wrapping')->where('addons.0.price', '60.00')->where('addons.0.image_url', null));
    // the other shop's page does not show it, and its address cannot change it
    actingAs($admin)->get('/manage/storefronts/2/addons')->assertInertia(fn (AssertableInertia $page) => $page->has('addons', 0));
    actingAs($admin)->put("/manage/storefronts/2/addons/{$id}", casForm(['price' => '1']))->assertNotFound();
    actingAs($admin)->delete("/manage/storefronts/2/addons/{$id}")->assertNotFound();
    expect(T::float(DB::table('storefront_addons')->where('id', $id)->value('price')))->toBe(60.0);

    // a new price and a picture
    actingAs($admin)->put("/manage/storefronts/1/addons/{$id}", casForm(['price' => '75.5', 'image_path' => 'Category_type/wrap.webp', 'sort_order' => 3]))
        ->assertRedirect()->assertSessionHasNoErrors();
    actingAs($admin)->get('/manage/storefronts/1/addons')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('addons.0.price', '75.50')->where('addons.0.sort_order', 3)
        ->where('addons.0.image_url', fn (mixed $url): bool => is_string($url) && str_ends_with($url, 'Category_type/wrap.webp')));

    // switched off: out of the shop's cart, its ticks deleted
    DB::table('storefront_addon_choices')->insert(['cart_id' => 987654321, 'addon_id' => $id, 'created_at' => now()]);
    actingAs($admin)->put("/manage/storefronts/1/addons/{$id}", casForm(['is_active' => false]))->assertSessionHasNoErrors();
    expect(CartAddons::forCart(1, null))->toBe([])->and(DB::table('storefront_addon_choices')->where('addon_id', $id)->count())->toBe(0);

    actingAs($admin)->delete("/manage/storefronts/1/addons/{$id}")->assertRedirect();
    expect(DB::table('storefront_addons')->where('id', $id)->exists())->toBeFalse();
    $actions = DB::table('core_activity_log')->where('subject_type', 'storefront_addons')->where('subject_id', $id)->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe(['created', 'updated', 'updated', 'deleted']);
});

it('refuses a form that is not whole or not sound, and writes nothing', function () {
    $admin = Staff::admin();
    foreach ([['name_en' => ''], ['name_ar' => ''], ['price' => '-1'], ['price' => 'free'], ['sort_order' => 0], ['name_en' => str_repeat('x', 81)]] as $bad) {
        actingAs($admin)->post('/manage/storefronts/1/addons', casForm($bad))->assertSessionHasErrors(array_key_first($bad));
    }
    expect(DB::table('storefront_addons')->count())->toBe(0);
    $id = app(AddonWriter::class)->create(1, casForm(), null);
    // a PUT that does not declare itself complete would blank what it left out: refused
    $partial = casForm(['price' => '10']);
    unset($partial[FullReplace::MARKER]);
    actingAs($admin)->put("/manage/storefronts/1/addons/{$id}", $partial)->assertSessionHasErrors();
    expect(T::float(DB::table('storefront_addons')->where('id', $id)->value('price')))->toBe(60.0);
});

it('is an administrator\'s page: data-entry is refused, and an administrator of one shop cannot reach the other\'s', function () {
    $id = app(AddonWriter::class)->create(1, casForm(), null);
    $entry = Staff::dataEntry();
    actingAs($entry)->get('/manage/storefronts/1/addons')->assertForbidden();
    actingAs($entry)->post('/manage/storefronts/1/addons', casForm())->assertForbidden();
    actingAs($entry)->put("/manage/storefronts/1/addons/{$id}", casForm(['price' => '1']))->assertForbidden();
    actingAs($entry)->delete("/manage/storefronts/1/addons/{$id}")->assertForbidden();
    $scoped = Staff::adminFor(2);
    actingAs($scoped)->get('/manage/storefronts/2/addons')->assertOk();
    actingAs($scoped)->get('/manage/storefronts/1/addons')->assertNotFound();
    actingAs($scoped)->put("/manage/storefronts/1/addons/{$id}", casForm(['price' => '1']))->assertNotFound();
    expect(DB::table('storefront_addons')->count())->toBe(1)->and(T::float(DB::table('storefront_addons')->where('id', $id)->value('price')))->toBe(60.0);
    // in the administrator's menu, not in data-entry's
    $keys = fn (User $user): array => array_merge(...array_map(fn (array $g): array => array_column($g['items'], 'key'), Navigation::for($user)));
    actingAs(Staff::admin());
    expect(in_array('addons', $keys(Staff::admin()), true))->toBeTrue();
    actingAs($entry);
    expect(in_array('addons', $keys(Staff::dataEntry()), true))->toBeFalse();
});

it('shows an order\'s add-ons at the top of the order and as their own lines, and as a badge in the orders list', function () {
    $with = casOrder(1, 500.0, [['id' => 1, 'name' => ['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'], 'price' => 60.0], ['id' => 2, 'name' => ['en' => 'Flowers', 'ar' => 'ورد'], 'price' => 250.0]]);
    $without = PaymentFixture::order(500.0, 1, 'processing');
    $admin = Staff::admin();

    actingAs($admin)->get("/manage/orders/{$with}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('totals.addons', 2)
        ->where('totals.addons.0', ['name_ar' => 'تغليف الهدايا', 'name_en' => 'Gift wrapping', 'price' => '60.00'])
        ->where('totals.addons.1.name_en', 'Flowers')
        ->where('totals.addons_total', '310.00'));
    actingAs($admin)->get("/manage/orders/{$without}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('totals.addons', [])->where('totals.addons_total', '0.00'));

    // the list: the names on the order's row, nothing on the other's; data-entry (who packs) sees them too
    foreach ([$admin, Staff::dataEntry()] as $user) {
        $rows = T::arr(Props::table(actingAs($user)->get('/manage/orders?per_page=100')->assertOk())['data'] ?? []);
        $byId = [];
        foreach ($rows as $row) {
            $byId[T::int(T::arr($row)['id'] ?? 0)] = T::arr($row)['addons'] ?? null;
        }
        expect($byId[$with] ?? null)->toBe(['تغليف الهدايا', 'ورد'])->and($byId[$without] ?? null)->toBe([]);
    }
});

it('lists an order\'s add-ons in the customer\'s and the team\'s e-mails, and the column still adds up', function () {
    $orderId = casOrder(1, 500.0, [['id' => 1, 'name' => ['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'], 'price' => 60.0]]);
    $data = OrderEmailData::for($orderId);
    expect($data)->not->toBeNull();
    expect($data['addons'] ?? null)->toBe([['name' => ['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'], 'price' => 60.0]])
        // the order has no lines: everything but the add-on is its delivery figure
        ->and($data['shippingCost'] ?? null)->toBe(440.0)->and($data['total'] ?? null)->toBe(500.0);
    $customer = (new OrderConfirmation($data ?? []))->render();
    $team = (new AdminOrderNotification($data ?? []))->render();
    expect(str_contains($customer, 'Gift wrapping'))->toBeTrue()->and(str_contains($customer, 'تغليف الهدايا'))->toBeTrue()->and(str_contains($customer, '+60 EGP'))->toBeTrue()
        ->and(str_contains($team, 'ADD-ON: Gift wrapping'))->toBeTrue()->and(str_contains($team, '+60 EGP'))->toBeTrue();

    $plain = OrderEmailData::for(PaymentFixture::order(500.0, 1, 'processing'));
    expect($plain['addons'] ?? null)->toBe([])
        ->and(str_contains((new OrderConfirmation($plain ?? []))->render(), 'Gift wrapping'))->toBeFalse()
        ->and(str_contains((new AdminOrderNotification($plain ?? []))->render(), 'ADD-ON'))->toBeFalse();
});
