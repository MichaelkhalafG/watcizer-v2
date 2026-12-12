<?php

namespace App\Http\Controllers\Manage;

use App\Domain\Access\Role;
use App\Domain\Activity\ActivityLog;
use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Campaigns\Campaigns;
use App\Domain\Campaigns\CampaignWriter;
use App\Models\Storefront\Storefront;
use App\Storefront\StorefrontCache;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Timed campaigns — Hot Deals and Flash Sale — for one storefront (the twelve updates, Part 2.1, 2026-11-05).
 *
 * ONE page, as the brief asks: the list of this storefront's campaigns and the form for one, with
 * exactly the five things a campaign has — a name, a presentation, a product selection, a start and
 * an end, and the active toggle. Everything the storefront then shows (the slider, the page, the
 * countdown, the header switch, the progress bar) follows from those five; there is nothing else to
 * configure and so nothing else to get wrong.
 *
 * The rules live in {@see CampaignWriter}; this controller turns each refusal into a sentence ON the
 * field that caused it (AGENTS §2.27), logs every write, and flushes the storefront so a save is on
 * the site at once. Same ability and scope as the banners and the home rails: it decides what one
 * storefront's home page shows.
 */
final class CampaignController
{
    public function __construct(private readonly StorefrontCache $cache) {}

    public function index(Storefront $storefront): Response
    {
        $rows = [];
        foreach (
            DB::table('storefront_campaigns')->where('storefront_id', $storefront->id)
                ->orderByDesc('starts_at')->orderByDesc('id')->get() as $raw
        ) {
            $row = Row::cast($raw);
            $id = Row::int($row, 'id');
            $active = Row::bool($row, 'is_active');
            $startsAt = Row::str($row, 'starts_at');
            $endsAt = Row::str($row, 'ends_at');
            $progress = Campaigns::progress(['id' => $id, 'ends_at' => $endsAt]);

            $rows[] = [
                'id' => $id,
                'name' => Row::str($row, 'name'),
                'presentation' => Row::str($row, 'presentation'),
                // `datetime-local` form: what the two inputs read and write, in CAIRO time (Michael, 6 Dec 2026:
                // stored UTC, shown and typed in Africa/Cairo - CairoTime; saving unchanged keeps the time)
                'starts_at' => CairoTime::toInput($startsAt) ?? '',
                'ends_at' => CairoTime::toInput($endsAt) ?? '',
                'is_active' => $active,
                'state' => Campaigns::state($active, $startsAt, $endsAt),
                'product_ids' => Campaigns::productIds($id),
                // the campaign prices (2026-11-10): product id → {mode, value}
                'prices' => (object) CampaignWriter::prices($id),
                // The REAL numbers behind the storefront's bar, for the team (2026-11-10: from each product's LAST
                // RESTOCK): how many products have one, the units on the shelf right after it, how many sold since.
                'recorded' => count($progress),
                'started_units' => array_sum(array_column($progress, 'start')),
                'sold_units' => array_sum(array_column($progress, 'sold')),
                'activated_at' => Row::nstr($row, 'activated_at'),
            ];
        }

        return Inertia::render('Manage/Campaigns/Index', [
            'storefront' => ['id' => $storefront->id, 'code' => $storefront->code, 'name' => $storefront->name],
            'storefronts' => self::storefrontOptions(),
            'campaigns' => $rows,
            'presentations' => Campaigns::PRESENTATIONS,
            'max_products' => Campaigns::MAX_PRODUCTS,
            // CAIRO's clock (6 Dec 2026), so "starts now" on the form means now in the time zone the team types in
            'now' => Carbon::now(CairoTime::ZONE)->format('Y-m-d\TH:i'),
            'timezone' => CairoTime::ZONE,
            // the purchase price and the margin show only to whom the product form shows cost (MANAGE_CATALOG)
            'can_see_cost' => Gate::allows(Role::MANAGE_CATALOG),
            'confirm_percent' => CampaignPrices::CONFIRM_PERCENT,
            'max_percent' => CampaignPrices::MAX_PERCENT,
        ]);
    }

    /**
     * GET campaigns/price-facts?ids=1,2 — what the campaign prices table computes from, per product of this storefront:
     * the name, the code, the normal price, the valid sale, the current price, and the purchase price only for
     * MANAGE_CATALOG (null otherwise).
     */
    public function priceFacts(Request $request, Storefront $storefront): JsonResponse
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', Coerce::str($request->input('ids')))), fn (int $id): bool => $id > 0)));
        $ids = array_slice($ids, 0, Campaigns::MAX_PRODUCTS);
        $cost = Gate::allows(Role::MANAGE_CATALOG);
        $out = [];
        if ($ids !== []) {
            foreach (DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
                ->leftJoin('catalog_product_translations as ta', function (JoinClause $j): void {
                    $j->on('ta.product_id', '=', 'p.id')->where('ta.locale', '=', 'ar');
                })
                ->leftJoin('catalog_product_translations as te', function (JoinClause $j): void {
                    $j->on('te.product_id', '=', 'p.id')->where('te.locale', '=', 'en');
                })
                ->where('sp.storefront_id', $storefront->id)->whereIn('sp.product_id', $ids)
                ->get(['sp.product_id', 'sp.effective_price', 'sp.effective_sale_price', 'p.purchase_price', 'p.wa_code', 'ta.title as title_ar', 'te.title as title_en']) as $raw) {
                $row = Row::cast($raw);
                $price = (float) Row::money($row, 'effective_price');
                $sale = Row::nmoney($row, 'effective_sale_price') === null ? null : (float) Row::money($row, 'effective_sale_price');
                $current = CampaignPrices::current($price, $sale);
                $out[(string) Row::int($row, 'product_id')] = [
                    // in the dashboard's language (2026-11-19), the other one when it has none
                    'title' => (app()->getLocale() === 'en' ? (Row::nstr($row, 'title_en') ?? Row::nstr($row, 'title_ar')) : (Row::nstr($row, 'title_ar') ?? Row::nstr($row, 'title_en'))) ?? '#'.Row::int($row, 'product_id'),
                    'code' => Row::nstr($row, 'wa_code'),
                    'selling' => $price,
                    'sale' => $current < $price ? $current : null,
                    'current' => $current,
                    'purchase' => $cost ? (float) Row::money($row, 'purchase_price') : null,
                ];
            }
        }

        return response()->json(['data' => (object) $out]);
    }

    public function store(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = $this->validated($request);
        $id = self::write(fn (): int => CampaignWriter::create($storefront->id, $data, Coerce::nint($request->user()?->getAuthIdentifier())), $storefront->id, null, $data);

        $after = self::logFields($id);
        ActivityLog::record('storefront_campaigns', $id, ActivityLog::CREATED, [], $after, label: Coerce::nstr($after['name'] ?? null), storefrontId: $storefront->id);
        $this->cache->flush((int) $storefront->id);

        return back()->with('status', ManageText::t('campaigns.saved', 'تم حفظ الحملة.'));
    }

    public function update(Request $request, Storefront $storefront, int $campaign): RedirectResponse
    {
        self::requireCampaign($storefront->id, $campaign);
        $data = $this->validated($request);
        $before = self::logFields($campaign);

        self::write(function () use ($storefront, $campaign, $data, $request): int {
            CampaignWriter::update($storefront->id, $campaign, $data, Coerce::nint($request->user()?->getAuthIdentifier()));

            return $campaign;
        }, $storefront->id, $campaign, $data);

        $after = self::logFields($campaign);
        ActivityLog::record('storefront_campaigns', $campaign, ActivityLog::UPDATED, $before, $after, label: Coerce::nstr($after['name'] ?? null), storefrontId: $storefront->id);
        $this->cache->flush((int) $storefront->id);

        return back()->with('status', ManageText::t('campaigns.saved', 'تم حفظ الحملة.'));
    }

    public function destroy(Storefront $storefront, int $campaign): RedirectResponse
    {
        self::requireCampaign($storefront->id, $campaign);
        $before = self::logFields($campaign);

        CampaignWriter::delete($storefront->id, $campaign);

        ActivityLog::record('storefront_campaigns', $campaign, ActivityLog::DELETED, $before, [], label: Coerce::nstr($before['name'] ?? null), storefrontId: $storefront->id);
        $this->cache->flush((int) $storefront->id);

        return back()->with('status', ManageText::t('campaigns.deleted', 'تم حذف الحملة.'));
    }

    /**
     * Run a write and turn the writer's refusal into the sentence for the field it names.
     *
     * @param  callable(): int  $write
     * @param  array{name: string, presentation: string, starts_at: string, ends_at: string, is_active: bool, product_ids: list<int>, prices?: array<int, array{mode: string, value: float}>, confirm_prices: bool}  $data
     */
    private static function write(callable $write, int $storefrontId, ?int $campaignId, array $data): int
    {
        try {
            return $write();
        } catch (InvalidArgumentException $e) {
            // the campaign prices' refusals and their confirmation name the product (CampaignWriter::assertPrices)
            if (str_starts_with($e->getMessage(), 'prices.')) {
                throw ValidationException::withMessages(self::priceErrors($e->getMessage()));
            }
            // a refusal that names products (2026-11-19): a short sentence with the count, and the names as a list the page
            // shows five of, with "show all" — never a wall of names
            if (str_starts_with($e->getMessage(), 'product_ids.placed:')) {
                $ids = self::idsIn(substr($e->getMessage(), strlen('product_ids.placed:')));
                throw ValidationException::withMessages([
                    'product_ids' => ManageText::t('campaigns.error_products_placed_n', 'منتجات غير معروضة في هذا المتجر أو محذوفة (:count). أزلها من القائمة ثم احفظ.', ['count' => count($ids)]),
                    'product_ids_names' => self::namesJson($ids),
                ]);
            }
            $other = $e->getMessage() === 'overlap'
                ? CampaignWriter::overlapping($storefrontId, $campaignId, $data['presentation'], $data['starts_at'], $data['ends_at'])
                : null;

            throw ValidationException::withMessages(match ($e->getMessage()) {
                'name' => ['name' => ManageText::t('campaigns.error_name', 'اكتب اسمًا للحملة.')],
                'presentation' => ['presentation' => ManageText::t('campaigns.error_presentation', 'اختر شكل العرض: عروض ساخنة أو تخفيضات خاطفة.')],
                'ends_at' => ['ends_at' => ManageText::t('campaigns.error_window', 'يجب أن تكون النهاية بعد البداية.')],
                'product_ids' => ['product_ids' => ManageText::t('campaigns.error_products', 'اختر من منتج واحد إلى :max منتج، بلا تكرار.', ['max' => Campaigns::MAX_PRODUCTS])],
                'product_ids.placed' => ['product_ids' => ManageText::t('campaigns.error_products_placed', 'أحد المنتجات المختارة غير معروض على هذا المتجر أو حُذف. أزله من القائمة.')],
                'overlap' => ['starts_at' => ManageText::t(
                    'campaigns.error_overlap',
                    'تتداخل هذه الفترة مع حملة مفعّلة من الشكل نفسه: «:name». لا يمكن أن تعمل حملتان من الشكل نفسه في وقت واحد — غيّر التاريخين أو أوقف الأخرى.',
                    ['name' => $other ?? '—'],
                )],
                default => ['name' => ManageText::t('campaigns.error_invalid', 'هذه الحملة غير صالحة.')],
            });
        }
    }

    /** @return array<string, string> */
    private static function priceErrors(string $code): array
    {
        [$rule, $ids] = array_pad(explode(':', substr($code, strlen('prices.')), 2), 2, '');
        $first = explode(',', $ids)[0];

        return match ($rule) {
            // the count and the names as a list (2026-11-19); it was every product id in one line
            'confirm' => [
                'confirm_prices' => ManageText::t(
                    'campaigns.price_confirm_n',
                    'أسعار جديدة أو معدّلة أقل من سعر الشراء أو بخصم إضافي أكثر من :pct% (:count). راجعها ثم أكّد الحفظ.',
                    ['pct' => (int) CampaignPrices::CONFIRM_PERCENT, 'count' => count(self::idsIn($ids))],
                ),
                'confirm_prices_names' => self::namesJson(self::idsIn($ids)),
            ],
            'not_lower' => ["prices.{$first}" => ManageText::t('campaigns.price_not_lower', 'سعر الحملة يجب أن يكون أقل من السعر الحالي للمنتج.')],
            'value' => ["prices.{$first}" => ManageText::t('campaigns.price_value', 'القيمة أكبر من صفر؛ والنسبة الإضافية حتى :max%.', ['max' => (int) CampaignPrices::MAX_PERCENT])],
            'mode' => ["prices.{$first}" => ManageText::t('campaigns.price_mode', 'اختر: سعر الحملة أو نسبة خصم إضافية.')],
            default => ["prices.{$first}" => ManageText::t('campaigns.price_product', 'هذا المنتج ليس ضمن منتجات الحملة.')],
        };
    }

    /** @return list<int> */
    private static function idsIn(string $csv): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $csv)), fn (int $id): bool => $id > 0));
    }

    /**
     * The products' names in the dashboard's language, in the order given, as a JSON list for the page's name list
     * (the first five and "show all"). A product with no name is "#id".
     *
     * @param  list<int>  $ids
     */
    private static function namesJson(array $ids): string
    {
        $titles = [];
        if ($ids !== []) {
            $first = app()->getLocale() === 'en' ? 'en' : 'ar';
            foreach (DB::table('catalog_product_translations')->whereIn('product_id', $ids)->whereIn('locale', ['ar', 'en'])
                ->get(['product_id', 'locale', 'title']) as $raw) {
                $id = Row::int($raw, 'product_id');
                $title = trim(Row::nstr($raw, 'title') ?? '');
                if ($title !== '' && (! isset($titles[$id]) || Row::str($raw, 'locale') === $first)) {
                    $titles[$id] = $title;
                }
            }
        }

        return (string) json_encode(array_map(fn (int $id): string => $titles[$id] ?? '#'.$id, $ids), JSON_UNESCAPED_UNICODE);
    }

    /** @return array{name: string, presentation: string, starts_at: string, ends_at: string, is_active: bool, product_ids: list<int>, prices?: array<int, array{mode: string, value: float}>, confirm_prices: bool} */
    private function validated(Request $request): array
    {
        $data = Coerce::arr($request->validate([
            'name' => ['required', 'string', 'max:120'],
            'presentation' => ['required', 'string', Rule::in(Campaigns::PRESENTATIONS)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'is_active' => ['required', 'boolean'],
            'product_ids' => ['required', 'array', 'min:1', 'max:'.Campaigns::MAX_PRODUCTS],
            'product_ids.*' => ['integer', 'min:1', 'distinct'],
            'prices' => ['nullable', 'array'],
            'prices.*.mode' => ['required', 'string', Rule::in(CampaignPrices::MODES)],
            'prices.*.value' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'confirm_prices' => ['nullable', 'boolean'],
        ], [
            'ends_at.after' => ManageText::t('campaigns.error_window', 'يجب أن تكون النهاية بعد البداية.'),
        ]));

        $ids = [];
        foreach (Coerce::arr($data['product_ids'] ?? []) as $id) {
            $ids[] = Coerce::int($id);
        }
        $prices = [];
        foreach (Coerce::arr($data['prices'] ?? []) as $productId => $rule) {
            $rule = Coerce::arr($rule);
            $prices[Coerce::int($productId)] = ['mode' => Coerce::str($rule['mode'] ?? ''), 'value' => Coerce::float($rule['value'] ?? 0)];
        }

        return [
            'name' => Coerce::str($data['name'] ?? null),
            'presentation' => Coerce::str($data['presentation'] ?? null),
            // Typed in CAIRO, stored on the app clock (UTC on production) - Michael, 6 Dec 2026 - seconds dropped: the
            // form has none and a countdown that ends at :37 seconds would only ever be an accident.
            'starts_at' => self::stored(Coerce::str($data['starts_at'] ?? null)),
            'ends_at' => self::stored(Coerce::str($data['ends_at'] ?? null)),
            'is_active' => (bool) ($data['is_active'] ?? false),
            'product_ids' => $ids,
            'confirm_prices' => (bool) ($data['confirm_prices'] ?? false),
        ] + ($request->exists('prices') ? ['prices' => $prices] : []);   // absent = the prices stay as they are; empty = none
    }

    /** A typed Cairo time ('Y-m-d\TH:i') on the stored clock, seconds dropped; validation has already read it as a date. */
    private static function stored(string $cairo): string
    {
        $at = CairoTime::fromInput($cairo) ?? Carbon::parse($cairo)->format('Y-m-d H:i:s');

        return substr($at, 0, 16).':00';
    }

    private static function requireCampaign(int $storefrontId, int $campaignId): void
    {
        abort_unless(DB::table('storefront_campaigns')->where('storefront_id', $storefrontId)->where('id', $campaignId)->exists(), 404);
    }

    /**
     * What the activity log compares: the five things a campaign is.
     *
     * @return array<string, mixed>
     */
    private static function logFields(int $campaignId): array
    {
        $raw = DB::table('storefront_campaigns')->where('id', $campaignId)->first(['name', 'presentation', 'starts_at', 'ends_at', 'is_active']);
        if (! is_object($raw)) {
            return [];
        }

        return [
            'name' => Row::str($raw, 'name'),
            'presentation' => Row::str($raw, 'presentation'),
            'starts_at' => Row::str($raw, 'starts_at'),
            'ends_at' => Row::str($raw, 'ends_at'),
            'is_active' => Row::bool($raw, 'is_active'),
            'product_ids' => Campaigns::productIds($campaignId),
            // the campaign prices set and changed land in the activity log with who did it (2026-11-10)
            'prices' => CampaignWriter::prices($campaignId),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function storefrontOptions(): array
    {
        $out = [];
        foreach (Storefront::query()->where('is_active', true)->orderBy('id')->get(['id', 'name']) as $storefront) {
            $out[] = ['value' => (string) Coerce::int($storefront->getAttribute('id')), 'label' => Coerce::str($storefront->getAttribute('name'))];
        }

        return $out;
    }
}
