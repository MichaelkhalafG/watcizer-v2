<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Seasons\Seasons;
use App\Models\Storefront\Storefront;
use App\Support\Coerce;
use App\Support\ManageText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * /manage/seasons — THE SEASONS PAGE (the Christmas release, 2026-11-29). DEVELOPER ONLY (`manage-seasons`, which no
 * administrator holds): every route here answers anybody else 403.
 *
 * One card per active shop: the season chosen for it (`none`, or a season of {@see Seasons::SEASONS}) and an optional
 * start and end, typed in Africa/Cairo, that switch it on and off by themselves. The page says what is ON RIGHT NOW,
 * which is what the shops are told. A save flushes the shop, so its pages follow within its page-cache check.
 */
final class SeasonController
{
    public function index(): Response
    {
        $shops = [];
        foreach (Storefront::query()->where('is_active', true)->orderBy('id')->get() as $storefront) {
            $id = (int) $storefront->id;
            $chosen = Seasons::chosen($id);
            $shops[] = [
                'id' => $id,
                'name' => (string) $storefront->name,
                'season' => $chosen['season'],
                'starts_at' => Seasons::toCairo($chosen['starts_at']),
                'ends_at' => Seasons::toCairo($chosen['ends_at']),
                'active' => Seasons::active($id),
            ];
        }
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $options = [['value' => Seasons::NONE, 'label' => ManageText::t('seasons.none', 'بدون موسم')]];
        foreach (Seasons::SEASONS as $code => $names) {
            $options[] = ['value' => $code, 'label' => $names[$locale]];
        }

        return Inertia::render('Manage/Seasons/Index', [
            'shops' => $shops,
            'options' => $options,
            'timezone' => Seasons::TIMEZONE,
            'now' => Seasons::toCairo(now()->getTimestamp()),
        ]);
    }

    public function update(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate([
            'season' => ['required', 'string', Rule::in(Seasons::codes())],
            'starts_at' => ['present', 'nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['present', 'nullable', 'date_format:Y-m-d\TH:i'],
        ]));

        try {
            Seasons::save(
                (int) $storefront->id,
                Coerce::str($data['season']),
                Coerce::nstr($data['starts_at'] ?? null),
                Coerce::nstr($data['ends_at'] ?? null),
                Coerce::nint($request->user()?->getAuthIdentifier()),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'ends_at' => ManageText::t('seasons.end_before_start', 'نهاية الموسم يجب أن تكون بعد بدايته.'),
            ]);
        }

        return back()->with('status', ManageText::t('seasons.saved', 'تم حفظ موسم متجر :name.', ['name' => $storefront->name]));
    }
}
