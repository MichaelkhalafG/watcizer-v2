<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Addons\AddonWriter;
use App\Models\Storefront\Storefront;
use App\Storefront\ImageUrl;
use App\Support\Coerce;
use App\Support\FullReplace;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /manage/storefronts/{storefront}/addons — CART ADD-ONS (the Christmas release, 2026-11-29). The team's page, per
 * shop, ADMIN ONLY (`manage-storefronts`: a price is money) and scoped to the shop like the other shop pages.
 *
 * Each add-on is something the cart offers for a fixed price, once per order: a name and a short line in both
 * languages, an image, the price in EGP, on/off, and its place in the list. Gift wrapping is the first; the deploy
 * creates none. What an add-on costs an order, and where it shows, is App\Domain\Addons\CartAddons.
 */
final class AddonController
{
    public function __construct(private readonly AddonWriter $writer) {}

    public function index(Storefront $storefront): Response
    {
        $sf = (int) $storefront->id;
        $addons = [];
        foreach (AddonWriter::all($sf) as $addon) {
            $addons[] = $addon + ['image_url' => $addon['image_path'] === null ? null : ImageUrl::srcFor($sf, $addon['image_path'])];
        }
        $shops = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $shops[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }

        return Inertia::render('Manage/Addons/Index', [
            'storefront' => ['id' => $sf, 'name' => (string) $storefront->name, 'currency' => (string) $storefront->currency],
            'storefronts' => $shops,
            'addons' => $addons,
        ]);
    }

    public function store(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate(AddonWriter::rules()));
        $this->writer->create((int) $storefront->id, $data, Coerce::nint($request->user()?->getAuthIdentifier()));

        return back()->with('status', ManageText::t('addons.created', 'تمت إضافة الإضافة. تظهر في السلة الآن إن كانت مفعّلة.'));
    }

    public function update(Request $request, Storefront $storefront, int $addon): RedirectResponse
    {
        // A PUT replaces the row: a form that left a field out would blank it (FullReplace).
        FullReplace::assert($request, ManageText::t('addons.record', 'إضافة السلة'), 'name_ar');
        $data = Coerce::arr($request->validate(AddonWriter::rules()));
        abort_unless($this->writer->update((int) $storefront->id, $addon, $data, Coerce::nint($request->user()?->getAuthIdentifier())), 404);

        return back()->with('status', ManageText::t('addons.saved', 'تم حفظ الإضافة.'));
    }

    public function destroy(Storefront $storefront, int $addon): RedirectResponse
    {
        abort_unless($this->writer->delete((int) $storefront->id, $addon), 404);

        return back()->with('status', ManageText::t('addons.deleted', 'حُذفت الإضافة. الطلبات السابقة تحتفظ بها كما كانت.'));
    }
}
