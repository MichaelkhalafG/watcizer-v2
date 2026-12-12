<?php

namespace App\Http\Controllers\Manage;

use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Domain\Catalog\BrandVisibilityWriter;
use App\Models\User;
use App\Storefront\BrandsOff;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE BRAND SWITCH PER SHOP (Michael, 12 Dec 2026): "Shown on Watchizer" / "Shown on Brand Fashion" on the brands screen
 * (/manage/lookups/brands). One switch changes one shop ({@see BrandVisibilityWriter}); the route carries that shop, so
 * the storefront scope is checked against IT - a user who may work on one shop only cannot switch the other.
 */
final class BrandVisibilityController
{
    public function __construct(private readonly BrandVisibilityWriter $writer) {}

    public function update(Request $request, int $brand, int $storefront): RedirectResponse
    {
        $request->validate(['shown' => ['required', 'boolean']]);
        abort_if(! DB::table('catalog_brands')->where('id', $brand)->exists(), 404);
        abort_if(! DB::table('storefronts')->where('id', $storefront)->exists(), 404);
        $user = $request->user();
        abort_if(! $user instanceof User || ! app(Roles::class)->can($user, Role::MANAGE_CATALOG, $storefront), 404);

        $shown = $request->boolean('shown');
        $this->writer->set($brand, $storefront, $shown, Coerce::nint($user->getAuthIdentifier()));
        $shop = Coerce::str(DB::table('storefronts')->where('id', $storefront)->value('name'));

        return back()->with('status', $shown
            ? ManageText::t('lookups.brand_shown_on', 'العلامة تظهر الآن على :shop.', ['shop' => $shop])
            : ManageText::t('lookups.brand_hidden_on', 'العلامة مخفية الآن على :shop: منتجاتها وصفحاتها وشعارها وبانراتها لا تظهر هناك.', ['shop' => $shop]));
    }

    /**
     * What the brands screen draws for the switches: the shops (and whether this user may switch each), the brands off
     * per shop, and per shop with a brand off, the banners that cannot be tied to a brand (for the team to check).
     *
     * @return array{shops: list<array{id: int, code: string, name: string, can: bool}>, off: array<int, list<int>>, untied: array<int, list<array{id: int, placement: string, image: string, link: ?string}>>}
     */
    public static function props(?User $user): array
    {
        $shops = [];
        $off = [];
        $untied = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'code', 'name']) as $sf) {
            $id = Row::int($sf, 'id');
            $shops[] = [
                'id' => $id, 'code' => Row::str($sf, 'code'), 'name' => Row::str($sf, 'name'),
                'can' => $user !== null && app(Roles::class)->can($user, Role::MANAGE_CATALOG, $id),
            ];
            $ids = BrandsOff::ids($id);
            if ($ids !== []) {
                $off[$id] = $ids;
                $untied[$id] = BrandsOff::untiedBanners($id);
            }
        }

        return ['shops' => $shops, 'off' => $off, 'untied' => $untied];
    }
}
