import { router, useForm } from '@inertiajs/react';
import { Copy, RefreshCw, X } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Combobox } from '@/components/form/Combobox';
import { TextField } from '@/components/form/TextField';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

import { ItemDialog } from './ItemDialog';

/**
 * Ad catalog (2 Jan 2027) - which products Meta and Google receive from this shop, why, and with what texts. One in/out
 * list for both. Nothing here changes a product, its price or its page.
 */

interface Row {
    id: number;
    title: string;
    catalog_title: string | null;
    image: string | null;
    code: string | null;
    brand: string | null;
    category: string | null;
    price: number | null;
    in_stock: boolean;
    group: { id: number; title: string } | null;
    in: boolean;
    reason: string;
    edited: boolean;
    label_3: string | null;
    label_4: string | null;
}

interface Feed {
    feed: 'meta' | 'google';
    on: boolean;
    url: string | null;
    file_at: string | null;
    history: { cause: string; at: string | null; running: boolean; items: number | null; warnings: number | null; error: string | null; by: string | null }[];
}

interface Filters {
    q: string;
    state: string;
    reason: string;
    brand: string;
    category: string;
    stock: string;
}

interface Option {
    value: string;
    label: string;
}

interface Props {
    storefront: { id: number; name: string };
    storefronts: Option[];
    filters: Filters;
    total: number;
    pages: { current: number; last: number };
    rows: Row[];
    counts: Record<string, number>;
    rules: { id: number; label: string }[];
    brands: Option[];
    categories: Option[];
    allow_search_rule: { on: boolean; by: string | null; at: string | null };
    feeds: { waiting: boolean; list: Feed[] };
    max_bulk: number;
}

const money = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });

export default function AdCatalogIndex(props: Props) {
    const { storefront, storefronts, filters, total, pages, rows, counts, rules, brands, categories, allow_search_rule: allow, max_bulk } = props;
    const t = useT();
    const base = `/manage/storefronts/${storefront.id}/ad-catalog`;
    const [feeds, setFeeds] = useState(props.feeds);
    const [picked, setPicked] = useState<number[]>([]);
    const [all, setAll] = useState(false);
    const [term, setTerm] = useState(filters.q);
    const [open, setOpen] = useState<number | null>(null);
    const [labelling, setLabelling] = useState(false);
    const [labels, setLabels] = useState<{ label_3: string; label_4: string }>({ label_3: '', label_4: '' });

    useEffect(() => setFeeds(props.feeds), [props.feeds]);
    // while a build is asked for or running, ask how it stands
    useEffect(() => {
        if (!feeds.waiting) return;
        const timer = setInterval(() => {
            void fetch(`${base}/status`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then((response) => (response.ok ? response.json() : null))
                .then((body: { data: Props['feeds'] } | null) => body && setFeeds(body.data))
                .catch(() => undefined);
        }, 5000);
        return () => clearInterval(timer);
    }, [feeds.waiting, base]);

    const reasons: Record<string, string> = {
        in: t('ad_catalog.reason_in', 'داخل الكتالوج'),
        in_chosen: t('ad_catalog.reason_in_chosen', 'أضافه الفريق'),
        chosen_out: t('ad_catalog.reason_chosen_out', 'استبعده الفريق'),
        rule_stock: t('ad_catalog.reason_rule_stock', 'قاعدة: غير متوفر'),
        rule_brand: t('ad_catalog.reason_rule_brand', 'قاعدة: الماركة'),
        rule_category: t('ad_catalog.reason_rule_category', 'قاعدة: التصنيف'),
        rule_price: t('ad_catalog.reason_rule_price', 'قاعدة: السعر'),
        search_rule: t('ad_catalog.reason_search_rule', 'تمنعه قاعدة البحث'),
        search_allowed: t('ad_catalog.reason_search_allowed', 'مسموح، ولم يُضف'),
        search_title: t('ad_catalog.reason_search_title', 'عنوان الكتالوج تمنعه قاعدة البحث'),
        hidden: t('ad_catalog.reason_hidden', 'مخفي في المتجر'),
        inactive: t('ad_catalog.reason_inactive', 'المنتج متوقف'),
        not_yet: t('ad_catalog.reason_not_yet', 'لم يحن موعد ظهوره'),
        brand_off: t('ad_catalog.reason_brand_off', 'الماركة متوقفة في المتجر'),
        not_placed: t('ad_catalog.reason_not_placed', 'ليس في هذا المتجر'),
        config: t('ad_catalog.reason_config', 'مستبعد من ملف الإعدادات'),
    };
    const causes: Record<string, string> = {
        schedule: t('ad_catalog.cause_schedule', 'تلقائي كل ساعة'),
        refresh: t('ad_catalog.cause_refresh', 'تحديث أو تغيير من الصفحة'),
        campaign: t('ad_catalog.cause_campaign', 'بداية أو نهاية حملة'),
    };
    const go = (patch: Partial<Filters & { page: string }>) => {
        const next = Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, value]) => value !== ''));
        setPicked([]);
        setAll(false);
        router.get(base, next, { preserveScroll: true, preserveState: true });
    };
    const query = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '')).toString();
    const act = (action: 'in' | 'out' | 'rules' | 'labels', extra: Record<string, string> = {}) =>
        router.post(`${base}/bulk${query ? `?${query}` : ''}`, { action, ...(all ? { all: true } : { ids: picked }), ...extra }, { preserveScroll: true, preserveState: true, onSuccess: () => { setPicked([]); setAll(false); setLabelling(false); } });
    const inCount = (counts.in ?? 0) + (counts.in_chosen ?? 0);
    const chosen = all ? total : picked.length;

    return (
        <ManageLayout title={t('ad_catalog.title', 'كتالوج الإعلانات')}>
            <div className="flex flex-wrap items-center gap-3">
                <Select aria-label={t('common.storefront', 'المتجر')} className="w-56" value={String(storefront.id)} onChange={(event) => router.visit(`/manage/storefronts/${event.target.value}/ad-catalog`)}>
                    {storefronts.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                <span className="text-sm">{t('ad_catalog.in_count', 'في الكتالوج الآن: :count منتج', { count: inCount })}</span>
                <Button type="button" onClick={() => router.post(`${base}/refresh`, {}, { preserveScroll: true })} disabled={feeds.waiting || !feeds.list.some((feed) => feed.on)}>
                    <RefreshCw className={cn('size-4', feeds.waiting && 'animate-spin')} />
                    {feeds.waiting ? t('ad_catalog.refreshing', 'جاري التحديث…') : t('ad_catalog.refresh', 'تحديث الكتالوج الآن')}
                </Button>
            </div>
            <p className="mt-2 max-w-3xl text-sm text-muted-foreground">
                {t('ad_catalog.refresh_hint', 'يكتب الملفين من جديد خلال دقيقة أو دقيقتين. لا يجبر فيسبوك أو جوجل على القراءة: للاستعجال اضغط «Request update» في Commerce Manager.')}
            </p>

            <section className="mt-4 grid gap-4 lg:grid-cols-2">
                {feeds.list.map((feed) => {
                    const last = feed.history[0];
                    return (
                        <div key={feed.feed} className="space-y-2 rounded-md border p-4 text-sm">
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="font-semibold">{feed.feed === 'meta' ? 'Meta' : 'Google'}</h2>
                                <Badge variant={feed.on ? 'default' : 'neutral'}>{feed.on ? t('ad_catalog.feed_on', 'يعمل') : t('ad_catalog.feed_off', 'غير مفعّل')}</Badge>
                            </div>
                            {feed.url ? (
                                <div className="flex items-center gap-2">
                                    <Input readOnly dir="ltr" value={feed.url} aria-label={t('ad_catalog.feed_address', 'رابط الملف')} onFocus={(event) => event.target.select()} />
                                    <Button type="button" variant="outline" size="sm" onClick={() => void navigator.clipboard?.writeText(feed.url ?? '')} aria-label={t('ad_catalog.copy', 'نسخ الرابط')} title={t('ad_catalog.copy', 'نسخ الرابط')}>
                                        <Copy className="size-4" />
                                    </Button>
                                </div>
                            ) : (
                                <p className="text-muted-foreground">{t('ad_catalog.feed_off_hint', 'هذا الملف غير مفعّل لهذا المتجر. اختياراتك هنا تُحفظ وتعمل عند تفعيله.')}</p>
                            )}
                            {last ? (
                                <p className="text-muted-foreground">
                                    {t('ad_catalog.last', 'آخر تحديث :at، :items منتج، :cause', { at: last.at ?? '', items: last.items ?? 0, cause: causes[last.cause] ?? last.cause })}
                                    {last.by ? ` (${last.by})` : ''}
                                </p>
                            ) : feed.on ? (
                                <p className="text-muted-foreground">{t('ad_catalog.never', 'لم يُبن بعد من هذه الصفحة. الملف الحالي بتاريخ :at.', { at: feed.file_at ?? '—' })}</p>
                            ) : null}
                            {last?.error ? <Alert tone="error">{t('ad_catalog.failed', 'فشل آخر تحديث، وبقي الملف السابق كما هو: :error', { error: last.error })}</Alert> : null}
                            {feed.history.length > 1 ? (
                                <details>
                                    <summary className="cursor-pointer">{t('ad_catalog.history', 'السجل')}</summary>
                                    <ul className="mt-2 max-h-48 space-y-1 overflow-y-auto text-xs text-muted-foreground">
                                        {feed.history.map((build, index) => (
                                            <li key={index}>
                                                <bdi dir="ltr">{build.at}</bdi> · {build.error ? t('ad_catalog.build_failed', 'فشل') : build.running ? t('ad_catalog.build_running', 'يعمل الآن') : t('ad_catalog.build_items', ':items منتج', { items: build.items ?? 0 })} · {causes[build.cause] ?? build.cause}
                                                {build.by ? ` (${build.by})` : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </details>
                            ) : null}
                        </div>
                    );
                })}
            </section>

            <RulesBox base={base} rules={rules} brands={brands} categories={categories} />
            <SearchRuleSwitch base={base} name={storefront.name} allow={allow} waiting={(counts.search_allowed ?? 0) + (counts.search_rule ?? 0)} />

            <section className="mt-6 space-y-3">
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        go({ q: term.trim(), page: '' });
                    }}
                >
                    <Input className="w-64" value={term} onChange={(event) => setTerm(event.target.value)} placeholder={t('ad_catalog.search', 'ابحث باسم المنتج أو كوده')} aria-label={t('ad_catalog.search', 'ابحث باسم المنتج أو كوده')} />
                    <Select className="w-36" aria-label={t('ad_catalog.state', 'الحالة')} value={filters.state} onChange={(event) => go({ state: event.target.value, page: '' })}>
                        <option value="">{t('ad_catalog.state_all', 'الكل')}</option>
                        <option value="in">{t('ad_catalog.state_in', 'داخل')}</option>
                        <option value="out">{t('ad_catalog.state_out', 'خارج')}</option>
                    </Select>
                    <Select className="w-60" aria-label={t('ad_catalog.reason', 'السبب')} value={filters.reason} onChange={(event) => go({ reason: event.target.value, page: '' })}>
                        <option value="">{t('ad_catalog.reason_all', 'كل الأسباب')}</option>
                        {Object.entries(reasons).filter(([key]) => (counts[key] ?? 0) > 0 || filters.reason === key).map(([key, label]) => (
                            <option key={key} value={key}>
                                {label} ({counts[key] ?? 0})
                            </option>
                        ))}
                    </Select>
                    <Select className="w-44" aria-label={t('ad_catalog.brand', 'الماركة')} value={filters.brand} onChange={(event) => go({ brand: event.target.value, page: '' })}>
                        <option value="">{t('ad_catalog.brand_all', 'كل الماركات')}</option>
                        {brands.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </Select>
                    <Select className="w-44" aria-label={t('ad_catalog.category', 'التصنيف')} value={filters.category} onChange={(event) => go({ category: event.target.value, page: '' })}>
                        <option value="">{t('ad_catalog.category_all', 'كل التصنيفات')}</option>
                        {categories.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </Select>
                    <Select className="w-36" aria-label={t('ad_catalog.stock', 'المخزون')} value={filters.stock} onChange={(event) => go({ stock: event.target.value, page: '' })}>
                        <option value="">{t('ad_catalog.stock_all', 'متوفر أو لا')}</option>
                        <option value="in">{t('ad_catalog.stock_in', 'متوفر')}</option>
                        <option value="out">{t('ad_catalog.stock_out', 'غير متوفر')}</option>
                    </Select>
                    <Button type="submit" variant="outline">{t('ad_catalog.search_button', 'بحث')}</Button>
                </form>

                <div className="flex flex-wrap items-center gap-2 rounded-md border bg-card p-2 text-sm">
                    <label className="flex items-center gap-2">
                        <Checkbox checked={rows.length > 0 && rows.every((row) => picked.includes(row.id))} onCheckedChange={(on) => { setAll(false); setPicked(on === true ? rows.map((row) => row.id) : []); }} />
                        {t('ad_catalog.tick_page', 'هذه الصفحة')}
                    </label>
                    {total > rows.length ? (
                        <label className="flex items-center gap-2">
                            <Checkbox checked={all} disabled={total > max_bulk} onCheckedChange={(on) => setAll(on === true)} />
                            {t('ad_catalog.tick_all', 'كل النتائج (:count)', { count: total })}
                            {total > max_bulk ? <span className="text-xs text-muted-foreground">{t('ad_catalog.tick_too_many', 'الحد :max في المرة', { max: max_bulk })}</span> : null}
                        </label>
                    ) : null}
                    <span className="ms-auto text-muted-foreground">{t('ad_catalog.ticked', 'المحدد: :count', { count: chosen })}</span>
                    <Button type="button" size="sm" disabled={chosen === 0} onClick={() => act('in')}>{t('ad_catalog.include', 'إضافة')}</Button>
                    <Button type="button" size="sm" variant="outline" disabled={chosen === 0} onClick={() => act('out')}>{t('ad_catalog.exclude', 'استبعاد')}</Button>
                    <Button type="button" size="sm" variant="outline" disabled={chosen === 0} onClick={() => act('rules')}>{t('ad_catalog.by_rules', 'حسب القواعد')}</Button>
                    <Button type="button" size="sm" variant="outline" disabled={chosen === 0} onClick={() => setLabelling(true)}>{t('ad_catalog.labels', 'العلامتان 3 و4')}</Button>
                </div>

                {rows.length === 0 ? (
                    <p className="rounded-md border p-6 text-center text-sm text-muted-foreground">{t('ad_catalog.none', 'لا توجد منتجات تطابق هذا.')}</p>
                ) : (
                    <ul className="divide-y rounded-md border bg-card">
                        {rows.map((row) => (
                            <li key={row.id} className="flex items-center gap-3 p-2">
                                <Checkbox
                                    checked={all || picked.includes(row.id)}
                                    disabled={all}
                                    aria-label={row.title}
                                    onCheckedChange={(on) => setPicked((now) => (on === true ? [...now, row.id] : now.filter((id) => id !== row.id)))}
                                />
                                {row.image ? <img src={row.image} alt="" loading="lazy" className="size-12 shrink-0 rounded border bg-white object-contain" /> : <span className="size-12 shrink-0 rounded border bg-muted" />}
                                <button type="button" className="min-w-0 flex-1 space-y-0.5 text-start" onClick={() => setOpen(row.id)}>
                                    <span className="block truncate text-sm hover:underline">{row.catalog_title ?? row.title}</span>
                                    {row.catalog_title ? <span className="block truncate text-xs text-muted-foreground">{t('ad_catalog.original', 'الاسم الأصلي: :title', { title: row.title })}</span> : null}
                                    <span className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                                        {row.price !== null ? <bdi dir="ltr">EGP {money.format(row.price)}</bdi> : null}
                                        {[row.brand, row.category, row.code].filter(Boolean).map((part, index) => (
                                            <bdi key={index}>{part}</bdi>
                                        ))}
                                        {!row.in_stock ? <span>{t('ad_catalog.stock_out', 'غير متوفر')}</span> : null}
                                        {row.group ? <span>{t('ad_catalog.in_group', 'مجموعة: :name', { name: row.group.title })}</span> : null}
                                        {row.label_3 ? <span>3: {row.label_3}</span> : null}
                                        {row.label_4 ? <span>4: {row.label_4}</span> : null}
                                        {row.edited ? <Badge variant="neutral">{t('ad_catalog.edited', 'معدّل للكتالوج')}</Badge> : null}
                                    </span>
                                </button>
                                <Badge variant={row.in ? 'default' : row.reason === 'search_allowed' ? 'warning' : 'neutral'}>{reasons[row.reason] ?? row.reason}</Badge>
                            </li>
                        ))}
                    </ul>
                )}
                {pages.last > 1 ? (
                    <div className="flex items-center justify-center gap-3 text-sm">
                        <Button type="button" variant="outline" size="sm" disabled={pages.current <= 1} onClick={() => go({ page: String(pages.current - 1) })}>{t('ad_catalog.previous', 'السابق')}</Button>
                        <span className="tabular-nums" dir="ltr">{pages.current} / {pages.last}</span>
                        <Button type="button" variant="outline" size="sm" disabled={pages.current >= pages.last} onClick={() => go({ page: String(pages.current + 1) })}>{t('ad_catalog.next', 'التالي')}</Button>
                    </div>
                ) : null}
            </section>

            {open !== null ? <ItemDialog key={open} base={base} id={open} onClose={() => setOpen(null)} /> : null}
            <Dialog open={labelling} onOpenChange={setLabelling}>
                <DialogContent title={t('ad_catalog.labels', 'العلامتان 3 و4')}>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            act('labels', labels);
                        }}
                    >
                        <p className="text-sm text-muted-foreground">{t('ad_catalog.labels_hint', 'تُكتب على :count منتج. الخانة الفارغة تمسح العلامة.', { count: chosen })}</p>
                        <TextField label={t('ad_catalog.label_3', 'العلامة 3')} value={labels.label_3} onChange={(value) => setLabels((now) => ({ ...now, label_3: value }))} />
                        <TextField label={t('ad_catalog.label_4', 'العلامة 4')} value={labels.label_4} onChange={(value) => setLabels((now) => ({ ...now, label_4: value }))} />
                        <Button type="submit">{t('ad_catalog.save', 'حفظ')}</Button>
                    </form>
                </DialogContent>
            </Dialog>
        </ManageLayout>
    );
}

function RulesBox({ base, rules, brands, categories }: { base: string; rules: Props['rules']; brands: Option[]; categories: Option[] }) {
    const t = useT();
    const form = useForm<{ kind: string; target_id: string; amount: string }>({ kind: 'out_of_stock', target_id: '', amount: '' });
    const { data, setData, errors } = form;
    const [removes, setRemoves] = useState<number | null>(null);
    const named = data.kind === 'brand' || data.kind === 'category';
    const priced = data.kind === 'price_below' || data.kind === 'price_above';
    const ready = named ? data.target_id !== '' : priced ? data.amount !== '' : true;

    useEffect(() => {
        setRemoves(null);
        if (!ready) return;
        const stop = new AbortController();
        const timer = setTimeout(() => {
            const query = new URLSearchParams({ kind: data.kind, ...(named ? { target_id: data.target_id } : {}), ...(priced ? { amount: data.amount } : {}) });
            void fetch(`${base}/rules/count?${query.toString()}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: stop.signal })
                .then((response) => (response.ok ? response.json() : null))
                .then((body: { data: number | null } | null) => setRemoves(body?.data ?? null))
                .catch(() => undefined);
        }, 300);
        return () => {
            clearTimeout(timer);
            stop.abort();
        };
    }, [base, data.kind, data.target_id, data.amount, named, priced, ready]);

    return (
        <section className="mt-4 space-y-3 rounded-md border p-4">
            <h2 className="text-sm font-semibold">{t('ad_catalog.rules', 'قواعد الاستبعاد')}</h2>
            <p className="text-sm text-muted-foreground">{t('ad_catalog.rules_hint', 'ما تختاره على منتج بعينه يسبق القواعد.')}</p>
            {rules.length > 0 ? (
                <ul className="flex flex-wrap gap-2">
                    {rules.map((rule) => (
                        <li key={rule.id} className="flex items-center gap-1 rounded-full border bg-card px-3 py-1 text-sm">
                            {rule.label}
                            <button type="button" className="rounded p-0.5 hover:bg-muted" aria-label={t('ad_catalog.rule_delete', 'حذف القاعدة: :rule', { rule: rule.label })} onClick={() => router.delete(`${base}/rules/${rule.id}`, { preserveScroll: true })}>
                                <X className="size-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(`${base}/rules`, { preserveScroll: true, onSuccess: () => form.reset() });
                }}
            >
                <Select className="w-52" aria-label={t('ad_catalog.rule_kind', 'استبعد')} value={data.kind} onChange={(event) => setData({ kind: event.target.value, target_id: '', amount: '' })}>
                    <option value="out_of_stock">{t('ad_catalog.kind_stock', 'غير المتوفر')}</option>
                    <option value="brand">{t('ad_catalog.kind_brand', 'ماركة')}</option>
                    <option value="category">{t('ad_catalog.kind_category', 'تصنيف')}</option>
                    <option value="price_below">{t('ad_catalog.kind_below', 'سعر أقل من')}</option>
                    <option value="price_above">{t('ad_catalog.kind_above', 'سعر أعلى من')}</option>
                </Select>
                {named ? (
                    <div className="w-64">
                        <Combobox label={data.kind === 'brand' ? t('ad_catalog.brand', 'الماركة') : t('ad_catalog.category', 'التصنيف')} labelHidden value={data.target_id || null} onChange={(value) => setData('target_id', value ?? '')} options={data.kind === 'brand' ? brands : categories} />
                    </div>
                ) : null}
                {priced ? <Input className="w-36" type="number" min={0} step="0.01" dir="ltr" aria-label={t('ad_catalog.amount', 'السعر بالجنيه')} value={data.amount} onChange={(event) => setData('amount', event.target.value)} /> : null}
                <Button type="submit" variant="outline" disabled={!ready || form.processing}>{t('ad_catalog.rule_add', 'إضافة القاعدة')}</Button>
                {removes !== null ? <span className="text-sm text-muted-foreground">{t('ad_catalog.rule_removes', 'تُخرج :count منتج', { count: removes })}</span> : null}
            </form>
            {errors.kind ?? errors.target_id ?? errors.amount ? <p className="text-sm text-destructive">{errors.kind ?? errors.target_id ?? errors.amount}</p> : null}
        </section>
    );
}

function SearchRuleSwitch({ base, name, allow, waiting }: { base: string; name: string; allow: Props['allow_search_rule']; waiting: number }) {
    const t = useT();
    const [asking, setAsking] = useState(false);
    const form = useForm<{ on: boolean; name: string }>({ on: true, name: '' });
    return (
        <section className={cn('mt-4 space-y-2 rounded-md border p-4 text-sm', allow.on && 'border-destructive/50')}>
            <div className="flex flex-wrap items-center gap-3">
                <h2 className="font-semibold">{t('ad_catalog.allow', 'المنتجات التي تمنعها قاعدة البحث')}</h2>
                <Badge variant={allow.on ? 'warning' : 'neutral'}>{allow.on ? t('ad_catalog.allow_on', 'مسموحة') : t('ad_catalog.allow_off', 'ممنوعة')}</Badge>
                {allow.on ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => router.put(`${base}/allow`, { on: false }, { preserveScroll: true })}>{t('ad_catalog.turn_off', 'امنعها')}</Button>
                ) : (
                    <Button type="button" size="sm" variant="outline" onClick={() => setAsking(true)}>{t('ad_catalog.turn_on', 'اسمح بها…')}</Button>
                )}
            </div>
            <p className="text-muted-foreground">
                {allow.on
                    ? t('ad_catalog.allow_on_hint', 'لا يدخل أي منها حتى تضيفه بنفسك. اختر السبب «مسموح، ولم يُضف» لتراها.')
                    : t('ad_catalog.allow_off_hint', 'عددها :count، ولا تُرسل إلى فيسبوك أو جوجل.', { count: waiting })}
                {allow.at ? ` ${t('ad_catalog.allow_who', 'آخر تغيير: :who، :at', { who: allow.by ?? '—', at: allow.at })}` : ''}
            </p>
            <Dialog open={asking} onOpenChange={setAsking}>
                <DialogContent title={t('ad_catalog.allow_title', 'السماح بالمنتجات الممنوعة')}>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.put(`${base}/allow`, { preserveScroll: true, onSuccess: () => { setAsking(false); form.reset(); } });
                        }}
                    >
                        <Alert tone="error">{t('ad_catalog.allow_warning', 'هذه المنتجات تبدو كنسخ من ماركات محمية. قد يغلق فيسبوك أو جوجل الحساب الإعلاني كله، وليس المنتج فقط.')}</Alert>
                        <TextField label={t('ad_catalog.allow_type', 'للتأكيد اكتب اسم المتجر: :name', { name })} value={form.data.name} onChange={(value) => form.setData('name', value)} error={form.errors.name ?? null} autoComplete="off" />
                        <Button type="submit" variant="destructive" disabled={form.processing}>{t('ad_catalog.allow_confirm', 'اسمح بها')}</Button>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}
