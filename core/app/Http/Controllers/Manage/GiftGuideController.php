<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Gifts\GiftGuide;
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
 * /manage/storefronts/{storefront}/gift-guide — THE GIFT GUIDE (the Christmas release, 2026-11-29). The team's page,
 * per shop, on the CONTENT permission (`manage-legacy-content`: data-entry uses it, like banners and the home rails)
 * and scoped to the shop.
 *
 *  • the guide's TILES: a title in both languages, a picture, a link inside the shop, the order, on/off;
 *  • the GIFT PICKS: the products that carry the "Gift pick" tag and their page's badge - searched and picked, never
 *    an id typed by hand.
 *
 * The shops show both only while a season is on; what they read is App\Domain\Gifts\GiftGuide.
 */
final class GiftGuideController
{
    public function __construct(private readonly GiftGuide $guide) {}

    public function index(Storefront $storefront): Response
    {
        $sf = (int) $storefront->id;
        $tiles = [];
        foreach (GiftGuide::tiles($sf) as $tile) {
            $tiles[] = $tile + ['image_url' => $tile['image_path'] === null ? null : ImageUrl::srcFor($sf, $tile['image_path'])];
        }
        $shops = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $shops[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }

        return Inertia::render('Manage/GiftGuide/Index', [
            'storefront' => ['id' => $sf, 'name' => (string) $storefront->name],
            'storefronts' => $shops,
            'tiles' => $tiles,
            'picks' => GiftGuide::picks($sf),
            'limits' => ['tiles' => GiftGuide::MAX_TILES, 'picks' => GiftGuide::MAX_PICKS],
        ]);
    }

    public function storeTile(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate(GiftGuide::tileRules(), self::messages()));
        if (count(GiftGuide::tiles((int) $storefront->id)) >= GiftGuide::MAX_TILES) {
            return back()->withErrors(['title_ar' => ManageText::t('gift_guide.too_many_tiles', 'بلغت أقصى عدد من البطاقات (:max). احذف واحدة أولًا.', ['max' => GiftGuide::MAX_TILES])]);
        }
        $this->guide->createTile((int) $storefront->id, $data, Coerce::nint($request->user()?->getAuthIdentifier()));

        return back()->with('status', ManageText::t('gift_guide.tile_created', 'تمت إضافة البطاقة.'));
    }

    public function updateTile(Request $request, Storefront $storefront, int $tile): RedirectResponse
    {
        FullReplace::assert($request, ManageText::t('gift_guide.record', 'بطاقة دليل الهدايا'), 'title_ar');
        $data = Coerce::arr($request->validate(GiftGuide::tileRules(), self::messages()));
        abort_unless($this->guide->updateTile((int) $storefront->id, $tile, $data, Coerce::nint($request->user()?->getAuthIdentifier())), 404);

        return back()->with('status', ManageText::t('gift_guide.tile_saved', 'تم حفظ البطاقة.'));
    }

    public function destroyTile(Storefront $storefront, int $tile): RedirectResponse
    {
        abort_unless($this->guide->deleteTile((int) $storefront->id, $tile), 404);

        return back()->with('status', ManageText::t('gift_guide.tile_deleted', 'حُذفت البطاقة.'));
    }

    public function picks(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate([
            'products' => ['present', 'array', 'max:'.GiftGuide::MAX_PICKS],
            'products.*' => ['integer', 'min:1'],
        ]));
        $ids = [];
        foreach (Coerce::arr($data['products'] ?? []) as $id) {
            $ids[] = Coerce::int($id);
        }
        $kept = $this->guide->setPicks((int) $storefront->id, $ids);

        return back()->with('status', ManageText::t('gift_guide.picks_saved', 'تم حفظ اختيارات الهدايا (:count منتج).', ['count' => count($kept)]));
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        return ['link.regex' => ManageText::t('gift_guide.link_inside_shop', 'الرابط يجب أن يكون داخل المتجر ويبدأ بـ / مثل ‎/category/watches.')];
    }
}
