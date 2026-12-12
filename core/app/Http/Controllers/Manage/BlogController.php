<?php

namespace App\Http\Controllers\Manage;

use App\Domain\Activity\ActivityLog;
use App\Domain\Content\ArticleGate;
use App\Domain\Content\BlogPublisher;
use App\Domain\Content\BlogSafety;
use App\Domain\Content\BlogWriter;
use App\Storefront\ImageUrl;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\FullReplace;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /manage/blogs — the articles screen (item 14, developer 2026-09-18).
 *
 * ── What this is, and what it deliberately is not ────────────────────────────────────────────
 *
 * The developer scoped it: *"list, create, edit, publish/unpublish, with Arabic and English fields
 * and the SEO fields. NO image gallery for now — a single cover image is enough."*
 *
 * So: one list, one form, one publish toggle, one cover. No author, no categories, no tags, no
 * comments, no scheduling. Each of those is a decision somebody would have to make and nobody has.
 *
 * ── Core-owned, not legacy ───────────────────────────────────────────────────────────────────
 *
 * The legacy `blogs` tables are empty and carry no slug, no published flag and no SEO fields, and
 * core may not write legacy tables anyway (AGENTS §3; the `legacy` connection runs read-only). So
 * articles live in `core_blogs` + `core_blog_translations`, which are DASHBOARD-OWNED and therefore
 * survive switch night's rebuild — see `CoreChecksumCommand::DASHBOARD_TABLES`.
 *
 * ── The storefront does not serve these yet ──────────────────────────────────────────────────
 *
 * This is the dashboard half only, which is what was asked for. Nothing in `App\Storefront` reads
 * `core_blogs`, so an article published here is written, stored and visible to the team, and no
 * customer can reach it until somebody builds the read endpoint and the page. That is stated on the
 * screen rather than left for a confused operator to discover.
 */
final class BlogController
{
    public function __construct(private readonly BlogWriter $blogs) {}

    public function index(): Response
    {
        return Inertia::render('Manage/Blogs/Index', [
            'rows' => self::rows(),
            // SEO Phase 5 (2026-11-14): per shop, whether publishing is paused, the days of articles queued, and the
            // safety net's latest alerts (BlogSafety)
            'publishing' => self::publishing(),
            /*
             * The one thing this screen owes an operator that it cannot do anything about: an
             * article published here does not yet appear on the storefront, because no read
             * endpoint serves it. Said on the screen so nobody publishes one and then goes looking
             * for it on the site.
             */
            'storefront_note' => ManageText::t(
                'blogs.served_on_storefront',
                'المقال المنشور يظهر للعملاء في صفحة المقالات على موقع المتجر الذي اخترته له، بالعربية والإنجليزية. المسودة لا تظهر.',
            ),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Manage/Blogs/Form', [
            'blog' => null,
            'storefronts' => self::storefrontOptions(),
            'assetBase' => config()->string('storefront.asset_base'),
        ]);
    }

    public function edit(int $blog): Response
    {
        $row = self::one($blog);
        abort_if($row === null, 404);

        return Inertia::render('Manage/Blogs/Form', [
            'blog' => $row,
            'storefronts' => self::storefrontOptions(),
            // The preview shows our own uploaded images on this host — the same host the image
            // upload answers with (ImageUrl::src), so a picture the team just added appears at once.
            'assetBase' => config()->string('storefront.asset_base'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Coerce::arr($request->validate(BlogWriter::rules()));
        // PUBLISH NOW runs the quality gate (D1): the text is saved as a draft first and published only if it passes
        $publish = (bool) ($data['is_published'] ?? false);
        $id = $this->blogs->save(null, ['is_published' => false] + $data);

        ActivityLog::record(
            'core_blogs', $id, ActivityLog::CREATED,
            [], self::logFields($id),
            label: self::label($id),
        );
        $refused = $publish ? $this->publishThroughGate($id) : null;

        // to the EDIT page either way: a refusal sent back to "create" would make a second article on the next send
        $to = redirect()->route('manage.blogs.edit', ['blog' => $id]);

        // an error bag only when something was refused: an empty one still reads as "errors" in the session
        return ($refused === null ? $to : $to->withErrors($refused))
            ->with('status', ManageText::t('blogs.created', 'تم إنشاء المقال.'));
    }

    public function update(Request $request, int $blog): RedirectResponse
    {
        abort_if(self::one($blog) === null, 404);

        // Replaces the article: a save that omits the English body clears it, exactly as the
        // product form's contract works ({@see FullReplace}).
        FullReplace::assert($request, ManageText::t('blogs.record', 'المقال'), 'title.ar');

        $before = self::logFields($blog);
        $data = Coerce::arr($request->validate(BlogWriter::rules($blog)));
        // PUBLISH NOW runs the quality gate (D1): an article going live from the form is saved, then gated
        $wasPublished = DB::table('core_blogs')->where('id', $blog)->value('status') === 'published';
        $publish = (bool) ($data['is_published'] ?? false) && ! $wasPublished;
        $this->blogs->save($blog, $publish ? ['is_published' => false] + $data : $data);
        // a SCHEDULED article whose text changed is gated again (publish-due checks nothing): failing, it goes back to
        // the drafts with the reasons, rather than going live unchecked at its time
        $refused = null;
        if (! $publish && DB::table('core_blogs')->where('id', $blog)->value('status') === 'scheduled') {
            $gate = app(ArticleGate::class)->check($blog);
            if (! $gate['passed']) {
                DB::table('core_blogs')->where('id', $blog)->update(['status' => 'draft', 'publish_at' => null, 'updated_at' => now()]);
                $refused = ['publish_at' => ManageText::t('blogs.unscheduled_by_gate', 'أُلغيت جدولة المقال لأن النص بعد التعديل لم يجتز فحص الجودة:').' '
                    .implode(' · ', array_slice($gate['reasons'], 0, 12))];
            }
        }

        ActivityLog::record(
            'core_blogs', $blog, ActivityLog::UPDATED,
            $before, self::logFields($blog),
            label: self::label($blog),
        );
        $refused ??= $publish ? $this->publishThroughGate($blog) : null;

        $back = back();

        return ($refused === null ? $back : $back->withErrors($refused))->with('status', ManageText::t('blogs.saved', 'تم حفظ المقال.'));
    }

    /** Publish or unpublish from the LIST, without sending the whole article back. */
    public function publish(Request $request, int $blog): RedirectResponse
    {
        abort_if(self::one($blog) === null, 404);

        $data = Coerce::arr($request->validate(['is_published' => ['required', 'boolean']]));
        $before = self::logFields($blog);

        if ((bool) $data['is_published'] && DB::table('core_blogs')->where('id', $blog)->value('status') !== 'published') {
            // publish NOW through the quality gate (D1); it writes its own activity entry
            $refused = $this->publishThroughGate($blog);
            if ($refused !== null) {
                throw ValidationException::withMessages($refused);
            }
        } else {
            $this->blogs->setPublished($blog, (bool) $data['is_published']);
            ActivityLog::record(
                'core_blogs', $blog, ActivityLog::UPDATED,
                $before, self::logFields($blog),
                label: self::label($blog),
            );
        }

        return back()->with('status', (bool) $data['is_published']
            ? ManageText::t('blogs.published', 'تم نشر المقال.')
            : ManageText::t('blogs.unpublished', 'تم إلغاء نشر المقال.'));
    }

    /**
     * SCHEDULE / RESCHEDULE (D1, 2026-12-06): a date and time typed in CAIRO (stored UTC); a past time is refused; the
     * quality gate runs first and a failing article is not scheduled - its reasons are shown. blog:publish-due then
     * publishes it when the time comes, unless the shop's publishing is paused.
     */
    public function schedule(Request $request, int $blog): RedirectResponse
    {
        abort_if(self::one($blog) === null, 404);
        $data = Coerce::arr($request->validate(['publish_at' => ['required', 'string', 'max:32']]));
        $at = CairoTime::fromInput(Coerce::str($data['publish_at']));
        if ($at === null) {
            throw ValidationException::withMessages(['publish_at' => ManageText::t('blogs.schedule_bad_time', 'اكتب التاريخ والوقت بتوقيت القاهرة.')]);
        }
        if ($at <= now()->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['publish_at' => ManageText::t('blogs.schedule_past', 'هذا الوقت مضى. اختر وقتًا قادمًا (بتوقيت القاهرة).')]);
        }
        if (DB::table('core_blogs')->where('id', $blog)->value('status') === 'published') {
            throw ValidationException::withMessages(['publish_at' => ManageText::t('blogs.schedule_published', 'المقال منشور بالفعل. ألغِ النشر أولًا لجدولته.')]);
        }
        $gate = app(ArticleGate::class)->check($blog);
        if (! $gate['passed']) {
            throw ValidationException::withMessages(['publish_at' => self::gateMessage($gate['reasons'])]);
        }

        $before = self::logFields($blog);
        DB::table('core_blogs')->where('id', $blog)->update([
            'status' => 'scheduled', 'publish_at' => $at, 'published_at' => null,
            'publish_attempts' => 0, 'publish_error' => null, 'updated_at' => now(),
        ]);
        ActivityLog::record('core_blogs', $blog, ActivityLog::UPDATED, $before, self::logFields($blog), label: self::label($blog));

        return back()->with('status', ManageText::t('blogs.scheduled_ok', 'جُدول المقال: :date (بتوقيت القاهرة).', ['date' => CairoTime::show($at, 'Y-m-d H:i') ?? '']));
    }

    /** UNSCHEDULE back to a draft (D1): a scheduled or held article leaves the queue. */
    public function unschedule(int $blog): RedirectResponse
    {
        abort_if(self::one($blog) === null, 404);
        $status = DB::table('core_blogs')->where('id', $blog)->value('status');
        if (! in_array($status, ['scheduled', 'held'], true)) {
            throw ValidationException::withMessages(['publish_at' => ManageText::t('blogs.unschedule_not_scheduled', 'المقال ليس مجدولًا.')]);
        }

        $before = self::logFields($blog);
        DB::table('core_blogs')->where('id', $blog)->update([
            'status' => 'draft', 'publish_at' => null, 'publish_attempts' => 0, 'publish_error' => null, 'updated_at' => now(),
        ]);
        ActivityLog::record('core_blogs', $blog, ActivityLog::UPDATED, $before, self::logFields($blog), label: self::label($blog));

        return back()->with('status', ManageText::t('blogs.unscheduled_ok', 'أُعيد المقال إلى المسودات.'));
    }

    /**
     * Publish NOW through the quality gate (D1). Null when published; else the errors to show.
     *
     * @return array<string, string>|null
     */
    private function publishThroughGate(int $blog): ?array
    {
        $hasBody = DB::table('core_blog_translations')->where('blog_id', $blog)->whereNotNull('body')->where('body', '<>', '')->exists();
        if (! $hasBody) {
            // returned, not thrown: store() has already saved the draft, and a thrown error would send the team back to
            // "create" where the next send makes a second article
            return ['is_published' => ManageText::t('blogs.publish_needs_body', 'لا يمكن نشر مقال بلا نص. اكتب المحتوى أولاً، أو احفظه كمسودة وانشره لاحقًا.')];
        }
        $gate = app(ArticleGate::class)->check($blog);
        if (! $gate['passed']) {
            return ['is_published' => self::gateMessage($gate['reasons'])];
        }
        $before = self::logFields($blog);
        $this->blogs->setPublished($blog, true);
        ActivityLog::record('core_blogs', $blog, ActivityLog::UPDATED, $before, self::logFields($blog), label: self::label($blog));

        return null;
    }

    /** @param  list<string>  $reasons */
    private static function gateMessage(array $reasons): string
    {
        return ManageText::t('blogs.gate_refused', 'لم يجتز المقال فحص الجودة، فلم يُنشر ولم يُجدول:').' '.implode(' · ', array_slice($reasons, 0, 12))
            .(count($reasons) > 12 ? ' …' : '');
    }

    public function destroy(int $blog): RedirectResponse
    {
        abort_if(self::one($blog) === null, 404);

        $before = self::logFields($blog);
        $label = self::label($blog);
        $this->blogs->delete($blog);

        ActivityLog::record('core_blogs', $blog, ActivityLog::DELETED, $before, [], label: $label);

        return redirect()
            ->route('manage.blogs.index')
            ->with('status', ManageText::t('blogs.deleted', 'تم حذف المقال.'));
    }

    // ── reads ────────────────────────────────────────────────────────────────────────────────

    /**
     * The list: newest first, with DRAFTS at the top.
     *
     * A draft is the row somebody is coming back to, so it is the row that should be in front of
     * them. A published article is finished and only wants finding.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(): array
    {
        $out = [];
        foreach (
            DB::table('core_blogs as b')
                ->leftJoin('core_blog_translations as ar', function (JoinClause $join): void {
                    $join->on('ar.blog_id', '=', 'b.id')->where('ar.locale', '=', 'ar');
                })
                ->leftJoin('core_blog_translations as en', function (JoinClause $join): void {
                    $join->on('en.blog_id', '=', 'b.id')->where('en.locale', '=', 'en');
                })
                ->orderByRaw('b.published_at IS NULL DESC')
                ->orderByDesc('b.published_at')
                ->orderByDesc('b.id')
                ->leftJoin('storefronts as s', 's.id', '=', 'b.storefront_id')
                ->get([
                    'b.id', 'b.slug', 'b.cover_path', 'b.published_at', 'b.updated_at', 's.name as storefront_name',
                    'b.status', 'b.publish_at', 'b.gate_report', 'b.publish_error', 'b.needs_update_reasons',
                    'ar.title as title_ar', 'en.title as title_en',
                    'ar.body as body_ar', 'en.body as body_en',
                ]) as $raw
        ) {
            $row = Row::cast($raw);
            $cover = Row::nstr($row, 'cover_path');
            $publishedAt = Row::nstr($row, 'published_at');

            $out[] = [
                'id' => Row::int($row, 'id'),
                'slug' => Row::str($row, 'slug'),
                'title' => [
                    'ar' => Row::nstr($row, 'title_ar') ?? '',
                    'en' => Row::nstr($row, 'title_en') ?? '',
                ],
                'cover' => $cover === null ? null : ImageUrl::src($cover),
                'storefront' => Row::nstr($row, 'storefront_name'),
                'is_published' => $publishedAt !== null,
                'published_at' => $publishedAt,
                'updated_at' => CairoTime::show(Row::nstr($row, 'updated_at')),
                /*
                 * Whether it COULD be published — the same rule the writer enforces, so the list's
                 * toggle is disabled rather than clicked and refused. The refusal still stands on
                 * the server; this only stops the operator finding out by being told no.
                 */
                'has_body' => (Row::nstr($row, 'body_ar') ?? '') !== '' || (Row::nstr($row, 'body_en') ?? '') !== '',
                // SEO Phase 3 (2026-11-14): where the article is in the queue — its status, when it goes live (Cairo
                // time; stored in UTC), and why it is held, failed to publish, or needs an update
                'status' => Row::nstr($row, 'status') ?? ($publishedAt !== null ? 'published' : 'draft'),
                'publish_at' => self::cairo(Row::nstr($row, 'publish_at')),
                'problems' => self::problems($row),
            ];
        }

        return $out;
    }

    /** @return list<array{storefront: string, paused: bool, queue_days: float, alerts: list<array{reason: string, message: string, at: string, paused: bool}>}> */
    private static function publishing(): array
    {
        $queues = BlogPublisher::queueDays();
        $out = [];
        foreach (DB::table('storefronts')->where('is_active', 1)->orderBy('id')->get(['id', 'name']) as $raw) {
            $r = Row::cast($raw);
            $id = Row::int($r, 'id');
            $out[] = ['storefront' => Row::str($r, 'name'), 'paused' => BlogPublisher::paused($id), 'queue_days' => $queues[$id] ?? 0.0, 'alerts' => BlogSafety::alerts($id)];
        }

        return $out;
    }

    private static function cairo(?string $db): ?string
    {
        return CairoTime::show($db, 'Y-m-d H:i');   // the one display helper (B4)
    }

    /**
     * The reasons an article needs attention, in the order an operator acts on them: failed to publish, held by the
     * quality gate, its text no longer matches the catalogue.
     *
     * @return list<string>
     */
    private static function problems(\stdClass $row): array
    {
        $out = [];
        $error = Row::nstr($row, 'publish_error');
        if ($error !== null && $error !== '') {
            $out[] = $error;
        }
        foreach (['gate_report', 'needs_update_reasons'] as $col) {
            $decoded = json_decode(Row::nstr($row, $col) ?? '[]', true);
            if ($col === 'gate_report' && is_array($decoded)) {
                $decoded = array_merge(...array_map(fn ($l): array => Coerce::arr(Coerce::arr($l)['reasons'] ?? []), array_values($decoded)));
            }
            foreach (is_array($decoded) ? $decoded : [] as $reason) {
                if (is_string($reason) && $reason !== '') {
                    $out[] = $reason;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * One article, in the shape the form edits.
     *
     * @return array<string, mixed>|null
     */
    private static function one(int $id): ?array
    {
        $row = DB::table('core_blogs')->where('id', $id)->first();
        if (! is_object($row)) {
            return null;
        }
        $blog = Row::cast($row);

        $titles = ['ar' => '', 'en' => ''];
        $bodies = ['ar' => '', 'en' => ''];
        $metaTitles = ['ar' => '', 'en' => ''];
        $metaDescriptions = ['ar' => '', 'en' => ''];

        foreach (DB::table('core_blog_translations')->where('blog_id', $id)->get() as $raw) {
            $translation = Row::cast($raw);
            $locale = Row::str($translation, 'locale');
            if (! in_array($locale, BlogWriter::LOCALES, true)) {
                continue;
            }
            $titles[$locale] = Row::nstr($translation, 'title') ?? '';
            $bodies[$locale] = Row::nstr($translation, 'body') ?? '';
            $metaTitles[$locale] = Row::nstr($translation, 'meta_title') ?? '';
            $metaDescriptions[$locale] = Row::nstr($translation, 'meta_description') ?? '';
        }

        $cover = Row::nstr($blog, 'cover_path');
        // the hero picture (2026-11-17): who chose it, and the product it shows
        $heroSource = property_exists($blog, 'hero_source') ? Row::nstr($blog, 'hero_source') : null;
        $heroImage = property_exists($blog, 'hero_image_id') ? Row::nint($blog, 'hero_image_id') : null;
        $heroProduct = null;
        if ($heroImage !== null) {
            $pid = DB::table('catalog_product_images')->where('id', $heroImage)->value('product_id');
            if (is_numeric($pid)) {
                $name = DB::table('catalog_product_translations')->where('product_id', (int) $pid)->where('locale', 'en')->value('title');
                $heroProduct = ['id' => (int) $pid, 'title' => is_string($name) ? $name : ''];
            }
        }

        return [
            'id' => Row::int($blog, 'id'),
            'slug' => Row::str($blog, 'slug'),
            'storefront_id' => Row::int($blog, 'storefront_id'),
            'cover_path' => $cover,
            'cover_url' => $cover === null ? null : ImageUrl::src($cover),
            'hero_source' => $heroSource,
            'hero_product' => $heroProduct,
            // 'text' for an article written before the Markdown editor (M2d), 'markdown' after.
            'body_format' => Row::nstr($blog, 'body_format') === 'markdown' ? 'markdown' : 'text',
            'is_published' => Row::nstr($blog, 'published_at') !== null,
            'published_at' => CairoTime::show(Row::nstr($blog, 'published_at')),
            'title' => $titles,
            'body' => $bodies,
            'meta_title' => $metaTitles,
            'meta_description' => $metaDescriptions,
        ];
    }

    /**
     * What the activity log records about an article.
     *
     * The BODY is deliberately not in here. An article is long-form text and two revisions of it
     * would fill the log with a diff nobody reads; the log answers "who changed this article, and
     * did they publish it", which is what somebody actually asks.
     *
     * @return array<string, mixed>
     */
    private static function logFields(int $id): array
    {
        $row = DB::table('core_blogs')->where('id', $id)->first(['slug', 'storefront_id', 'published_at', 'cover_path', 'status', 'publish_at']);
        if (! is_object($row)) {
            return [];
        }
        $blog = Row::cast($row);

        // stored values (UTC): the activity log keeps data as stored; its screen shows the entry's own time in Cairo
        return [
            'slug' => Row::str($blog, 'slug'),
            'storefront_id' => Row::int($blog, 'storefront_id'),
            'published_at' => Row::nstr($blog, 'published_at'),
            'cover_path' => Row::nstr($blog, 'cover_path'),
            'status' => Row::nstr($blog, 'status'),
            'publish_at' => Row::nstr($blog, 'publish_at'),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function storefrontOptions(): array
    {
        $out = [];
        foreach (DB::table('storefronts')->where('is_active', true)->orderBy('id')->get(['id', 'name']) as $raw) {
            $row = Row::cast($raw);
            $out[] = ['value' => (string) Row::int($row, 'id'), 'label' => Row::str($row, 'name')];
        }

        return $out;
    }

    /** The Arabic title, which is what the log's reader recognises. */
    private static function label(int $id): ?string
    {
        $title = DB::table('core_blog_translations')
            ->where('blog_id', $id)->where('locale', 'ar')->value('title');

        return Coerce::nstr($title);
    }
}
