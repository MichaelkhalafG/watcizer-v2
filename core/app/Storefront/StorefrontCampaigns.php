<?php

declare(strict_types=1);

namespace App\Storefront;

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Campaigns\Campaigns;
use App\Domain\Gifts\GiftOffer;
use App\Domain\Wheel\Wheel;
use App\Domain\Wheel\WheelPrizes;
use App\Support\Coerce;
use App\Support\Val;
use App\Transform\Row;
use Illuminate\Support\Carbon;

/**
 * The live timed campaigns of a storefront, as the storefront apps read them
 * (`GET /api/v2/{sf}/campaigns`, the twelve updates Part 2, 2026-11-05).
 *
 * One object per presentation — `hot_deals` and `flash_sale` — each `null` when no campaign of that
 * presentation is live at this instant, so the header's countdown, the home slider and the campaign
 * page all appear and disappear on the same answer:
 *
 *   now          the server's clock (ISO 8601 with offset) — the countdown counts against THIS, so a
 *                shopper's wrong clock cannot open a sale early or keep one open
 *   next_start_at  beside `now`, not inside a campaign: the next instant an active campaign of this
 *                storefront starts (either presentation), or null — whoever holds this answer drops it
 *                at that second and asks again (the follow-up of 2026-11-06)
 *   ends_at      the real end, the same form; the storefront closes the campaign at this instant
 *   count        the campaign's products this storefront shows
 *   max_discount the largest discount among them, as the cards print it — a fact, not a slogan
 *   cards        the first {@see self::SLIDER} for the home slider, v2 card rows in the team's order,
 *                each with `campaign` (below) or `campaign: null`
 *   page_ids     the campaign PAGE's first {@see self::SLIDER} product ids, in the page's own default order
 *                (discount high to low, then id): {@see self::pageOrder()}
 *   page_cards   the card rows of those that `cards` does not already carry (the same rows, never twice)
 *   page_count   `count` and the product GROUP cards among them (2 Jan 2027): what the campaign page draws. A group's
 *                card stands before the first of its products, id "g12", in `page_ids` too
 *   progress     product id → {start, sold, left, pct} for EVERY product that has a stock addition —
 *                the campaign page joins it to the listing's own cards (`products?campaign=…`)
 *
 * `campaign` on a card is real or absent ({@see Campaigns::progress()}): `start` the units on the shelf
 * right after the product's LAST RESTOCK, `sold` from the stock ledger since then, `left` the live stock,
 * `pct` = sold ÷ start (2026-11-10: from the last restock, no longer from the campaign's start).
 *
 * WHICH campaign is live is decided on every request (one indexed read), never from a cache: an ended
 * campaign must not be served for a second longer. What IS cached, for {@see self::TTL} seconds under
 * the storefront's version, is the heavy half — the cards and the ledger sums — so a sale shows on the
 * bar within a minute and a dashboard save (which flushes the storefront) shows at once.
 */
final class StorefrontCampaigns
{
    /** How many cards the home slider gets; the page reads the rest through the listing. */
    public const SLIDER = 12;

    public const TTL = 60;

    public function __construct(
        private readonly StorefrontContext $ctx,
        private readonly StorefrontCache $cache,
        private readonly ProductCards $cards,
        private readonly ProductGroups $groups,
    ) {}

    /** @return array<string, mixed> */
    public function build(?Carbon $at = null): array
    {
        $now = $at ?? now();
        $out = ['now' => $now->toIso8601String()];

        foreach (Campaigns::live($this->ctx->id(), $now) as $presentation => $campaign) {
            $heavy = $campaign === null ? null : $this->heavy($campaign);
            /*
             * A LIVE CAMPAIGN WITH NOTHING TO SHOW IS NOT SHOWN (item 40, decided 2026-11-05). A campaign inside its
             * dates whose products are all hidden, deleted or not this storefront's has `count` 0. Its home slider was
             * already left out for that, but the header switch, the Sale panel's entry and the campaign's page were
             * drawn from "a campaign is live" alone — a switch that led to a page with a countdown and no product.
             * It goes out as null, exactly as a campaign outside its dates does, so every surface treats the two the
             * same; the moment one of its products is showable again it is back, by itself.
             */
            $out[$presentation] = $campaign === null || $heavy === null || $heavy['count'] === 0 ? null : [
                'id' => $campaign['id'],
                'presentation' => $campaign['presentation'],
                'name' => $campaign['name'],
                'starts_at' => Carbon::parse($campaign['starts_at'])->toIso8601String(),
                'ends_at' => Carbon::parse($campaign['ends_at'])->toIso8601String(),
            ] + $heavy;
        }

        // The next scheduled START on this storefront, or null: a storefront app that holds this answer drops its
        // copy at that second, so a sale is on every page from its first second (Campaigns::nextStart).
        $next = Campaigns::nextStart($this->ctx->id(), $now);
        $out['next_start_at'] = $next === null ? null : Carbon::parse($next)->toIso8601String();

        // THE LIVE CAMPAIGN PRICES (2026-11-10): product id → its price object while a priced campaign is live. The
        // storefront apps hold this answer and drop it at the next start and at each end, so every price on a page
        // follows it to the second — a card from a page held since before the start or the end reads its price here.
        $out['prices'] = $this->prices($now);

        // The wheel's switch (2026-11-07) rides with the campaigns — the one answer every page already holds — so the
        // storefront's floating wheel button costs no request of its own and is in the server's HTML state. Read from
        // the resolved storefront row (no query); the dashboard's switch flushes that row.
        $wheel = Wheel::settingsFrom($this->ctx->storefront->getAttribute('settings'));
        // the round's key too (2026-11-08): the button says "your code" only for a spin of THIS round
        $out['wheel'] = ['enabled' => $wheel['enabled'], 'campaign' => $wheel['campaign'], 'colors' => $wheel['enabled'] ? $this->wheelColors() : []];

        // THE GIFT OFFER's badge (29 Dec 2026) rides the same way: the price a watch must be above, when it ends, its words.
        // Null while nothing is offered, so a card draws nothing.
        $out['gift_offer'] = GiftOffer::badge($this->ctx->id(), $this->cache, $now);

        return $out;
    }

    /**
     * The colours of the wheel's segments, in the order /spin draws them (WheelPrizes::segments — drawable prizes only),
     * for the floating button's small copy of the wheel (2026-11-13). Held a minute in the storefront's `campaign` slot;
     * the dashboard's wheel screens flush the storefront, so a recoloured prize reaches the button at once. Read only
     * while the wheel is on: a shop with it off pays no query.
     *
     * @return list<string>
     */
    private function wheelColors(): array
    {
        /** @var list<string> */
        return $this->cache->remember($this->ctx->id(), 'campaign', 'wheel-colors', self::TTL, function (): array {
            $out = [];
            foreach (WheelPrizes::segments($this->ctx->id()) as $segment) {
                $out[] = Coerce::str($segment['color']);
            }

            return $out;
        });
    }

    /**
     * The live campaign prices: product id → the price object a card prints (amount, sale_amount, discount_pct,
     * has_sale, currency) with the campaign's presentation and end. Empty when no priced campaign is live (no query).
     *
     * @return array<string, array<string, mixed>>
     */
    private function prices(Carbon $now): array
    {
        $rules = CampaignPrices::rules($this->ctx->id(), $now);
        if ($rules === []) {
            return [];
        }
        $currency = $this->cards->currency();
        /** @var array<string, array<string, mixed>> $prices */
        $prices = $this->cache->remember($this->ctx->id(), 'campaign', 'prices', self::TTL, function () use ($rules, $now, $currency): array {
            $out = [];
            foreach ($this->cards->base()->whereIn('sp.product_id', array_keys($rules))->get(['sp.product_id', 'sp.effective_price', 'sp.effective_sale_price']) as $raw) {
                $row = Row::cast($raw);
                $id = Row::int($row, 'product_id');
                $price = Row::money($row, 'effective_price');
                $now2 = CampaignPrices::saleFor($this->ctx->id(), $id, $price, Row::nmoney($row, 'effective_sale_price'), $now);
                if ($now2['rule'] === null) {
                    continue;
                }
                $out[(string) $id] = StorefrontPricing::resolve($price, $now2['sale'], $currency) + [
                    'presentation' => $now2['rule']['presentation'],
                    'ends_at' => Carbon::parse($now2['rule']['ends_at'])->toIso8601String(),
                ];
            }

            return $out;
        });

        return $prices;
    }

    /**
     * The ids of the live campaign of a presentation that this storefront shows — what the listing's
     * `campaign` filter narrows to. Null when none is live: the filter then matches nothing.
     *
     * @return list<int>|null
     */
    public function liveProductIds(string $presentation): ?array
    {
        $campaign = Campaigns::liveOne($this->ctx->id(), $presentation);

        return $campaign === null ? null : Campaigns::productIds($campaign['id']);
    }

    /**
     * @param  array{id: int, ends_at: string}  $campaign
     * @return array{count: int, max_discount: int, cards: list<array<string, mixed>>, page_ids: list<int|string>, page_cards: list<array<string, mixed>>, page_count: int, progress: array<int, array{start: int, sold: int, left: int, pct: int|null, state: string}>, product_ids: list<int>}
     */
    private function heavy(array $campaign): array
    {
        /** @var array{count: int, max_discount: int, cards: list<array<string, mixed>>, page_ids: list<int|string>, page_cards: list<array<string, mixed>>, page_count: int, progress: array<int, array{start: int, sold: int, left: int, pct: int|null, state: string}>, product_ids: list<int>} $heavy */
        $heavy = $this->cache->remember(
            $this->ctx->id(),
            'campaign',
            $campaign['id'].':'.$this->ctx->locale,
            self::TTL,
            function () use ($campaign): array {
                $ids = Campaigns::productIds($campaign['id']);
                if ($ids === []) {
                    return ['count' => 0, 'max_discount' => 0, 'cards' => [], 'page_ids' => [], 'page_cards' => [], 'page_count' => 0, 'progress' => [], 'product_ids' => []];
                }

                // Only what THIS storefront shows: `listed()` is the listing's own rule (visible, active, not deleted,
                // the brand not switched off here - 12 Dec 2026). DISPLAY only: the prices above keep `base()`.
                $byId = [];
                foreach ($this->cards->build($this->cards->listed()->whereIn('sp.product_id', $ids)->select(ProductCards::columns())->get()->all()) as $card) {
                    $byId[Val::int($card, 'id')] = $card;
                }

                $measured = Campaigns::progress($campaign);
                $progress = [];
                $cards = [];
                $maxDiscount = 0;
                foreach ($ids as $id) {
                    $card = $byId[$id] ?? null;
                    if ($card === null) {
                        continue;
                    }
                    $price = is_array($card['price'] ?? null) ? $card['price'] : [];
                    $maxDiscount = max($maxDiscount, is_int($price['discount_pct'] ?? null) ? $price['discount_pct'] : 0);

                    $bar = null;
                    if (isset($measured[$id])) {
                        $stock = is_array($card['stock'] ?? null) ? $card['stock'] : [];
                        $bar = self::bar(
                            $measured[$id]['start'],
                            $measured[$id]['sold'],
                            max(0, (is_int($stock['express'] ?? null) ? $stock['express'] : 0) + (is_int($stock['market'] ?? null) ? $stock['market'] : 0)),
                            ($stock['in_stock'] ?? true) !== false,
                        );
                        $progress[$id] = $bar;
                    }
                    $cards[] = $card + ['campaign' => $bar];
                }

                $page = $this->groups->ahead($this->groups->among(array_map(fn (array $c): int => Val::int($c, 'id'), $cards)), fn (): array => $this->withGroups(self::pageOrder($cards)));
                $first = self::pageFirst($cards, $page);

                return [
                    'count' => count($cards),
                    'max_discount' => $maxDiscount,
                    'cards' => array_slice($cards, 0, self::SLIDER),
                    'page_ids' => $first['page_ids'],
                    'page_cards' => $first['page_cards'],
                    'page_count' => count($page),
                    'progress' => $progress,
                    // EVERY product of the campaign this storefront shows (ids only; item 41, 2026-11-05): a listing
                    // card and a product page ask "is this product in the live offer?" of this list — the slider's
                    // cards are only the first twelve.
                    'product_ids' => array_map(fn (array $card): int => Val::int($card, 'id'), $cards),
                ];
            },
        );

        return $heavy;
    }

    /**
     * THE CAMPAIGN PAGE'S DEFAULT ORDER (option A, Michael 30 Nov): the discount the card prints, high to low, then the
     * product id, low to high: the storefront's arrangeDeals with its default sort, mirrored here so the first twelve
     * the page draws from this answer are the first twelve it draws when the whole list arrives. Before, the page drew
     * the slider's twelve (the team's order) and re-sorted when the list came: other cards took the first places
     * (Hot Deals CLS 0.248). Both sides read the same price (CampaignPrices::priceOf) and treat a missing discount as 0.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    public static function pageOrder(array $cards): array
    {
        $pct = static function (array $card): int {
            $price = is_array($card['price'] ?? null) ? $card['price'] : [];

            return is_int($price['discount_pct'] ?? null) ? $price['discount_pct'] : 0;
        };
        usort($cards, fn (array $a, array $b): int => ($pct($b) <=> $pct($a)) ?: (Val::int($a, 'id') <=> Val::int($b, 'id')));

        return $cards;
    }

    /**
     * The campaign page's cards with the product groups' among them, each just before the first of its products (the
     * storefront's withGroups, mirrored): so the first twelve drawn from this answer stay where they are when the list comes.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private function withGroups(array $cards): array
    {
        $out = [];
        $seen = [];
        foreach ($cards as $card) {
            $group = $this->groups->ofProduct(Val::int($card, 'id'));
            $id = $group === null ? null : Coerce::int($group['id'] ?? null);
            if ($id !== null && ! isset($seen[$id])) {
                $seen[$id] = true;
                $own = $this->groups->card($id);
                if ($own !== null) {
                    $out[] = $own;
                }
            }
            $out[] = $card;
        }

        return $out;
    }

    /**
     * The page's first twelve as the answer carries them: their ids in the page's order, and the rows of only those the
     * slider's twelve do not already hold. Every page of a shop carries the live campaigns (2 Dec, measured on the
     * Christmas copy: the twelve in full were +43 KB raw a page, the flash sale's a whole copy of its slider's).
     *
     * @param  list<array<string, mixed>>  $cards  every card of the campaign, in the team's order
     * @param  list<array<string, mixed>>  $page  the same cards in the page's order, with the groups' (withGroups)
     * @return array{page_ids: list<int|string>, page_cards: list<array<string, mixed>>}
     */
    private static function pageFirst(array $cards, array $page): array
    {
        $slider = [];
        foreach (array_slice($cards, 0, self::SLIDER) as $card) {
            $slider[Val::int($card, 'id')] = true;
        }
        $ids = [];
        $rows = [];
        foreach (array_slice($page, 0, self::SLIDER) as $card) {
            $id = is_string($card['id'] ?? null) ? $card['id'] : Val::int($card, 'id');
            $ids[] = $id;
            if (! isset($slider[$id])) {
                $rows[] = $card;
            }
        }

        return ['page_ids' => $ids, 'page_cards' => $rows];
    }

    /**
     * WHAT A CARD'S BAR SAYS — one rule, so the bar and the stock label can never contradict each other
     * (the developer's review, 2026-11-05: a card read "50% sold" and "Sold out" at once).
     *
     * Three real numbers: `start`, the units on the shelf right after the product's last restock;
     * `sold`, the units the stock ledger says were sold since then; `left`, the units a shopper can buy on
     * this storefront NOW (0 when the product is not in stock here, whatever the shelf count says).
     *
     *   selling      left > 0                 the bar is sold / start, never more than 99 % while a unit can
     *                                         still be bought; the label is "N left"
     *   sold_out     left = 0, sold ≥ start   every unit of the campaign was SOLD: the bar is full, "Sold out"
     *   unavailable  left = 0, sold < start   the stock reached zero some other way — an adjustment, a return
     *                                         to the supplier, another channel — not by this deal's sales.
     *                                         `pct` is NULL: the card says "Sold out" and draws NO bar, rather
     *                                         than a share the deal did not sell.
     *
     * @return array{start: int, sold: int, left: int, pct: int|null, state: string}
     */
    public static function bar(int $start, int $sold, int $units, bool $inStock): array
    {
        $left = $inStock ? max(0, $units) : 0;
        $sold = max(0, $sold);
        if ($left > 0) {
            return ['start' => $start, 'sold' => $sold, 'left' => $left, 'pct' => min(99, (int) round($sold / max(1, $start) * 100)), 'state' => 'selling'];
        }
        if ($sold >= $start) {
            return ['start' => $start, 'sold' => $sold, 'left' => 0, 'pct' => 100, 'state' => 'sold_out'];
        }

        return ['start' => $start, 'sold' => $sold, 'left' => 0, 'pct' => null, 'state' => 'unavailable'];
    }
}
