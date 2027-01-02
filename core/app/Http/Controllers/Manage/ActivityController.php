<?php

namespace App\Http\Controllers\Manage;

use App\Domain\Access\Roles;
use App\Domain\Activity\ActivityLog;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\LocalisedName;
use App\Support\ManageText;
use App\Support\Table\TableQuery;
use App\Transform\Row;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /manage/activity — who changed what, and what it was before (wave 4D).
 *
 * ── Read-only, and admin-only ───────────────────────────────────────────────────────────────
 *
 * There is no write path here at all: no edit, no delete, not even for an administrator. A log
 * somebody can edit answers nothing, and the first question anybody asks of an audit trail is
 * whether it could have been tampered with. The absence of a route is the answer.
 *
 * Admin-only because it shows what every named person did. That is a management view, not a
 * working one — and data-entry seeing their colleagues' every edit is a different product with
 * different consequences for how the team feels about the dashboard.
 *
 * ── Five filters, because there are five questions ──────────────────────────────────────────
 *
 * "What happened lately" (the default, newest first), "what did this person do" (user), "what
 * happened to this record" (type, and since §4.2 the record's id), "what happened on this shop"
 * (storefront, §4.2) and "which deletions" (action). The date range narrows any of them. Each maps
 * to an index the table carries (M2h added the two that were missing), so the screen stays fast as
 * the log grows.
 *
 * ── The search box, and why it is a PREFIX match (§4.2, 2026-10-13) ────────────────────────────
 *
 * It used to be `LIKE %term%` over `subject_label` and `user_name`, neither indexed: a full scan of
 * a table that grows with every save. It is now `LIKE term%` over the same two columns, both
 * indexed (M2h), so the database answers from two index range scans; and a term that is all digits
 * also matches `subject_id` exactly (indexed), so "000027" or "4471" finds the record by number.
 * The cost is honest and stated on the box: a search finds names that BEGIN with the term. The
 * defaults, named: newest first; 25 rows a page; the term trimmed and capped at 100 characters;
 * the date range inclusive at both ends in the app's timezone; no filter = everything the grant
 * may see.
 */
final class ActivityController
{
    public function index(Request $request): Response|StreamedResponse
    {
        $table = TableQuery::for($request)
            ->sortable(['a.created_at', 'a.user_name', 'a.subject_type', 'a.action'],
                default: 'a.created_at', direction: 'desc', tiebreaker: 'a.id')
            ->searchUsing(function (EloquentBuilder|Builder $query, string $term): void {
                // Prefix, on indexed columns — never `%term%` (see the file note). `%`, `_` and `\`
                // are LIKE metacharacters and are escaped so a search for "50%" finds "50%".
                $prefix = addcslashes($term, '%_\\').'%';
                /*
                 * M1w (2026-10-30): …and through the PRODUCT. Its SKU (exact or any part), its internal code and its
                 * title in either language are matched on the CATALOGUE (8,000 rows, not a log that grows), resolved
                 * to product and variant ids, and the log is then probed by its indexed subject — so "who changed
                 * the Daytona", "ROL07" or "1513477" finds the product's whole history without scanning the log.
                 */
                [$productIds, $variantIds] = self::productsMatching($term);
                $query->where(function (BuilderContract $inner) use ($prefix, $term, $productIds, $variantIds): void {
                    $inner->where('a.subject_label', 'like', $prefix)
                        ->orWhere('a.user_name', 'like', $prefix);
                    if (preg_match('/^[0-9]{1,18}$/', $term) === 1) {
                        $inner->orWhere('a.subject_id', (int) $term);
                    }
                    if ($productIds !== []) {
                        $inner->orWhere(fn (BuilderContract $p) => $p->where('a.subject_type', 'catalog_products')->whereIn('a.subject_id', $productIds));
                    }
                    if ($variantIds !== []) {
                        $inner->orWhere(fn (BuilderContract $v) => $v->where('a.subject_type', 'catalog_product_variants')->whereIn('a.subject_id', $variantIds));
                    }
                });
            })
            ->filterable([
                'user_id' => null,
                'action' => [
                    ActivityLog::CREATED, ActivityLog::UPDATED, ActivityLog::DELETED,
                    ActivityLog::RESTORED, ActivityLog::ADJUSTED, ActivityLog::GRANTED,
                    ActivityLog::REVOKED, ActivityLog::LOGIN,
                ],
                // M1w: what KIND of change — a price, the stock, a bulk action, a sign-in — across actions and types
                'kind' => self::KINDS,
                'subject_type' => self::subjectTypes(),
                'subject_id' => null,
                'storefront_id' => null,
                'from' => null,
                'to' => null,
            ])
            ->virtual(['user_id', 'subject_type', 'subject_id', 'storefront_id', 'from', 'to', 'kind'])
            /*
             * The CSV's column headings, off the SAME keys the screen's own columns use
             * (`Activity/Index.tsx`): a download whose headings disagreed with the table above it
             * would be two vocabularies for one screen.
             */
            ->exportable([
                'created_at' => ManageText::t('common.date', 'التاريخ'),
                'user_name' => ManageText::t('activity.user', 'المستخدم'),
                'action_label' => ManageText::t('activity.action', 'الإجراء'),
                'subject_type_label' => ManageText::t('common.type', 'النوع'),
                'subject_id' => ManageText::t('common.id', 'الرقم'),
                'subject_label' => ManageText::t('common.record', 'السجل'),
                'summary' => ManageText::t('activity.changed', 'ما تغيّر'),
            ], 'activity');

        $query = DB::table(ActivityLog::TABLE.' as a')
            // M1w: the product behind a product or a variant row — its SKU and a link, looked up by primary key
            ->leftJoin('catalog_product_variants as v', function (JoinClause $j): void {
                $j->on('v.id', '=', 'a.subject_id')->where('a.subject_type', '=', 'catalog_product_variants');
            })
            ->leftJoin('catalog_products as p', function (JoinClause $j): void {
                $j->on('p.id', '=', DB::raw("(CASE WHEN a.subject_type = 'catalog_products' THEN a.subject_id ELSE v.product_id END)"));
            })
            ->select(['a.id', 'a.user_id', 'a.user_name', 'a.subject_type', 'a.subject_id',
                'a.subject_label', 'a.action', 'a.context', 'a.storefront_id', 'a.changes', 'a.created_at',
                'p.id as product_id', 'p.sku as product_sku', 'p.wa_code as product_wa_code']);

        /*
         * ── The acting grant's storefronts, like every other list (🟡-2, 2026-09-17) ──────────
         *
         * `manage-users` opens this screen and can be granted SCOPED, so an administrator scoped to
         * Brand Fashion was reading Watchizer's entire change history — who edited which product,
         * what a price was before, which permissions were granted to whom.
         *
         * `storefront_id IS NULL` stays visible on purpose, and it is the opposite of the choice
         * the order queue made. An order always belongs to a storefront; an ACTIVITY row often does
         * not — a permission grant, a unit merge, a lookup edit are shop-wide, and a scoped operator
         * who did one of those must still see that they did. Hiding the NULLs would make a scoped
         * administrator's own actions disappear from the log the moment they were not about a
         * storefront.
         */
        self::applyStorefrontScope($query);

        self::applyFilters($query, $table->resolvedFilters());

        // Which of the referenced accounts still exist — one query, not one per row.
        $living = self::livingUsers();

        /*
         * ── The record's name, in the reader's language (2026-10-05) ─────────────────
         *
         * `subject_label` is a SNAPSHOT: whatever the record was called at the moment of the write,
         * captured deliberately so the log still reads correctly after a rename or a delete
         * ({@see App\Domain\Orders\OrderFulfilment} and `ActivityLog::record()`). It is one
         * string, and every writer captured the Arabic one — so the English dashboard's record
         * column read «ساعات», «محفظة نسائي».
         *
         * Resolved on READ rather than fixed on write, and the distinction matters:
         *
         *   • a second stored column would only help rows written from today, and the log is read
         *     for what happened BEFORE today;
         *   • the snapshot must stay — it is the only thing that names a record somebody deleted.
         *
         * So: for the rows on this page whose subject still exists, the CURRENT name in the
         * operator's language; for the rest, the snapshot, exactly as before. Two keyed reads per
         * page, filled by `$prepare` before a row is mapped — the same shape the products list
         * uses for its covers.
         */
        $names = [];

        $resolveNames = function (array $rows) use (&$names): void {
            $names = self::currentNames(Coerce::objectList($rows));
        };

        $map = function (object $raw) use ($living, &$names): array {
            $row = Row::cast($raw);
            $changes = self::changesOf(Row::nstr($row, 'changes'));
            $createdAt = Row::nstr($row, 'created_at');
            $userId = Row::nint($row, 'user_id');

            return [
                'id' => Row::int($row, 'id'),
                'user_id' => $userId,
                'user_name' => self::actorLabel($userId, Row::nstr($row, 'user_name'), $living),
                /*
                 * DISPLAY ONLY. The stored row is never touched — this flag is computed on read
                 * from `ActivityLog::HANDOVER_CUTOFF`, so the log still says exactly what it said
                 * when it was written, and the screen explains it rather than rewriting it.
                 */
                'pre_handover' => ActivityLog::isPreHandover($createdAt),
                'subject_type' => Row::str($row, 'subject_type'),
                /*
                 * The same word the FILTER has always shown (item 10, 2026-09-18).
                 *
                 * `typeLabel()` existed and was used to build the filter's options and nothing
                 * else, so the dropdown offered «عقد دفع» while the rows underneath it said
                 * `storefront_payment_providers`. One screen, two vocabularies, and the raw one was
                 * the one an operator actually read.
                 */
                'subject_type_label' => self::typeLabel(Row::str($row, 'subject_type')),
                'subject_id' => Row::nint($row, 'subject_id'),
                /*
                 * The current name when the record is still there, the captured one when it is
                 * not. `subject_label_is_snapshot` lets the screen say which it is looking at,
                 * because “this is what it was called then” is a different statement from “this is
                 * what it is called” and a log is read for the difference.
                 */
                'subject_label' => $names[Row::str($row, 'subject_type').':'.Row::nint($row, 'subject_id')]
                    ?? Row::nstr($row, 'subject_label'),
                'subject_label_is_snapshot' => ! isset($names[Row::str($row, 'subject_type').':'.Row::nint($row, 'subject_id')]),
                'action' => Row::str($row, 'action'),
                'action_label' => self::actionLabel(Row::str($row, 'action')),
                'storefront_id' => Row::nint($row, 'storefront_id'),
                'created_at' => CairoTime::show(Row::nstr($row, 'created_at')),
                // M1w: which product, by the codes people look for, and where to open it
                'sku' => Row::nstr($row, 'product_sku') ?? Row::nstr($row, 'product_wa_code'),
                'link' => Row::nint($row, 'product_id') === null ? null : route('manage.products.edit', [
                    'storefront' => Row::nint($row, 'storefront_id') ?? 1, 'product' => Row::nint($row, 'product_id'),
                ]),
                'bulk' => Row::nstr($row, 'context') !== null,
                'changes' => $changes,
                // A one-line rendering for the CSV, where a nested object would be unreadable.
                'summary' => self::summarise($changes),
            ];
        };

        if ($table->wantsExport()) {
            return $table->export($query, $map, $resolveNames);
        }

        return Inertia::render('Manage/Activity/Index', [
            'table' => $table->paginate($query, $map, $resolveNames),
            'filters' => [
                'users' => self::actors(),
                'actions' => array_map(
                    fn (string $a): array => ['value' => $a, 'label' => self::actionLabel($a)],
                    [ActivityLog::CREATED, ActivityLog::UPDATED, ActivityLog::DELETED,
                        ActivityLog::RESTORED, ActivityLog::ADJUSTED, ActivityLog::GRANTED,
                        ActivityLog::REVOKED, ActivityLog::LOGIN],
                ),
                'kinds' => array_map(
                    fn (string $k): array => ['value' => $k, 'label' => self::kindLabel($k)],
                    self::KINDS,
                ),
                'subject_types' => array_map(
                    fn (string $t): array => ['value' => $t, 'label' => self::typeLabel($t)],
                    self::subjectTypes(),
                ),
                'storefronts' => self::storefronts(),
            ],
            /*
             * Said on the screen, because a reader who does not know the boundaries will draw the
             * wrong conclusion from a gap. "No row" must not be read as "nothing happened".
             */
            /*
             * The cutoff arrives as a `:date` PLACEHOLDER rather than by concatenation: a sentence
             * glued together around a constant cannot be translated, because the two halves land in
             * different places once the word order changes.
             */
            'pre_handover_note' => ManageText::t('activity.pre_handover_note', 'الصفوف المؤرَّخة قبل :date هي نشاط اختبار من مرحلة بناء اللوحة، وليست عمل الفريق. تُركت كما هي عمدًا: سجلّ يُعاد كتابته لا قيمة له.', ['date' => ActivityLog::HANDOVER_CUTOFF]),
            /*
             * ── This sentence named gaps that had been closed (2026-10-05) ──────────────
             *
             * It said banners, blogs and the reference lists were "not recorded (deferred)". Blogs
             * had been logging for weeks, and banners and the lists log as of this round — so the
             * screen was telling operators the log had holes it did not have, which is the one
             * direction this sentence must never be wrong in. A reader who believes a change is
             * unrecorded stops looking for it here.
             *
             * It is now a statement about which KINDS of thing are covered rather than a list of
             * screens, because a list of screens is a thing somebody has to remember to update and
             * nobody ever does. What is genuinely still absent is a bare image UPLOAD: the file
             * arrives with no row of its own, and it enters the log through whatever product,
             * banner or brand comes to reference it.
             */
            'coverage' => ManageText::t('activity.coverage', 'يسجَّل كل تغيير يحفظه أحد من اللوحة: المنتجات والمتغيّرات، التصنيفات، العرض والترتيب، المخزون، الطلبات، العروض الترويجية، الشحن، البانرات، أشرطة الصفحة الرئيسية، المقالات، القوائم المرجعية ووحدات القياس، إعدادات المتجر والدفع، الصلاحيات، وحذف ملفات الوسائط. لا تُسجَّل القراءات ولا عمليات الرفع بذاتها — يظهر الملف في السجل عند ربطه بمنتج أو بانر. قيم الأسرار لا تُكتب هنا أبدًا.'),
        ]);
    }

    /**
     * Narrow the log to the acting grant's storefronts, plus the shop-wide rows (🟡-2).
     *
     * `storefront_id IS NULL` is INCLUDED, and that is the opposite of what the order queue does.
     * An order always belongs to a storefront, so a NULL there would be a gap. An activity row often
     * legitimately has none — a permission grant, a unit merge, a lookup edit are shop-wide — and
     * excluding them would make a scoped administrator's own shop-wide actions vanish from the log
     * they are reading to check what they did.
     */
    private static function applyStorefrontScope(Builder $query): void
    {
        $user = request()->user();
        if ($user === null) {
            // No session reaches this screen (the route is gated), so this is the belt behind the
            // brace — and it is the right way round: see nothing, not everything.
            $query->whereRaw('1 = 0');

            return;
        }

        $scope = app(Roles::class)->storefrontScope($user);
        if ($scope === null) {
            return;                                  // an unscoped grant sees the whole log
        }

        $ids = [];
        foreach ($scope as $id) {
            $ids[] = Coerce::int($id);
        }

        $query->where(function (Builder $scoped) use ($ids): void {
            // `[0]` for a grant that names no storefront: no row carries storefront 0, so only the
            // shop-wide rows remain — which is what "scoped to nothing" has to mean.
            $scoped->whereIn('a.storefront_id', $ids === [] ? [0] : $ids)
                ->orWhereNull('a.storefront_id');
        });
    }

    /**
     * @param  array<string, string|null>  $filters
     */
    private static function applyFilters(Builder $query, array $filters): void
    {
        $userId = Coerce::nint($filters['user_id'] ?? null);
        if ($userId !== null) {
            $query->where('a.user_id', $userId);
        }

        $action = Coerce::nstr($filters['action'] ?? null);
        if ($action !== null && $action !== '') {
            $query->where('a.action', $action);
        }

        $type = Coerce::nstr($filters['subject_type'] ?? null);
        if ($type !== null && $type !== '') {
            $query->where('a.subject_type', $type);
        }

        // §4.2: the record's id ("what happened to order 4471") and the shop. A storefront filter
        // narrows WITHIN the grant's scope (`applyStorefrontScope` ran first); it cannot widen it.
        $subjectId = Coerce::nint($filters['subject_id'] ?? null);
        if ($subjectId !== null) {
            $query->where('a.subject_id', $subjectId);
        }

        $storefrontId = Coerce::nint($filters['storefront_id'] ?? null);
        if ($storefrontId !== null) {
            $query->where('a.storefront_id', $storefrontId);
        }

        $from = Coerce::nstr($filters['from'] ?? null);
        if ($from !== null && $from !== '') {
            $query->where('a.created_at', '>=', CairoTime::dayStart($from) ?? $from.' 00:00:00');
        }

        $to = Coerce::nstr($filters['to'] ?? null);
        if ($to !== null && $to !== '') {
            $query->where('a.created_at', '<=', CairoTime::dayEnd($to) ?? $to.' 23:59:59');
        }

        match (Coerce::nstr($filters['kind'] ?? null)) {
            // a price moved: the regular price, the sale price, or a storefront's override of either
            'price' => $query->where(function (Builder $q): void {
                foreach (['selling_price', 'sale_price', 'price_override', 'sale_price_override'] as $field) {
                    $q->orWhere('a.changes', 'like', '%"'.$field.'"%');
                }
            }),
            // the stock moved: a person's adjustment (the system's own movements are the stock ledger's, and the
            // product's History tab shows both)
            'stock' => $query->where(function (Builder $q): void {
                $q->where('a.action', ActivityLog::ADJUSTED)
                    ->orWhere('a.changes', 'like', '%"stock_express"%')
                    ->orWhere('a.changes', 'like', '%"stock_market"%');
            }),
            // written inside a bulk action (tagged), or a batch row with no single subject
            'bulk' => $query->where(fn (Builder $q) => $q->whereNotNull('a.context')->orWhereNull('a.subject_id')),
            'login' => $query->where('a.action', ActivityLog::LOGIN),
            default => null,
        };
    }

    /**
     * The people who appear in the log — from the LOG, not from the user list.
     *
     * A filter offering somebody who has never done anything is a control that always returns
     * nothing, and the point of this list is "whose work can I look at".
     *
     * @return list<array{value: string, label: string}>
     */
    /**
     * The CURRENT name of every record this page's rows point at, keyed `type:id`.
     *
     * Only the two subject types whose names are translated — products and categories. Everything
     * else the log records (a payment contract, a shipping governorate, a user) is stored with one
     * name, so there is nothing to choose between and the captured snapshot is already right.
     *
     * A row whose subject is gone is simply absent from the map, and the caller keeps the snapshot.
     * That is the whole point: this improves the reading of a live record without touching the one
     * thing an audit trail must never lose.
     *
     * @param  list<object>  $rows
     * @return array<string, string>
     */
    private static function currentNames(array $rows): array
    {
        $products = [];
        $categories = [];

        foreach ($rows as $raw) {
            $row = Row::cast($raw);
            $id = Row::nint($row, 'subject_id');
            if ($id === null) {
                continue;
            }

            if (Row::str($row, 'subject_type') === 'catalog_products') {
                $products[] = $id;
            } elseif (Row::str($row, 'subject_type') === 'storefront_categories') {
                $categories[] = $id;
            }
        }

        $out = [];

        if ($products !== []) {
            foreach (
                DB::table('catalog_product_translations')
                    ->whereIn('product_id', $products)
                    ->whereIn('locale', ['ar', 'en'])
                    ->get(['product_id', 'locale', 'title']) as $raw
            ) {
                $row = Row::cast($raw);
                $key = 'catalog_products:'.Row::int($row, 'product_id');
                $out[$key] ??= ['ar' => null, 'en' => null];
                $out[$key][Row::str($row, 'locale')] = Row::nstr($row, 'title');
            }
        }

        if ($categories !== []) {
            foreach (
                DB::table('storefront_category_translations')
                    ->whereIn('storefront_category_id', $categories)
                    ->whereIn('locale', ['ar', 'en'])
                    ->get(['storefront_category_id', 'locale', 'name']) as $raw
            ) {
                $row = Row::cast($raw);
                $key = 'storefront_categories:'.Row::int($row, 'storefront_category_id');
                $out[$key] ??= ['ar' => null, 'en' => null];
                $out[$key][Row::str($row, 'locale')] = Row::nstr($row, 'name');
            }
        }

        $picked = [];
        foreach ($out as $key => $pair) {
            $name = LocalisedName::pick(
                is_string($pair['ar']) ? $pair['ar'] : null,
                is_string($pair['en']) ? $pair['en'] : null,
            );
            if ($name !== '') {
                $picked[$key] = $name;
            }
        }

        return $picked;
    }

    /**
     * The shops, for the storefront filter — every row, so a disabled shop's history stays reachable.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function storefronts(): array
    {
        $out = [];
        foreach (DB::table('storefronts')->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $out[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }

        return $out;
    }

    /** @return list<array{value: string, label: string}> */
    private static function actors(): array
    {
        $out = [];
        foreach (
            DB::table(ActivityLog::TABLE)->whereNotNull('user_id')
                ->select(['user_id', 'user_name'])->distinct()->orderBy('user_name')->get() as $raw
        ) {
            $row = Row::cast($raw);
            $out[] = [
                'value' => (string) Row::int($row, 'user_id'),
                'label' => Row::nstr($row, 'user_name') ?? ('#'.Row::int($row, 'user_id')),
            ];
        }

        return $out;
    }

    /**
     * Subject types, as an allow-list for the filter.
     *
     * Hard-coded rather than `SELECT DISTINCT`: the allow-list is what `resolvedFilters()` validates
     * against, and deriving it from the data would mean a type nobody has touched yet cannot be
     * filtered for — including, on a fresh install, all of them.
     *
     * @return list<string>
     */
    private static function subjectTypes(): array
    {
        return [
            'catalog_products', 'catalog_product_variants', 'storefront_categories',
            'storefront_product', 'promotion_rules', 'storefront_payment_providers',
            'storefront_payment_methods', 'core_user_roles', 'shipping_cities',
            // The eight screens covered on 2026-10-05.
            'catalog_units', 'catalog_lookups', 'storefront_banners', 'storefronts',
            'core_user_preferences', 'media_files', 'users',
            /*
             * `orders` and `core_blogs` are WRITTEN to this log and were missing from the filter
             * (D-18, 2026-09-19) — so the subject the shop floor generates most, after products,
             * could not be selected here at all. Found while fixing `typeLabel`, which had the
             * same nine arms and the same two gaps: the list and the labels were copied from each
             * other, so they agreed about being wrong.
             */
            'orders', 'core_blogs',
            // The home page's rails (C-1 stage 4 slice C, 2026-09-29).
            'storefront_home_rails',
            // The re-engagement e-mail's settings (2026-10-01).
            'core_reengagement_settings',
            // The brand and category page texts (M1y, 2026-10-30).
            'core_seo_texts',
            // Product groups (2 Jan 2027).
            'catalog_product_groups',
            // The ad catalog (2 Jan 2027).
            'storefront_ad_catalog_items', 'storefront_ad_catalog_rules', 'storefront_ad_catalog_settings',
        ];
    }

    /** @return array<string, mixed> */
    private static function changesOf(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? Coerce::arr($decoded) : [];
    }

    /** @param array<string, mixed> $changes */
    private static function summarise(array $changes): string
    {
        $parts = [];
        foreach ($changes as $field => $change) {
            $from = Coerce::arr($change)['from'] ?? null;
            $to = Coerce::arr($change)['to'] ?? null;
            $parts[] = $field.': '.self::scalar($from).' ← '.self::scalar($to);
        }

        return implode(' | ', $parts);
    }

    private static function scalar(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return is_scalar($value) ? (string) $value : '…';
    }

    /** @var list<string> the kinds of change the log can be filtered by (M1w) */
    public const KINDS = ['price', 'stock', 'bulk', 'login'];

    private static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'price' => ManageText::t('activity.kind_price', 'تغيير سعر'),
            'stock' => ManageText::t('activity.kind_stock', 'تغيير مخزون'),
            'bulk' => ManageText::t('activity.kind_bulk', 'تغيير جماعي'),
            default => ManageText::t('activity.kind_login', 'تسجيل دخول'),
        };
    }

    /**
     * The products (and their variants) a search term names: SKU exact first, then any part of the SKU, the internal
     * code or the title in either language. Capped at 500 products — a term that matches more is too broad to be a
     * product search, and the label and user search still apply.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function productsMatching(string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return [[], []];
        }
        $like = '%'.addcslashes($term, '%_\\').'%';
        $ids = Coerce::intList(DB::table('catalog_products')
            ->where(fn (Builder $q) => $q->where('sku', $term)->orWhere('wa_code', $term)
                ->orWhere('sku', 'like', $like)->orWhere('wa_code', 'like', $like))
            ->limit(500)->pluck('id'));
        if (count($ids) < 500) {
            $ids = array_values(array_unique(array_merge($ids, Coerce::intList(DB::table('catalog_product_translations')
                ->where('title', 'like', $like)->limit(500 - count($ids))->pluck('product_id')))));
        }
        if ($ids === []) {
            return [[], []];
        }

        return [$ids, Coerce::intList(DB::table('catalog_product_variants')->whereIn('product_id', $ids)->pluck('id'))];
    }

    /**
     * The LABEL for a stored action.
     *
     * The stored `action` column is vocabulary — `created`, `granted` — and nothing here touches it;
     * this is only what the screen calls it. `default` deliberately returns the raw value: a row
     * written by a future writer should read as the word it stored rather than as a blank.
     */
    private static function actionLabel(string $action): string
    {
        return match ($action) {
            ActivityLog::CREATED => ManageText::t('activity.action_created', 'إنشاء'),
            ActivityLog::UPDATED => ManageText::t('activity.action_updated', 'تعديل'),
            ActivityLog::DELETED => ManageText::t('activity.action_deleted', 'حذف'),
            ActivityLog::RESTORED => ManageText::t('activity.action_restored', 'استرجاع'),
            ActivityLog::ADJUSTED => ManageText::t('activity.action_adjusted', 'تعديل مخزون'),
            ActivityLog::GRANTED => ManageText::t('activity.action_granted', 'منح صلاحية'),
            ActivityLog::REVOKED => ManageText::t('activity.action_revoked', 'سحب صلاحية'),
            ActivityLog::LOGIN => ManageText::t('activity.action_login', 'تسجيل دخول'),
            default => $action,
        };
    }

    /**
     * The LABEL for a stored subject type.
     *
     * The match ARMS are table names — the values the writers put in `subject_type` — and they stay
     * exactly as they are. Only the right-hand side is operator text. A type with no label falls
     * through to the table name, which is honest: better a reader sees `catalog_specs` than nothing.
     */
    private static function typeLabel(string $type): string
    {
        return match ($type) {
            'catalog_products' => ManageText::t('banners.target_product', 'منتج'),
            'catalog_product_variants' => ManageText::t('activity.type_variant', 'متغيّر'),
            'storefront_categories' => ManageText::t('common.category', 'تصنيف'),
            'storefront_product' => ManageText::t('activity.type_placement', 'عرض وترتيب'),
            'promotion_rules' => ManageText::t('activity.type_promotion_rule', 'قاعدة ترويجية'),
            'storefront_payment_providers' => ManageText::t('activity.type_payment_provider', 'عقد دفع'),
            /*
             * This one STAYS, and the record of why is worth more than the line.
             *
             * It was removed on 2026-10-05 on a report that nothing ever wrote it — that a method
             * change was recorded against its PROVIDER. That report was wrong. `PaymentSettingsController`
             * writes this exact subject type from three actions (add, edit, delete a method), and
             * has since the payments screen was built. The grep that produced the finding looked
             * for the type in the controllers being CHANGED that day and concluded from its absence
             * there that nothing wrote it anywhere.
             *
             * The lesson is the one this whole round is about: a filter entry with no rows behind
             * it and a filter entry whose rows nobody has produced YET look identical from the
             * screen. Only the writers can tell you which it is, and only a grep across all of
             * them counts as having looked.
             */
            'storefront_payment_methods' => ManageText::t('activity.type_payment_method', 'طريقة دفع'),
            'core_user_roles' => ManageText::t('activity.type_permission', 'صلاحية'),
            'shipping_cities' => ManageText::t('activity.type_shipping_price', 'سعر شحن'),
            // ── The eight screens that recorded nothing until 2026-10-05 ────────────────
            'catalog_units' => ManageText::t('activity.type_unit', 'وحدة قياس'),
            /*
             * ONE type for TWELVE lists — brands, colours, materials, shapes, genders, features,
             * sizes, movements, closures, display types, grades — because the question somebody
             * asks is "who deleted this brand", and the row's LABEL answers it by naming the list
             * and the row. Twelve subject types would be twelve filter entries and twelve English
             * strings for a screen most people touch twice a year.
             */
            'catalog_lookups' => ManageText::t('activity.type_lookup', 'عنصر قائمة'),
            'storefront_banners' => ManageText::t('activity.type_banner', 'بانر'),
            'storefronts' => ManageText::t('activity.type_storefront', 'إعدادات متجر'),
            'core_user_preferences' => ManageText::t('activity.type_preference', 'تفضيلات حساب'),
            /*
             * Accounts, as of 2026-09-20. Core writes `users` for exactly two operations —
             * creating a dashboard account and changing a password — so those are the only
             * rows this type can ever hold. The password VALUE is never among them:
             * `ActivityLog::REDACTED_FIELDS` matches the field name and stores a marker.
             */
            'users' => ManageText::t('activity.type_account', 'حساب'),
            'media_files' => ManageText::t('activity.type_media', 'ملفات وسائط'),
            'orders' => ManageText::t('common.order', 'طلب'),
            'core_blogs' => ManageText::t('activity.type_blog', 'مقال'),
            'storefront_home_rails' => ManageText::t('activity.type_home_rail', 'شريط الصفحة الرئيسية'),
            'core_reengagement_settings' => ManageText::t('reengagement.title', 'رسائل العودة'),
            'core_seo_texts' => ManageText::t('activity.type_seo_text', 'نص صفحة'),
            'catalog_product_groups' => ManageText::t('groups.activity', 'مجموعة منتجات'),
            'storefront_ad_catalog_items' => ManageText::t('ad_catalog.activity_item', 'منتج في كتالوج الإعلانات'),
            'storefront_ad_catalog_rules' => ManageText::t('ad_catalog.activity_rule', 'قاعدة كتالوج الإعلانات'),
            'storefront_ad_catalog_settings' => ManageText::t('ad_catalog.activity_settings', 'إعداد كتالوج الإعلانات'),
            default => $type,
        };
    }

    /**
     * Accounts that still exist, as id => true.
     *
     * Asked once per page. The alternative — a join — would DROP rows whose user is gone, which is
     * the opposite of what a log is for: the entry about a deleted administrator's last act is
     * precisely the one somebody will come looking for.
     *
     * @return array<int, true>
     */
    private static function livingUsers(): array
    {
        $out = [];
        foreach (DB::table('users')->pluck('id') as $id) {
            if (is_numeric($id)) {
                $out[(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * Who to show for this row.
     *
     * Three cases, and they are genuinely different facts:
     *
     *  • **no user at all** (`user_id IS NULL`) — a CLI run, a scheduled job, an importer. The log
     *    says nobody was logged in, and "النظام" says exactly that. It is NOT relabelled as a
     *    person: attributing an unattributed act to a named human would be the log asserting
     *    something it never recorded, which is the one thing this table must never do.
     *  • **a user who is gone** — the name captured at write time still reads correctly, and the
     *    screen marks the account as deleted so nobody hunts for it in the users list.
     *  • **a user who is still here** — their name, as it was then.
     *
     * @param  array<int, true>  $living
     */
    private static function actorLabel(?int $userId, ?string $capturedName, array $living): string
    {
        if ($userId === null) {
            return ManageText::t('common.system', 'النظام');
        }

        $name = $capturedName ?? ('#'.$userId);

        // The captured name is DATA and goes in as a `:name` placeholder, so the parenthetical can
        // move to wherever the language puts it instead of being glued to the end of the name.
        return isset($living[$userId])
            ? $name
            : ManageText::t('activity.actor_deleted', ':name (حساب محذوف)', ['name' => $name]);
    }
}
