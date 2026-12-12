<?php

use App\Domain\Activity\ActivityLog;
use App\Domain\Catalog\ProductTrash;
use App\Support\ManageText;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixture;
use Tests\Support\Props;
use Tests\Support\Shops;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

/*
 * PRODUCT DELETE (Michael, 12 Dec 2026). Administrators only: every other role sees no button and the server refuses.
 * A deleted product disappears from BOTH shops (its page answers 410 through core's redirect map, it leaves the
 * sitemaps), IndexNow is told, and a restore brings everything back. A permanent delete is offered in the trash only,
 * and never for a product that has been in an order. Order history is never touched.
 */

/** a product live on both shops (Watchizer 1, Brand Fashion 2); its stored slug is 4b-test-<id> on each */
function deletable(): int
{
    $id = CatalogFixture::product('watch', 900.0);
    CatalogFixture::onStorefront($id, true, 1);
    CatalogFixture::onStorefront($id, true, CatalogFixture::secondStorefront());

    return $id;
}

function bfCode(): string
{
    return T::str(DB::table('storefronts')->where('id', CatalogFixture::secondStorefront())->value('code'));
}

function shopAnswers(string $shop, int $id): int
{
    return getJson("/api/v2/{$shop}/products/4b-test-{$id}")->status();
}

/** @return array<mixed>|null the redirect map's answer for a product address on Brand Fashion */
function mapFor(int $id): ?array
{
    $r = getJson(Shops::api('brandfashion').'/api/v2/brandfashion/redirect?path='.rawurlencode('/product/4b-test-'.$id));

    return $r->status() === 404 ? null : T::arr($r->json('data'));
}

function orderWith(int $productId): int
{
    $orderId = (int) DB::table('orders')->insertGetId([
        'user_id' => null, 'address_id' => T::int(DB::table('addresses')->orderBy('id')->value('id') ?? 0), 'storefront_id' => 1,
        'total_price_for_order' => '900.00', 'payment_method' => 'cash', 'order_number' => '912'.random_int(1000, 9999),
        'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('order_items')->insert([
        'order_id' => $orderId, 'product_id' => $productId, 'offer_id' => null, 'quantity' => 1, 'piece_price' => '900.00',
        'total_price' => '900.00', 'type_stock' => 'Express', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $orderId;
}

it('gives a non-admin no delete button and refuses every delete route on the server', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $entry = Staff::dataEntry();

    // the UI: no button on the list or the form, and no link to the trash
    expect(Props::of(actingAs($entry)->get('/manage/storefronts/1/products'))['can_delete'] ?? null)->toBeFalse()
        ->and(Props::of(actingAs($entry)->get("/manage/storefronts/1/products/{$id}/edit"))['can_delete'] ?? null)->toBeFalse()
        ->and(Props::of(actingAs(Staff::admin())->get('/manage/storefronts/1/products'))['can_delete'] ?? null)->toBeTrue();

    // the server: the single delete, the bulk delete and restore, the trash, a restore, a permanent delete
    actingAs($entry)->delete("/manage/storefronts/1/products/{$id}")->assertForbidden();
    actingAs($entry)->post('/manage/storefronts/1/products/bulk', ['action' => 'archive', 'ids' => [$id]])->assertForbidden();
    actingAs($entry)->get('/manage/storefronts/1/products/trash')->assertForbidden();
    DB::table('catalog_products')->where('id', $id)->update(['deleted_at' => now()]);
    actingAs($entry)->post('/manage/storefronts/1/products/bulk', ['action' => 'restore', 'ids' => [$id]])->assertForbidden();
    actingAs($entry)->post("/manage/storefronts/1/products/{$id}/restore")->assertForbidden();
    actingAs($entry)->delete("/manage/storefronts/1/products/{$id}/purge")->assertForbidden();

    // nothing moved: still in the trash, still in the table
    expect(DB::table('catalog_products')->where('id', $id)->whereNotNull('deleted_at')->exists())->toBeTrue();
    // and the other roles' daily work is untouched: data-entry still activates from the list
    actingAs($entry)->post('/manage/storefronts/1/products/bulk', ['action' => 'activate', 'ids' => [deletable()]])->assertRedirect();
});

it('deletes one product from both shops: gone from the API, 410 through the map, out of the sitemap, IndexNow told, logged', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $bf = bfCode();
    expect(shopAnswers('watchizer', $id))->toBe(200)->and(shopAnswers($bf, $id))->toBe(200);
    DB::table('indexnow_queue')->delete();

    actingAs(Staff::admin())->delete("/manage/storefronts/1/products/{$id}")->assertRedirect();

    expect(shopAnswers('watchizer', $id))->toBe(404)->and(shopAnswers($bf, $id))->toBe(404)
        ->and(mapFor($id))->toBe(['to' => null, 'status' => 410]);
    $xml = (string) get(Shops::api('brandfashion').'/sitemaps/en.xml')->assertOk()->getContent();
    expect($xml)->not->toContain('/product/4b-test-'.$id.'<');
    $queued = DB::table('indexnow_queue')->whereNull('sent_at')->pluck('url')->all();
    expect(array_filter($queued, fn ($u) => str_ends_with(T::str($u), '/product/4b-test-'.$id)))->not->toBe([]);
    $log = T::row(DB::table(ActivityLog::TABLE)->where('subject_type', 'catalog_products')->where('subject_id', $id)->orderByDesc('id')->first());
    expect($log->action)->toBe(ActivityLog::DELETED)->and($log->user_id)->not->toBeNull();
});

it('restores a deleted product exactly as it was: back on both shops, switched on again, no 410, IndexNow told, logged', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $off = deletable();
    DB::table('catalog_products')->where('id', $off)->update(['is_active' => 0]);
    $admin = Staff::admin();
    actingAs($admin)->post('/manage/storefronts/1/products/bulk', ['action' => 'archive', 'ids' => [$id, $off]])->assertRedirect();
    DB::table('indexnow_queue')->delete();

    actingAs($admin)->get('/manage/storefronts/1/products/trash')->assertOk();
    actingAs($admin)->post("/manage/storefronts/1/products/{$id}/restore")->assertRedirect();
    actingAs($admin)->post('/manage/storefronts/1/products/bulk', ['action' => 'restore', 'ids' => [$off]])->assertRedirect();

    expect(DB::table('catalog_products')->where('id', $id)->value('is_active'))->toEqual(1)
        // a product switched off before its delete comes back switched off
        ->and(DB::table('catalog_products')->where('id', $off)->value('is_active'))->toEqual(0)
        ->and(DB::table('catalog_products')->whereIn('id', [$id, $off])->whereNotNull('deleted_at')->count())->toBe(0)
        ->and(shopAnswers('watchizer', $id))->toBe(200)->and(shopAnswers(bfCode(), $id))->toBe(200)
        ->and(mapFor($id))->toBeNull();
    // back in the sitemap (so the "out of the sitemap" check of the delete test reads a list that has products)
    expect((string) get(Shops::api('brandfashion').'/sitemaps/en.xml')->assertOk()->getContent())->toContain('/product/4b-test-'.$id.'<');
    expect(DB::table('indexnow_queue')->where('reason', 'product restored')->count())->toBeGreaterThan(0)
        ->and(DB::table(ActivityLog::TABLE)->where('subject_id', $id)->where('action', ActivityLog::RESTORED)->exists())->toBeTrue();
});

it('bulk-deletes the selection, and every product is logged', function () {
    CatalogFixture::assumeSwitched();
    $ids = [deletable(), deletable(), deletable()];

    actingAs(Staff::admin())->post('/manage/storefronts/1/products/bulk', ['action' => 'archive', 'ids' => $ids])->assertRedirect();

    expect(DB::table('catalog_products')->whereIn('id', $ids)->whereNotNull('deleted_at')->count())->toBe(3)
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'catalog_products')->whereIn('subject_id', $ids)
            ->where('action', ActivityLog::DELETED)->where('context', ActivityLog::CONTEXT_BULK)->count())->toBe(3);
    foreach ($ids as $id) {
        expect(shopAnswers('watchizer', $id))->toBe(404);
    }
});

it('refuses a permanent delete for a product that has been in an order, and leaves the order exactly as it was', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $order = orderWith($id);
    $before = DB::table('order_items')->where('order_id', $order)->get()->map(fn ($r) => (array) $r)->all();
    $admin = Staff::admin();
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}")->assertRedirect();

    expect(ProductTrash::blockers($id))->toHaveKey('order_items');
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}/purge")->assertSessionHasErrors('purge');

    expect(DB::table('catalog_products')->where('id', $id)->exists())->toBeTrue()
        ->and(DB::table('order_items')->where('order_id', $order)->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and(DB::table('orders')->where('id', $order)->value('status'))->toBe('completed');
    // the order's product is still readable by the order screens (the row stays, in the trash)
    actingAs($admin)->get("/manage/orders/{$order}")->assertOk();
});

it('deletes for good a product nothing points at - from the trash only - and logs it', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $admin = Staff::admin();

    // not from the list: a live product must go to the trash first
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}/purge")->assertSessionHasErrors('purge');
    expect(DB::table('catalog_products')->where('id', $id)->exists())->toBeTrue();

    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}")->assertRedirect();
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}/purge")->assertSessionHasNoErrors();

    expect(DB::table('catalog_products')->where('id', $id)->exists())->toBeFalse()
        ->and(DB::table('storefront_product')->where('product_id', $id)->exists())->toBeFalse()
        ->and(mapFor($id))->toBe(['to' => null, 'status' => 410]);
    $log = T::row(DB::table(ActivityLog::TABLE)->where('subject_id', $id)->where('subject_type', 'catalog_products')->orderByDesc('id')->first());
    expect(T::str($log->changes))->toContain('permanently_deleted');
});

it('keeps both guards on a permanent delete: the screen names the orders, and the trash itself refuses as well', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $order = orderWith($id);
    $before = DB::table('order_items')->where('order_id', $order)->get()->map(fn ($r) => (array) $r)->all();
    $admin = Staff::admin();
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}")->assertRedirect();

    // the screen's guard: the refusal says WHY (the orders), not the generic "could not delete"
    actingAs($admin)->delete("/manage/storefronts/1/products/{$id}/purge")
        ->assertSessionHasErrors(['purge' => ManageText::t('products.purge_in_orders', 'لا يُحذف نهائيًا: المنتج موجود في طلبات. يبقى في سلة المحذوفات.')]);
    // the domain's own guard, for any other caller: it throws and writes nothing
    expect(fn () => app(ProductTrash::class)->purge($id))->toThrow(RuntimeException::class, 'held: ');

    expect(DB::table('catalog_products')->where('id', $id)->exists())->toBeTrue()
        ->and(DB::table('storefront_product')->where('product_id', $id)->exists())->toBeTrue()
        ->and(DB::table('order_items')->where('order_id', $order)->get()->map(fn ($r) => (array) $r)->all())->toBe($before);
});

it('answers 410 for a deleted product even when one live product carries its model code (no 301 to the twin)', function () {
    CatalogFixture::assumeSwitched();
    $id = deletable();
    $bf = CatalogFixture::secondStorefront();
    // a live twin on Brand Fashion with the model code the deleted product's address names ("4b-test-<id>" -> TEST<id>)
    $twin = CatalogFixture::product('watch', 900.0);
    CatalogFixture::onStorefront($twin, true, $bf);
    DB::table('catalog_products')->where('id', $twin)->update(['model_number' => 'TEST'.$id]);

    actingAs(Staff::admin())->delete("/manage/storefronts/1/products/{$id}")->assertRedirect();

    // the deleted product's own address: gone (Michael, 12 Dec: "Its page answers 410")
    expect(mapFor($id))->toBe(['to' => null, 'status' => 410]);
    // an address nothing holds that names the same code still reaches the one live product (the 11 Dec rule, unchanged)
    $old = getJson(Shops::api('brandfashion').'/api/v2/brandfashion/redirect?path='.rawurlencode('/product/old-name-test-'.$id));
    expect(T::arr($old->json('data')))->toBe(['to' => '/product/4b-test-'.$twin, 'status' => 301]);

    // restored: its page is back, no 410
    actingAs(Staff::admin())->post("/manage/storefronts/1/products/{$id}/restore")->assertRedirect();
    expect(mapFor($id))->toBeNull();
});
