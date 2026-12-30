<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Gifts\GiftOffer;
use App\Domain\Gifts\GiftOfferWriter;
use App\Models\Storefront\Storefront;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /manage/storefronts/{storefront}/gift-offer - THE GIFT OFFER page (release 29 Dec 2026, part C): "a watch above this
 * price, choose one free perfume". One offer per shop, for the entry team and administrators (`manage-gift-offer`).
 */
final class GiftOfferController
{
    public function __construct(private readonly GiftOfferWriter $writer) {}

    public function index(Storefront $storefront): Response
    {
        $sf = (int) $storefront->id;
        $shops = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $shops[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }
        $settings = GiftOffer::settings($sf);

        return Inertia::render('Manage/GiftOffer/Index', [
            'storefront' => ['id' => $sf, 'name' => (string) $storefront->name],
            'storefronts' => $shops,
            'offer' => [
                'is_active' => $settings['is_active'],
                'starts_at' => CairoTime::toInput($settings['starts_at']) ?? '',
                'ends_at' => CairoTime::toInput($settings['ends_at']) ?? '',
                'threshold' => $settings['threshold'],
                'stock_mode' => $settings['stock_mode'],
                'products' => $settings['product_ids'],
            ] + $settings['texts'],
            // what a shopper sees at this moment: live or not, and how many of the perfumes can be given now
            'now' => [
                'live' => GiftOffer::live($settings),
                'available' => count(GiftOffer::perfumes($sf, $settings['product_ids'], $settings['stock_mode'])),
            ],
            'max' => GiftOffer::MAX_PERFUMES,
        ]);
    }

    public function update(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate(GiftOfferWriter::rules()));
        $asked = [];
        foreach (Coerce::arr($data['products'] ?? []) as $id) {
            $asked[] = Coerce::int($id);
        }
        $products = GiftOfferWriter::perfumesOf((int) $storefront->id, $asked);
        if (count($products) !== count(array_unique($asked))) {
            return back()->withErrors(['products' => ManageText::t('gift_offer.not_perfume', 'أحد المنتجات المختارة ليس عطرًا في هذا المتجر. أزله ثم احفظ.')]);
        }
        if (Coerce::bool($data['is_active'] ?? false) && $products === []) {
            return back()->withErrors(['products' => ManageText::t('gift_offer.pick_one', 'اختر عطرًا واحدًا على الأقل قبل تشغيل العرض.')]);
        }
        $this->writer->save((int) $storefront->id, $data, $products, Coerce::nint($request->user()?->getAuthIdentifier()));

        return back()->with('status', ManageText::t('gift_offer.saved', 'تم حفظ عرض الهدية.'));
    }
}
