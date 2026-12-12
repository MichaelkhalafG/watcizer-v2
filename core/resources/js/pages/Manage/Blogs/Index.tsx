import { Link, router, usePage } from "@inertiajs/react";
import { QuickSearch, matchesTerm, useQueryTerm } from "@/components/table/QuickSearch";
import { Input, Select } from "@/components/ui/input";
import { CalendarClock, Pencil, Plus } from "lucide-react";
import { useState } from "react";

import ManageLayout from "@/layouts/ManageLayout";
import { ConfirmAction } from "@/components/manage/ConfirmAction";
import { ProductName } from "@/components/manage/ProductName";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Num } from "@/components/ui/bidi";
import { Switch } from "@/components/ui/switch";
import { useLocale, useT } from "@/lib/i18n";
import { titleOrCode } from "@/lib/title";
import type { SharedProps } from "@/types";

interface Row {
    id: number;
    slug: string;
    title: { ar: string; en: string };
    cover: string | null;
    /** The storefront that shows it (articles are per storefront since 2026-10-01). */
    storefront: string | null;
    is_published: boolean;
    published_at: string | null;
    updated_at: string | null;
    /** Whether it COULD be published — the same rule the writer enforces on the server. */
    has_body: boolean;
    /** SEO Phase 3 (2026-11-14): draft, checked, scheduled, published or held — and when it goes live (Cairo time). */
    status: string;
    publish_at: string | null;
    /** why it is held, failed to publish, or needs an update */
    problems: string[];
}

/** Per shop (SEO Phase 5): publishing paused, the days of articles queued, the safety net's latest alerts. */
interface Publishing {
    storefront: string;
    paused: boolean;
    queue_days: number;
    alerts: Array<{ reason: string; message: string; at: string; paused: boolean }>;
}

/**
 * /manage/blogs — the articles list (item 14, developer 2026-09-18).
 *
 * ── Drafts first ─────────────────────────────────────────────────────────────────────────────
 *
 * The server orders unpublished articles to the top. A draft is the row somebody is coming back to;
 * a published article is finished and only wants finding. That is the opposite of a product list,
 * where the finished rows are the work — and the difference is that an article is written once.
 *
 * ── The publish switch is disabled when there is nothing to read ─────────────────────────────
 *
 * `BlogWriter` refuses to publish an article with no body, and the refusal stands on the server
 * whatever this screen does. The switch is disabled so nobody learns the rule by being told no,
 * with the reason on the control — the same shape as every other refusal in this dashboard.
 */
export default function BlogsIndex({
    rows: allRows,
    storefront_note,
    publishing = [],
}: {
    rows: Row[];
    storefront_note: string;
    publishing?: Publishing[];
}) {
    const t = useT();
    const locale = useLocale();
    const { errors } = usePage<SharedProps>().props;
    // M1x: search by title or link, and filter by storefront and status — all on the page, kept in the URL
    const [term, setTerm] = useQueryTerm();
    const [status, setStatus] = useQueryTerm("status");
    const [shop, setShop] = useQueryTerm("storefront");
    const shops = Array.from(new Set(allRows.map((row) => row.storefront).filter((name): name is string => name !== null)));
    const rows = allRows.filter(
        (row) =>
            matchesTerm(term, ...Object.values(row.title), row.slug) &&
            (status === "" ||
                (status === "scheduled" || status === "held" ? row.status === status : (status === "published") === row.is_published)) &&
            (shop === "" || row.storefront === shop),
    );

    return (
        <ManageLayout
            title={t("nav.blogs", "المقالات")}
            crumbs={[
                { label: t("common.home", "الرئيسية"), href: "/manage" },
                { label: t("nav.blogs", "المقالات") },
            ]}
            actions={
                <Button asChild size="sm" className="gap-1.5">
                    <Link href="/manage/blogs/create">
                        <Plus className="h-4 w-4" />
                        {t("blogs.new", "مقال جديد")}
                    </Link>
                </Button>
            }
        >
            {/* Where a published article appears (2026-10-01: the storefront serves them now). */}
            <Alert tone="info" title={t("blogs.served_title", "أين تظهر المقالات")}>
                {storefront_note}
            </Alert>

            {/* SEO Phase 5 (2026-11-14): a paused shop, and the safety net's alerts (a held batch, a short queue, a search fall) */}
            {publishing
                .filter((p) => p.paused || p.alerts.length > 0)
                .map((p) => (
                    <Alert
                        key={p.storefront}
                        tone={p.paused ? "error" : "warning"}
                        title={
                            p.paused
                                ? t("blogs.publishing_paused", ":shop: النشر التلقائي متوقف", { shop: p.storefront })
                                : t("blogs.publishing_alert", ":shop: تنبيه النشر التلقائي", { shop: p.storefront })
                        }
                    >
                        <p>{t("blogs.queue_days", "المقالات المجدولة تكفي :days يوماً.", { days: p.queue_days })}</p>
                        <ul className="list-disc ps-5">
                            {p.alerts.map((a) => (
                                <li key={a.at + a.reason}>
                                    <span dir="auto">{a.message}</span>
                                </li>
                            ))}
                        </ul>
                    </Alert>
                ))}

            {errors.is_published ? (
                <Alert tone="error" title={t("common.action_failed", "تعذّر تنفيذ العملية")}>
                    <span dir="auto">{errors.is_published}</span>
                </Alert>
            ) : null}
            {errors.publish_at ? (
                <Alert tone="error" title={t("blogs.schedule_failed", "تعذّرت الجدولة")}>
                    <span dir="auto">{errors.publish_at}</span>
                </Alert>
            ) : null}

            {/* D1 (2026-12-06): what is scheduled, per shop, in Cairo time - the queue blog:publish-due works through */}
            <ScheduledList rows={allRows} />

            {allRows.length > 0 ? (
                <div className="flex flex-wrap items-start gap-2">
                    <QuickSearch
                        value={term}
                        onChange={setTerm}
                        placeholder={t("blogs.search_placeholder", "ابحث بالعنوان أو الرابط…")}
                        count={rows.length}
                        total={allRows.length}
                    />
                    <Select aria-label={t("blogs.filter_status", "الحالة")} className="w-40" value={status} onChange={(event) => setStatus(event.target.value)}>
                        <option value="">{t("blogs.all_statuses", "كل الحالات")}</option>
                        <option value="published">{t("blogs.published", "منشور")}</option>
                        <option value="draft">{t("blogs.draft", "مسودة")}</option>
                        <option value="scheduled">{t("blogs.scheduled", "مجدول")}</option>
                        <option value="held">{t("blogs.held", "موقوف")}</option>
                    </Select>
                    {shops.length > 1 ? (
                        <Select aria-label={t("common.storefront", "المتجر")} className="w-40" value={shop} onChange={(event) => setShop(event.target.value)}>
                            <option value="">{t("activity.all_storefronts", "كل المتاجر")}</option>
                            {shops.map((name) => (
                                <option key={name} value={name}>
                                    {name}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                </div>
            ) : null}

            {rows.length === 0 ? (
                <Card>
                    <CardContent className="py-12 text-center">
                        <p className="text-sm text-muted-foreground">
                            {t("blogs.empty", "لا توجد مقالات بعد.")}
                        </p>
                        <Button asChild size="sm" className="mt-4 gap-1.5">
                            <Link href="/manage/blogs/create">
                                <Plus className="h-4 w-4" />
                                {t("blogs.new", "مقال جديد")}
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            ) : (
                <div className="space-y-2">
                    {rows.map((row) => (
                        <Card key={row.id}>
                            <CardContent className="flex flex-wrap items-center gap-4 p-4">
                                <div className="h-16 w-24 shrink-0 overflow-hidden rounded border bg-muted/40">
                                    {row.cover === null ? (
                                        <div className="flex h-full w-full items-center justify-center p-1 text-center text-[10px] text-muted-foreground">
                                            {t("blogs.no_cover", "بلا صورة")}
                                        </div>
                                    ) : (
                                        <img
                                            src={row.cover}
                                            alt=""
                                            className="h-full w-full object-cover"
                                            loading="lazy"
                                        />
                                    )}
                                </div>

                                <div className="min-w-[14rem] flex-1 space-y-1">
                                    {/* The operator's own language, the other one marked (item 1b). */}
                                    <ProductName title={row.title} />
                                    <div className="font-mono text-[11px] text-muted-foreground">
                                        <Num>/{row.slug}</Num>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                                        {row.storefront ? <Badge variant="outline">{row.storefront}</Badge> : null}
                                        {row.is_published ? (
                                            <Badge variant="success">
                                                {t("blogs.published_badge", "منشور")}
                                            </Badge>
                                        ) : (
                                            <Badge variant="warning">
                                                {t("blogs.draft", "مسودة")}
                                            </Badge>
                                        )}
                                        {row.has_body ? null : (
                                            <Badge
                                                variant="destructive"
                                                title={t(
                                                    "blogs.publish_needs_body",
                                                    "لا يمكن نشر مقال بلا نص. اكتب المحتوى أولاً، أو احفظه كمسودة وانشره لاحقًا.",
                                                )}
                                            >
                                                {t("blogs.no_body", "بلا نص")}
                                            </Badge>
                                        )}
                                        {row.published_at === null ? null : (
                                            <span className="text-xs text-muted-foreground">
                                                {t("blogs.published_on", "نُشر في :date", {
                                                    date: row.published_at,
                                                })}
                                            </span>
                                        )}
                                        {row.status === "scheduled" && row.publish_at ? (
                                            <Badge variant="outline">{t("blogs.scheduled_for", "مجدول: :date (بتوقيت القاهرة)", { date: row.publish_at })}</Badge>
                                        ) : null}
                                        {row.status === "held" ? <Badge variant="destructive">{t("blogs.held", "موقوف")}</Badge> : null}
                                    </div>
                                    {row.problems.length > 0 ? (
                                        <ul className="list-disc ps-5 text-xs text-destructive">
                                            {row.problems.slice(0, 5).map((p) => (
                                                <li key={p}>
                                                    <span dir="auto">{p}</span>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : null}
                                </div>

                                <div className="flex flex-wrap items-center gap-3">
                                    {row.is_published || !row.has_body ? null : <ScheduleControl row={row} />}
                                    <label className="flex items-center gap-1.5 text-xs">
                                        <Switch
                                            aria-label={t("blogs.toggle_published", "نشر :name", {
                                                name: titleOrCode(row.title, locale, row.slug),
                                            })}
                                            // The server refuses this too; the switch is disabled so
                                            // nobody discovers the rule by being refused.
                                            disabled={!row.is_published && !row.has_body}
                                            title={
                                                !row.is_published && !row.has_body
                                                    ? t(
                                                          "blogs.publish_needs_body",
                                                          "لا يمكن نشر مقال بلا نص. اكتب المحتوى أولاً، أو احفظه كمسودة وانشره لاحقًا.",
                                                      )
                                                    : undefined
                                            }
                                            checked={row.is_published}
                                            onCheckedChange={(checked) =>
                                                router.put(
                                                    `/manage/blogs/${row.id}/publish`,
                                                    { is_published: checked },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        />
                                        {t("blogs.published_badge", "منشور")}
                                    </label>

                                    <Button asChild variant="ghost" size="icon">
                                        <Link
                                            href={`/manage/blogs/${row.id}/edit`}
                                            aria-label={t("blogs.edit_row", "تعديل :name", {
                                                name: titleOrCode(row.title, locale, row.slug),
                                            })}
                                        >
                                            <Pencil className="h-4 w-4" />
                                        </Link>
                                    </Button>

                                    <ConfirmAction
                                        title={t("blogs.delete_title", "حذف المقال «:name»", {
                                            name: titleOrCode(row.title, locale, row.slug),
                                        })}
                                        consequence={
                                            <p>
                                                {t(
                                                    "blogs.delete_consequence",
                                                    "سيُحذف المقال ونصّه بالعربية والإنجليزية نهائيًا. لا يمكن التراجع عن هذا.",
                                                )}
                                            </p>
                                        }
                                        confirmLabel={t("blogs.delete_confirm", "احذف المقال")}
                                        onConfirm={() =>
                                            router.delete(`/manage/blogs/${row.id}`)
                                        }
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="text-destructive"
                                                aria-label={t("blogs.delete_row", "حذف :name", {
                                                    name: titleOrCode(row.title, locale, row.slug),
                                                })}
                                            >
                                                <span aria-hidden="true">×</span>
                                            </Button>
                                        }
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}
        </ManageLayout>
    );
}

/** "2026-12-10 09:00" (the server's Cairo time) -> "2026-12-10T09:00" for a datetime-local field. */
function toField(cairo: string | null): string {
    return cairo === null ? "" : cairo.slice(0, 16).replace(" ", "T");
}

/**
 * D1 (2026-12-06): schedule, reschedule or unschedule ONE article, in Cairo time. The server refuses a past time and
 * runs the quality gate first; a refusal comes back as `errors.publish_at` with the reasons.
 */
function ScheduleControl({ row }: { row: Row }) {
    const t = useT();
    const [when, setWhen] = useState(toField(row.publish_at));
    const queued = row.status === "scheduled" || row.status === "held";

    return (
        <div className="flex flex-wrap items-center gap-1.5">
            <Input
                type="datetime-local"
                className="h-8 w-48"
                aria-label={t("blogs.schedule_when", "موعد النشر (بتوقيت القاهرة)")}
                value={when}
                onChange={(event) => setWhen(event.target.value)}
            />
            <Button
                type="button"
                size="sm"
                variant="outline"
                className="gap-1"
                disabled={when === ""}
                onClick={() => router.put(`/manage/blogs/${row.id}/schedule`, { publish_at: when }, { preserveScroll: true })}
            >
                <CalendarClock className="h-4 w-4" />
                {queued ? t("blogs.reschedule", "إعادة الجدولة") : t("blogs.schedule", "جدولة")}
            </Button>
            {queued ? (
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => router.put(`/manage/blogs/${row.id}/unschedule`, {}, { preserveScroll: true })}
                >
                    {t("blogs.unschedule", "إلغاء الجدولة")}
                </Button>
            ) : null}
        </div>
    );
}

/** The scheduled articles, per shop, in the order they go live (Cairo time). Nothing when nothing is scheduled. */
function ScheduledList({ rows }: { rows: Row[] }) {
    const t = useT();
    const locale = useLocale();
    const queued = rows
        .filter((row) => row.status === "scheduled" && row.publish_at !== null)
        .sort((a, b) => (a.publish_at ?? "").localeCompare(b.publish_at ?? ""));
    if (queued.length === 0) {
        return null;
    }
    const byShop = new Map<string, Row[]>();
    for (const row of queued) {
        const shop = row.storefront ?? "-";
        byShop.set(shop, [...(byShop.get(shop) ?? []), row]);
    }

    return (
        <Card>
            <CardContent className="space-y-3 p-4">
                <h2 className="text-sm font-semibold">{t("blogs.scheduled_title", "المقالات المجدولة (بتوقيت القاهرة)")}</h2>
                {Array.from(byShop.entries()).map(([shop, list]) => (
                    <div key={shop} className="space-y-1">
                        <div className="text-xs font-medium text-muted-foreground">
                            {shop} · <Num>{list.length}</Num>
                        </div>
                        <ul className="space-y-0.5 text-sm">
                            {list.map((row) => (
                                <li key={row.id} className="flex flex-wrap gap-2">
                                    <span className="font-mono text-xs" dir="ltr">
                                        {row.publish_at}
                                    </span>
                                    <span dir="auto">{titleOrCode(row.title, locale, row.slug)}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}
