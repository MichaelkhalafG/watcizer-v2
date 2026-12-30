<?php

declare(strict_types=1);

namespace App\Compat;

use App\Storefront\BrandsOff;
use App\Domain\Content\DataBlocks;
use App\Storefront\ImageUrl;
use App\Storefront\StorefrontCache;
use App\Storefront\StorefrontUrls;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The storefront's articles (2026-10-01): the PUBLISHED articles of the storefront asking, newest
 * first, written on the dashboard (`core_blogs`, per storefront since M2b). A draft never leaves
 * core. `catalog/blogs` is the list, `catalog/blog?slug=` one article.
 */
final class CompatBlogs
{
    public const EXCERPT = 180;

    /** How long the list and one article are kept whole (W2). Publishing or saving an article is seen at once. */
    public const ANSWER_SECONDS = 600;

    public function __construct(private readonly int $storefrontId) {}

    /**
     * The list as the shops ask for it (W2, 29 Dec 2026): every brand page and the blog index read it, and it was built
     * with 270 queries on every request. Kept whole; {@see self::list()} itself now reads in a handful.
     *
     * @return array<array-key, mixed>
     */
    public function listAnswer(): array
    {
        return app(StorefrontCache::class)->answer($this->storefrontId, 'blog_answer', 'list', self::ANSWER_SECONDS, fn (): array => $this->list()) ?? [];
    }

    /** @return array<array-key, mixed>|null */
    public function oneAnswer(string $slug): ?array
    {
        return app(StorefrontCache::class)->answer($this->storefrontId, 'blog_answer', 'one:'.$slug, self::ANSWER_SECONDS, fn (): ?array => $this->one($slug));
    }

    /**
     * What the articles of one read need, read once for all of them instead of once each (W2): null outside list().
     *
     * @var array{tr: array<int, list<\stdClass>>, img: array<string, \stdClass>, brand: array<int, array{slug: ?string, names: array<string, string>}>, product: array<int, array{slug: ?string, names: array<string, string>}>}|null
     */
    private ?array $bulk = null;

    /** @param  list<\stdClass>  $rows */
    private function readAll(array $rows): void
    {
        $ids = array_map(fn (\stdClass $r): int => Row::int($r, 'id'), $rows);
        $brandIds = array_values(array_unique(array_filter(array_map(fn (\stdClass $r): int => Row::nint($r, 'brand_id') ?? 0, $rows))));
        $paths = array_values(array_unique(array_filter(array_map(fn (\stdClass $r): string => self::stored(Row::nstr($r, 'cover_path')) ?? '', $rows), fn (string $p): bool => $p !== '')));
        $bulk = ['tr' => [], 'img' => [], 'brand' => [], 'product' => []];
        foreach (DB::table('core_blog_translations')->whereIn('blog_id', $ids)->whereIn('locale', ['en', 'ar'])->orderBy('id')->get() as $raw) {
            $row = Row::cast($raw);
            $bulk['tr'][Row::int($row, 'blog_id')][] = $row;
        }
        foreach (DB::table('catalog_product_images')->whereIn('path', $paths)->orderBy('id')->get(['path', 'product_id', 'width', 'height', 'renditions']) as $raw) {
            $row = Row::cast($raw);
            $bulk['img'][Row::str($row, 'path')] ??= $row;                    // the first by id, as one article reads it
        }
        foreach (DB::table('catalog_brands')->whereIn('id', $brandIds)->get(['id', 'slug']) as $raw) {
            $row = Row::cast($raw);
            $bulk['brand'][Row::int($row, 'id')] = ['slug' => Row::nstr($row, 'slug'), 'names' => []];
        }
        foreach (DB::table('catalog_brand_translations')->whereIn('brand_id', $brandIds)->get(['brand_id', 'locale', 'name']) as $raw) {
            $row = Row::cast($raw);
            if (isset($bulk['brand'][Row::int($row, 'brand_id')])) {
                $bulk['brand'][Row::int($row, 'brand_id')]['names'][Row::str($row, 'locale')] = Row::nstr($row, 'name') ?? '';
            }
        }
        $productIds = array_values(array_unique(array_map(fn (\stdClass $i): int => Row::int($i, 'product_id'), array_values($bulk['img']))));
        foreach (DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')->where('sp.storefront_id', $this->storefrontId)
            ->whereIn('sp.product_id', $productIds)->where('sp.is_visible', 1)->get(['sp.product_id', 'sp.slug', 'p.brand_id']) as $raw) {
            $row = Row::cast($raw);
            $off = BrandsOff::isOff($this->storefrontId, Row::nint($row, 'brand_id'));
            $bulk['product'][Row::int($row, 'product_id')] = ['slug' => $off ? null : Row::nstr($row, 'slug'), 'names' => []];
        }
        foreach (DB::table('catalog_product_translations')->whereIn('product_id', array_keys($bulk['product']))->whereIn('locale', ['en', 'ar'])->get(['product_id', 'locale', 'title']) as $raw) {
            $row = Row::cast($raw);
            if (! isset($bulk['product'][Row::int($row, 'product_id')])) {
                continue;
            }
            $bulk['product'][Row::int($row, 'product_id')]['names'][Row::str($row, 'locale')] = Row::nstr($row, 'title') ?? '';
        }
        $this->bulk = $bulk;
    }

    /**
     * @return list<array{slug: string, cover: ?string, published_at: string, slug_ar: ?string, modified_at: string, topic: ?string, brand: ?array{slug: string, name: array{en: string, ar: string}}, family: ?string, tags: list<string>, title: array{en: string, ar: string}, excerpt: array{en: string, ar: string}}>
     */
    public function list(): array
    {
        $out = [];
        $rows = array_values(array_map(fn (mixed $raw): \stdClass => Row::cast($raw), $this->published()->orderByDesc('b.published_at')->orderByDesc('b.id')->get(self::COLUMNS)->all()));
        $this->readAll($rows);
        foreach ($rows as $row) {
            $tr = $this->translations(Row::int($row, 'id'));
            $markdown = Row::nstr($row, 'body_format') === 'markdown';
            $out[] = [
                'slug' => Row::str($row, 'slug'),
                'cover' => $this->cover(Row::nstr($row, 'cover_path')),
                'hero' => $this->hero(Row::nstr($row, 'cover_path'), $tr),
                'published_at' => self::iso(Row::str($row, 'published_at')),
                ...$this->about($row),
                'title' => ['en' => $tr['en']['title'], 'ar' => $tr['ar']['title']],
                'excerpt' => ['en' => self::excerpt($tr['en']['body'], $markdown), 'ar' => self::excerpt($tr['ar']['body'], $markdown)],
            ];
        }
        $this->bulk = null;

        return $out;
    }

    /**
     * @return array{slug: string, cover: ?string, published_at: string, format: string, title: array{en: string, ar: string}, body: array{en: string, ar: string}, meta_title: array{en: string, ar: string}, meta_description: array{en: string, ar: string}}|null
     */
    public function one(string $slug): ?array
    {
        // the English slug or (2026-11-14, SEO Phase 3) the Arabic one — the storefront sends a visitor to the right one
        $raw = $this->published()->where(fn (Builder $q) => $q->where('b.slug', $slug)->orWhere('b.slug_ar', $slug))->first(self::COLUMNS);
        if (! is_object($raw)) {
            return null;
        }
        $row = Row::cast($raw);
        $tr = $this->translations(Row::int($row, 'id'));
        $pair = fn (string $key): array => ['en' => $tr['en'][$key], 'ar' => $tr['ar'][$key]];

        return [
            'slug' => Row::str($row, 'slug'),
            'cover' => $this->cover(Row::nstr($row, 'cover_path')),
            // the hero picture (2026-11-17): its renditions, size and alt text per language, and the product it shows
            'hero' => $this->hero(Row::nstr($row, 'cover_path'), $tr),
            'published_at' => self::iso(Row::str($row, 'published_at')),
            ...$this->about($row),
            // How to read `body` (M2d): 'text' (plain paragraphs, "## ", "- " — written before the
            // Markdown editor) or 'markdown'. The storefront renders each its own safe way.
            'format' => Row::nstr($row, 'body_format') === 'markdown' ? 'markdown' : 'text',
            'title' => $pair('title'),
            'body' => $pair('body'),
            // the size of every photo inside the text, by its address there (W3, 29 Dec 2026): the page keeps its room before
            // it loads. Without it each photo opened from nothing and pushed the words being read down (CLS 0.14 on a phone)
            'image_sizes' => (object) self::imageSizes($tr['en']['body'].' '.$tr['ar']['body']),
            'meta_title' => $pair('meta_title'),
            'meta_description' => $pair('meta_description'),
            // the live data blocks of both languages, resolved (SEO Phase 3): token => block; cached, see DataBlocks
            'blocks' => (object) app(DataBlocks::class)->forBodies($this->storefrontId, $tr['en']['body'], $tr['ar']['body']),
            'related' => $this->related(Row::int($row, 'id'), Row::nint($row, 'brand_id'), Row::nstr($row, 'topic')),
        ];
    }

    /**
     * @return array<string, array{0: int, 1: int}> the address as written in the text => [width, height]
     */
    private static function imageSizes(string $markdown): array
    {
        preg_match_all('#!\[[^\]]*\]\((/Uploads_Images/([^)\s]+))#', $markdown, $m);
        $addresses = array_combine($m[2], $m[1]);
        if ($addresses === []) {
            return [];
        }
        $sizes = [];
        foreach (DB::table('catalog_product_images')->whereIn('path', array_map('strval', array_keys($addresses)))->get(['path', 'width', 'height']) as $raw) {
            $row = Row::cast($raw);
            [$w, $h] = [Row::nint($row, 'width') ?? 0, Row::nint($row, 'height') ?? 0];
            if ($w > 0 && $h > 0 && isset($addresses[Row::str($row, 'path')])) {
                $sizes[$addresses[Row::str($row, 'path')]] = [$w, $h];
            }
        }

        return $sizes;
    }

    private const COLUMNS = ['b.id', 'b.slug', 'b.slug_ar', 'b.cover_path', 'b.body_format', 'b.published_at', 'b.modified_at', 'b.topic', 'b.brand_id', 'b.family', 'b.tags'];

    /**
     * What an article is about and when it last really changed (SEO Phase 3): the Arabic slug, `modified_at` (the
     * Article's dateModified — the publication date until the content really changes), the topic, the brand, the
     * family and the tags.
     *
     * @return array{slug_ar: ?string, modified_at: string, topic: ?string, brand: ?array{slug: string, name: array{en: string, ar: string}}, family: ?string, tags: list<string>}
     */
    private function about(\stdClass $row): array
    {
        $brandId = Row::nint($row, 'brand_id');
        $brand = null;
        if ($brandId !== null && ! BrandsOff::isOff($this->storefrontId, $brandId)) {
            $slug = $this->bulk !== null ? ($this->bulk['brand'][$brandId]['slug'] ?? null) : DB::table('catalog_brands')->where('id', $brandId)->value('slug');
            $names = $this->bulk !== null ? ($this->bulk['brand'][$brandId]['names'] ?? []) : DB::table('catalog_brand_translations')->where('brand_id', $brandId)->pluck('name', 'locale')->all();
            $brand = is_string($slug) ? ['slug' => $slug, 'name' => ['en' => Coerce::str($names['en'] ?? ''), 'ar' => Coerce::str($names['ar'] ?? '')]] : null;
        }
        $tags = json_decode(Row::nstr($row, 'tags') ?? '[]', true);
        $published = Row::str($row, 'published_at');
        $modified = Row::nstr($row, 'modified_at');

        return [
            'slug_ar' => Row::nstr($row, 'slug_ar'),
            'modified_at' => self::iso($modified !== null && strtotime($modified) > strtotime($published) ? $modified : $published),
            'topic' => Row::nstr($row, 'topic'),
            'brand' => $brand,
            'family' => Row::nstr($row, 'family'),
            'tags' => is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [],
        ];
    }

    /**
     * A stored time (the app's time zone: UTC on production) as ISO 8601 with its offset (SEO Phase 3, 2026-11-14) — the
     * storefront shows it in Cairo time and the structured data carries it exactly. Was the bare database string.
     */
    public static function iso(string $db): string
    {
        return $db === '' ? '' : Carbon::parse($db, config()->string('app.timezone'))->toIso8601String();
    }

    /**
     * Up to three other published articles — the same brand first, then the same topic, then the newest — for the
     * "related articles" under an article.
     *
     * @return list<array{slug: string, slug_ar: ?string, cover: ?string, title: array{en: string, ar: string}}>
     */
    private function related(int $id, ?int $brandId, ?string $topic): array
    {
        $q = $this->published()->where('b.id', '<>', $id);
        if ($brandId !== null) {
            $q->orderByRaw('CASE WHEN b.brand_id = ? THEN 0 ELSE 1 END', [$brandId]);
        }
        if ($topic !== null) {
            $q->orderByRaw('CASE WHEN b.topic = ? THEN 0 ELSE 1 END', [$topic]);
        }
        $out = [];
        foreach ($q->orderByDesc('b.published_at')->orderByDesc('b.id')->limit(3)->get(['b.id', 'b.slug', 'b.slug_ar', 'b.cover_path']) as $raw) {
            $row = Row::cast($raw);
            $tr = $this->translations(Row::int($row, 'id'));
            $out[] = ['slug' => Row::str($row, 'slug'), 'slug_ar' => Row::nstr($row, 'slug_ar'), 'cover' => $this->cover(Row::nstr($row, 'cover_path')), 'title' => ['en' => $tr['en']['title'], 'ar' => $tr['ar']['title']]];
        }

        return $out;
    }

    private function published(): Builder
    {
        // published = a publication date that has come (a scheduled article has `publish_at` and no `published_at` yet)
        return DB::table('core_blogs as b')->where('b.storefront_id', $this->storefrontId)->whereNotNull('b.published_at')->where('b.published_at', '<=', now());
    }

    /** @return array{en: array{title: string, body: string, meta_title: string, meta_description: string, cover_alt: string}, ar: array{title: string, body: string, meta_title: string, meta_description: string, cover_alt: string}} */
    private function translations(int $blogId): array
    {
        $empty = ['title' => '', 'body' => '', 'meta_title' => '', 'meta_description' => '', 'cover_alt' => ''];
        $out = ['en' => $empty, 'ar' => $empty];
        $texts = $this->bulk !== null ? ($this->bulk['tr'][$blogId] ?? []) : DB::table('core_blog_translations')->where('blog_id', $blogId)->whereIn('locale', ['en', 'ar'])->get();
        foreach ($texts as $raw) {
            $row = Row::cast($raw);
            $locale = Row::str($row, 'locale') === 'ar' ? 'ar' : 'en';
            $out[$locale] = [
                'title' => Row::nstr($row, 'title') ?? '',
                'body' => Row::nstr($row, 'body') ?? '',
                'meta_title' => Row::nstr($row, 'meta_title') ?? '',
                'meta_description' => Row::nstr($row, 'meta_description') ?? '',
                'cover_alt' => property_exists($row, 'cover_alt') ? (Row::nstr($row, 'cover_alt') ?? '') : '',
            ];
        }

        return $out;
    }

    /**
     * A Markdown body as plain words: headings, list and quote markers, emphasis, link addresses (the
     * words stay) and images dropped. The storefront's `markdownToPlain()` does the same for a meta
     * description.
     */
    public static function plain(string $body): string
    {
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $body);                 // images
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text);              // links → their words
        $text = (string) preg_replace('/^\s{0,3}(?:#{1,6}\s+|>\s?|[-*+]\s+|\d+[.)]\s+)/mu', '', $text);
        $text = (string) preg_replace('/(\*\*|__|\*|_|`)/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The first ~180 characters, cut at a word. A 'text' article keeps exactly the excerpt it had
     * before the Markdown editor (only "## " and "- " dropped); a Markdown one loses all its marks.
     */
    private static function excerpt(string $body, bool $markdown = false): string
    {
        $text = $markdown
            ? self::plain($body)
            : trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/^(?:##\s+|-\s+)/mu', '', $body)));
        if (mb_strlen($text) <= self::EXCERPT) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::EXCERPT);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 80 ? mb_substr($cut, 0, $space) : $cut, ' ,.،').'…'; // i18n-exempt: punctuation data, never rendered on its own — the Arabic comma is one of the characters trimmed off a cut excerpt (proven by CatalogBlogsTest "cuts a long excerpt at a word")
    }

    /** The cover on THIS storefront's image host (COMPAT-ASSET-HOST, 2026-10-14); the default shop's expression is unchanged. */
    private function cover(?string $path): ?string
    {
        $path = self::stored($path);

        return $path === null ? null : ImageUrl::srcFor($this->storefrontId, $path);
    }

    /**
     * A cover path in its one stored form (2026-11-17): "Product_image/x.webp". The SEO article files stored
     * "/Uploads_Images/Product_image/x.webp", and the address doubled the folder (every hero showed only its alt text);
     * the blog_hero migration rewrote the rows, and this keeps any row written the old way from breaking again.
     */
    public static function stored(?string $path): ?string
    {
        $p = ltrim((string) preg_replace('#^/?Uploads_Images/#', '', trim((string) $path)), '/');

        return $p === '' ? null : $p;
    }

    /**
     * THE HERO PICTURE (2026-11-17): the cover as a picture the page can size — its renditions (the catalogue photo's
     * own, when the cover is one), its size, its alt text in both languages (the product's titles, else the article's),
     * and the product it shows on THIS storefront (its page, for the caption). Null without a cover.
     *
     * @param  array{en: array{title: string, cover_alt: string}, ar: array{title: string, cover_alt: string}}  $tr
     * @return array{src: string, srcset: list<array{src: string, width: int, format: string}>, width: ?int, height: ?int, alt: array{en: string, ar: string}, product: ?array{slug: string, title: array{en: string, ar: string}}}|null
     */
    private function hero(?string $path, array $tr): ?array
    {
        $path = self::stored($path);
        if ($path === null) {
            return null;
        }
        $img = $this->bulk !== null ? ($this->bulk['img'][$path] ?? null) : DB::table('catalog_product_images')->where('path', $path)->orderBy('id')->first(['product_id', 'width', 'height', 'renditions']);
        $img = $img === null ? null : Row::cast($img);
        $renditions = $img === null ? null : json_decode(Row::nstr($img, 'renditions') ?? 'null', true);
        $base = $this->storefrontId === config()->integer('compat.storefront_id') ? null : StorefrontUrls::assetBase($this->storefrontId);
        $object = ImageUrl::object($path, $img === null ? null : Row::nint($img, 'width'), $img === null ? null : Row::nint($img, 'height'), null, is_array($renditions) ? $renditions : null, $base);
        $alt = fn (string $l): string => $tr[$l]['cover_alt'] !== '' ? $tr[$l]['cover_alt'] : $tr[$l]['title'];
        $product = null;
        if ($img !== null && $this->bulk !== null) {
            $known = $this->bulk['product'][Row::int($img, 'product_id')] ?? null;
            if ($known !== null && ($known['slug'] ?? '') !== '') {
                $product = ['slug' => (string) $known['slug'], 'title' => ['en' => $known['names']['en'] ?? '', 'ar' => $known['names']['ar'] ?? '']];
            }
        } elseif ($img !== null) {
            $pid = Row::int($img, 'product_id');
            $slug = DB::table('storefront_product')->where('storefront_id', $this->storefrontId)->where('product_id', $pid)->where('is_visible', 1)->value('slug');
            if (BrandsOff::isOff($this->storefrontId, Coerce::nint(DB::table('catalog_products')->where('id', $pid)->value('brand_id')))) {
                $slug = null;
            }
            if (is_string($slug) && $slug !== '') {
                $names = DB::table('catalog_product_translations')->where('product_id', $pid)->whereIn('locale', ['en', 'ar'])->pluck('title', 'locale')->all();
                $product = ['slug' => $slug, 'title' => ['en' => Coerce::str($names['en'] ?? ''), 'ar' => Coerce::str($names['ar'] ?? '')]];
            }
        }

        return [
            'src' => $object['src'],
            'srcset' => $object['srcset'],
            'width' => $object['width'],
            'height' => $object['height'],
            'alt' => ['en' => $alt('en'), 'ar' => $alt('ar')],
            'product' => $product,
        ];
    }
}
