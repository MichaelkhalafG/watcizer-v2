import { Link, router, usePage } from '@inertiajs/react';
import { QuickSearch, matchesTerm, useQueryTerm } from '@/components/table/QuickSearch';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { ImageField, type StoredImage } from '@/components/form/ImageField';
import ManageLayout from '@/layouts/ManageLayout';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Num } from '@/components/ui/bidi';
import { useLocale, useT } from '@/lib/i18n';
import { localisedTitle } from '@/lib/title';
import { cn } from '@/lib/utils';
import type { PreSwitchState, SharedProps } from '@/types';
import { ExportLink } from '@/components/table/ExportLink';

// `placeholder` (2026-11-14): what an EMPTY box means — a brand's warranty box shows the shop's default (1)
type ExtraField = { label: string; type: 'string' | 'integer' | 'boolean' | 'hex' | 'slug' | 'image'; required?: boolean; default?: unknown; media_type?: string; placeholder?: string };

interface Row {
    id: number;
    name: { ar: string; en: string };
    extra: Record<string, string | number | boolean | null>;
    uses: number;
}

/** 12 Dec 2026: the brands list's switch per shop, and per shop with a brand off, the banners nothing ties to a brand */
interface BrandShops {
    shops: Array<{ id: number; code: string; name: string; can: boolean }>;
    off: Record<string, number[]>;
    untied: Record<string, Array<{ id: number; placement: string; image: string; link: string | null }>>;
}

interface Props {
    list: { key: string; label: string; extra: Record<string, ExtraField>; usage_counts: 'products' | 'variants' };
    lists: Array<{ key: string; label: string; url: string }>;
    rows: Row[];
    brand_shops?: BrandShops | null;
    pre_switch: PreSwitchState;
}

/**
 * /manage/lookups/{list} — brands and the eleven lookup lists the product form consumes
 * (scope item 6).
 *
 * One screen for twelve lists, because they are one shape (`config('catalog.lookups')` is the
 * whole definition). The tabs across the top are the lists; the columns come from the list's own
 * `extra` declaration, so adding a colour code or a logo to a list is a config line and not a new
 * screen.
 *
 * ── The usage count is the point ─────────────────────────────────────────────────────────────
 *
 * Every reference from a product or a variant is a `RESTRICT` foreign key (M1), so deleting a
 * colour that 200 products use fails at the DATABASE with a 1451 — which reaches a team member as
 * a 500 page. The count next to each row, and the disabled delete button that names it, is the
 * message. The foreign key stays the mechanism: this screen is not what makes it safe.
 *
 * ── Arabic is required, English is optional and really optional ──────────────────────────────
 *
 * Fallback is off (AGENTS §2.17), so an empty English name is DELETED rather than stored blank: a
 * blank row and a missing row look the same to a reader and completely different to the storefront.
 */
export default function LookupsIndex({ list, lists, rows: allRows, brand_shops = null, pre_switch }: Props) {
    const t = useT();
    const locale = useLocale();
    // M1x: the whole list is on the page, so the search filters it here; the term stays in the URL
    const [term, setTerm] = useQueryTerm();
    const rows = allRows.filter((row) => matchesTerm(term, ...Object.values(row.name)));
    const { errors } = usePage<SharedProps>().props;
    const [draft, setDraft] = useState<{ ar: string; en: string; extra: Record<string, string | boolean> }>({ ar: '', en: '', extra: {} });
    const [edits, setEdits] = useState<Record<number, { ar?: string; en?: string; extra?: Record<string, string | boolean> }>>({});

    const columns = Object.entries(list.extra);
    const base = `/manage/lookups/${list.key}`;

    const extraPayload = (values: Record<string, string | boolean>): Record<string, string | boolean | null> => {
        const out: Record<string, string | boolean | null> = {};
        for (const [column, field] of columns) {
            const value = values[column];
            out[column] = field.type === 'boolean' ? value === true : (typeof value === 'string' ? value : null);
        }

        return out;
    };

    const rowValue = (row: Row, column: string): string | boolean => {
        const patched = edits[row.id]?.extra?.[column];
        if (patched !== undefined) {
            return patched;
        }
        const value = row.extra[column];
        if (typeof value === 'boolean') {
            return value;
        }

        return value === null || value === undefined ? '' : String(value);
    };

    const dirty = (id: number) => {
        const patch = edits[id];

        return patch !== undefined && (patch.ar !== undefined || patch.en !== undefined || Object.keys(patch.extra ?? {}).length > 0);
    };

    const saveRow = (row: Row) => {
        const patch = edits[row.id] ?? {};
        const extra: Record<string, string | boolean> = {};
        for (const [column] of columns) {
            extra[column] = rowValue(row, column);
        }

        router.put(
            `${base}/${row.id}`,
            {
                // This endpoint REPLACES the row, extras included, so the screen sends every
                // column it knows about and declares the payload complete. Without `_complete`
                // the server refuses: a caller that omits `extra.hex` would clear the colour.
                _complete: 1,
                // name-seam-exempt: the inline EDITOR's payload — both languages are saved, so both are read.
                name: { ar: patch.ar ?? row.name.ar, en: patch.en ?? row.name.en },
                extra: extraPayload(extra),
            },
            { preserveScroll: true, onSuccess: () => setEdits((current) => ({ ...current, [row.id]: {} })) },
        );
    };

    return (
        <ManageLayout
            title={list.label}
            crumbs={[
                { label: t('common.home', 'الرئيسية'), href: '/manage' },
                { label: t('lookups.title', 'الماركات والقوائم') },
                { label: list.label },
            ]}
            actions={<ExportLink count={rows.length} />}
        >
            {/* The lists, as tabs. One screen, twelve datasets. */}
            <nav aria-label={t('lookups.lists_nav', 'القوائم المرجعية')} className="flex flex-wrap gap-1.5">
                {lists.map((item) => (
                    <Link
                        key={item.key}
                        href={item.url}
                        className={cn(
                            'rounded-full border px-3 py-1.5 text-xs font-medium transition-colors',
                            item.key === list.key ? 'border-transparent bg-brand-muted text-brand-strong' : 'hover:bg-muted',
                        )}
                        aria-current={item.key === list.key ? 'page' : undefined}
                    >
                        {item.label}
                    </Link>
                ))}
            </nav>

            {errors.delete ? (
                <Alert tone="error" title={t('lookups.delete_failed', 'تعذّر الحذف')}>
                    {errors.delete}
                </Alert>
            ) : null}

            <Card>
                <CardHeader className="gap-1">
                    <CardTitle>{list.label}</CardTitle>
                    {/* Item 10: what the number MEANS and what to do about it. It used to name
                        the tables it was counted from, in a monospace span. */}
                    <p className="text-xs text-muted-foreground">
                        {list.usage_counts === 'variants'
                            ? t(
                                  'lookups.usage_note_variants',
                                  'عمود «الاستخدام» يعرض عدد المنتجات والمقاسات/الألوان التي تستخدم هذا العنصر. لا يمكن حذف عنصر مستخدم: انقل تلك المنتجات إلى عنصر آخر أولاً.',
                              )
                            : t(
                                  'lookups.usage_note',
                                  'عمود «الاستخدام» يعرض عدد المنتجات التي تستخدم هذا العنصر. لا يمكن حذف عنصر مستخدم: انقل تلك المنتجات إلى عنصر آخر أولاً.',
                              )}
                    </p>
                </CardHeader>

                <CardContent className="space-y-4">
                    {/* ── The sentence, ONCE (2026-10-05) ─────────────────────────

                        It used to be printed inside the usage column on every unused row, where
                        Arabic wrapped to about one word per line and each row grew to ~300px. It
                        explains a state, not a row — so it is said once, and only when a row on
                        this page is actually in that state. */}
                    {/* 12 Dec 2026: what a switched-off brand takes with it, and the banners nothing ties to a brand */}
                    {brand_shops ? (
                        <p className="text-xs leading-snug text-muted-foreground">
                            {t(
                                'lookups.shown_on_explained',
                                'إيقاف «يظهر على» يخفي العلامة من ذلك المتجر وحده: منتجاتها من كل القوائم والبحث والفلاتر، وصفحاتها (404)، وشعارها، والبانرات المرتبطة بها، ومن خرائط الموقع وملفات جوجل وميتا. السلات والطلبات لا تتغير، والمتجر الآخر لا يتأثر.',
                            )}
                        </p>
                    ) : null}
                    {brand_shops?.shops
                        .filter((shop) => (brand_shops.untied[String(shop.id)] ?? []).length > 0)
                        .map((shop) => (
                            <Alert key={`untied-${shop.id}`} tone="warning" title={t('lookups.untied_title', 'بانرات على :shop للمراجعة بالعين', { shop: shop.name })}>
                                <p className="mb-2">
                                    {t(
                                        'lookups.untied_explained',
                                        'هذه البانرات لا ترتبط بعلامة (لا منتج ولا رابط علامة أو منتج)، فلا تُخفى تلقائيًا. افتحها وتأكد أن صورتها لا تُظهر علامة مخفية.',
                                    )}
                                </p>
                                <ul className="space-y-1 text-xs">
                                    {(brand_shops.untied[String(shop.id)] ?? []).map((banner) => (
                                        <li key={banner.id}>
                                            <Num>#{banner.id}</Num> · {banner.placement}
                                            {banner.link ? (
                                                <>
                                                    {' '}
                                                    · <span dir="ltr">{banner.link}</span>
                                                </>
                                            ) : (
                                                <> · {t('lookups.untied_no_link', 'بدون رابط')}</>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                                <Link href={`/manage/storefronts/${shop.id}/banners`} className="mt-2 inline-block text-xs underline">
                                    {t('lookups.untied_open', 'افتح بانرات :shop', { shop: shop.name })}
                                </Link>
                            </Alert>
                        ))}
                    {rows.some((row) => row.uses === 0) ? (
                        <p className="text-xs leading-snug text-muted-foreground">
                            {t(
                                'lookups.unused_explained',
                                'مفعّلة، لكن لا يظهر لها أثر على المتجر: لا يوجد منتج واحد مرتبط بها. اربطها بمنتج من شاشة المنتجات.',
                            )}
                        </p>
                    ) : null}

                    <QuickSearch
                        value={term}
                        onChange={setTerm}
                        placeholder={t('lookups.search_placeholder', 'ابحث بالاسم العربي أو الإنجليزي…')}
                        count={rows.length}
                        total={allRows.length}
                    />
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10">#</TableHead>
                                    <TableHead>{t('common.name_ar', 'الاسم (عربي)')}</TableHead>
                                    <TableHead>{t('common.name_en', 'الاسم (إنجليزي)')}</TableHead>
                                    {columns.map(([column, field]) => (
                                        <TableHead key={column}>{field.label}</TableHead>
                                    ))}
                                    {brand_shops?.shops.map((shop) => (
                                        <TableHead key={`shop-${shop.id}`} className="whitespace-nowrap">
                                            {t('lookups.shown_on', 'يظهر على :shop', { shop: shop.name })}
                                        </TableHead>
                                    ))}
                                    <TableHead>{t('lookups.uses', 'الاستخدام')}</TableHead>
                                    <TableHead className="text-end">{t('common.actions', 'إجراءات')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell className="font-mono text-xs">
                                            <Num>{row.id}</Num>
                                        </TableCell>
                                        <TableCell>
                                            <Input
                                                dir="rtl"
                                                lang="ar"
                                                aria-label={t('lookups.row_name_ar_aria', 'الاسم العربي للعنصر :id', { id: row.id })}
                                                className="min-w-[7.5rem]"
                                                // name-seam-exempt: the Arabic name's own input box
                                                value={edits[row.id]?.ar ?? row.name.ar}
                                                onChange={(event) => setEdits((current) => ({ ...current, [row.id]: { ...(current[row.id] ?? {}), ar: event.target.value } }))}
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <Input
                                                dir="ltr"
                                                lang="en"
                                                aria-label={t('lookups.row_name_en_aria', 'الاسم الإنجليزي للعنصر :id', { id: row.id })}
                                                className="min-w-[7.5rem]"
                                                // name-seam-exempt: the English name's own input box
                                                value={edits[row.id]?.en ?? row.name.en}
                                                onChange={(event) => setEdits((current) => ({ ...current, [row.id]: { ...(current[row.id] ?? {}), en: event.target.value } }))}
                                            />
                                        </TableCell>

                                        {columns.map(([column, field]) => (
                                            <TableCell key={column}>
                                                <ExtraCell
                                                    field={field}
                                                    value={rowValue(row, column)}
                                                    urlHint={typeof row.extra[`${column}_url`] === 'string' ? String(row.extra[`${column}_url`]) : null}
                                                    onChange={(value) =>
                                                        setEdits((current) => ({
                                                            ...current,
                                                            [row.id]: { ...(current[row.id] ?? {}), extra: { ...(current[row.id]?.extra ?? {}), [column]: value } },
                                                        }))
                                                    }
                                                />
                                            </TableCell>
                                        ))}

                                        {/* 12 Dec 2026 (Michael): shown on each shop - one switch, one shop; saved at once */}
                                        {brand_shops?.shops.map((shop) => {
                                            const off = (brand_shops.off[String(shop.id)] ?? []).includes(row.id);
                                            const name = localisedTitle(row.name, locale).text;
                                            return (
                                                <TableCell key={`shop-${shop.id}`}>
                                                    <div className="flex min-h-11 items-center gap-2">
                                                        <Switch
                                                            checked={!off}
                                                            disabled={!shop.can}
                                                            aria-label={t('lookups.shown_on_row', ':brand يظهر على :shop', { brand: name, shop: shop.name })}
                                                            onCheckedChange={(shown) =>
                                                                router.put(`/manage/lookups/brands/${row.id}/shops/${shop.id}`, { shown }, { preserveScroll: true })
                                                            }
                                                        />
                                                        {off ? (
                                                            <Badge variant="warning" className="whitespace-nowrap">
                                                                {t('lookups.hidden_chip', 'مخفية')}
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                            );
                                        })}

                                        {/* ── The same contradiction as the category tree, and the
                                               same correction to how it is SHOWN ────────────

                                            item 7 (2026-09-19): a brand row showed `غير مستخدم`
                                            beside a toggle reading `مفعّلة` and nothing said how the
                                            two relate. It was replaced with a sentence ending in
                                            the remedy.

                                            2026-10-05: the sentence was printed in a NARROW
                                            COLUMN, on every unused row. Arabic wrapped to roughly
                                            one word per line and rows grew to about 300px — three
                                            brands filled a screen. The explanation was right and
                                            the place was wrong.

                                            Now: a chip in the cell, and the sentence once, above
                                            the table, shown only when some row on this page is
                                            unused. A column this narrow does not get a sentence.

                                            A row that IS used keeps a bare number, because there
                                            is nothing to explain — §2.4: a count is a fact. */}
                                        <TableCell>
                                            {row.uses === 0 ? (
                                                <Badge variant="neutral" className="whitespace-nowrap">
                                                    {t('lookups.unused_chip', 'غير مستخدمة')}
                                                </Badge>
                                            ) : (
                                                <Num>{row.uses}</Num>
                                            )}
                                        </TableCell>

                                        <TableCell className="text-end">
                                            <div className="flex items-center justify-end gap-1">
                                                <Button type="button" size="sm" variant={dirty(row.id) ? 'default' : 'outline'} disabled={!dirty(row.id)} onClick={() => saveRow(row)}>
                                                    {t('common.save', 'حفظ')}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="text-destructive"
                                                    disabled={row.uses > 0}
                                                    title={
                                                        row.uses > 0
                                                            ? t('lookups.used_in_records', 'مستخدم في :count سجل', { count: row.uses })
                                                            : t('common.delete', 'حذف')
                                                    }
                                                    aria-label={
                                                        row.uses > 0
                                                            ? t('lookups.delete_blocked_aria', 'لا يمكن حذف العنصر :id: مستخدم في :count سجل', {
                                                                  id: row.id,
                                                                  count: row.uses,
                                                              })
                                                            : t('lookups.delete_row_aria', 'حذف العنصر :id', { id: row.id })
                                                    }
                                                    onClick={() => router.delete(`${base}/${row.id}`, { preserveScroll: true })}
                                                >
                                                    <Trash2 className="h-4 w-4" />
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Item 5: the refusal became a caveat. `blocked` and `caveat` are mutually
                        exclusive, so this renders whichever one the server set — the same fact, in
                        the voice the situation calls for. */}
                    {pre_switch.blocked ? (
                        <Alert
                            tone="warning"
                            title={t('lookups.pre_switch_blocked_title', 'الإضافة موقوفة حاليًا')}
                        >
                            {pre_switch.message}
                        </Alert>
                    ) : null}

                    {/* Add a row. Inline rather than in a dialog: the team adds a colour while
                        filling a product form in the next tab, and a modal would hide the list
                        they are checking against. */}
                    <div className="grid gap-3 rounded-lg border border-dashed p-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="new-ar" required>
                                {t('common.name_ar', 'الاسم (عربي)')}
                            </Label>
                            <Input id="new-ar" dir="rtl" lang="ar" value={draft.ar} onChange={(event) => setDraft({ ...draft, ar: event.target.value })} />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="new-en">{t('common.name_en', 'الاسم (إنجليزي)')}</Label>
                            <Input id="new-en" dir="ltr" lang="en" value={draft.en} onChange={(event) => setDraft({ ...draft, en: event.target.value })} />
                        </div>

                        {columns.map(([column, field]) => (
                            <div key={column} className="space-y-1.5">
                                <Label htmlFor={`new-${column}`} required={field.required === true}>
                                    {field.label}
                                </Label>
                                <ExtraCell
                                    field={field}
                                    id={`new-${column}`}
                                    value={draft.extra[column] ?? (field.type === 'boolean' ? field.default === true : '')}
                                    urlHint={null}
                                    onChange={(value) => setDraft({ ...draft, extra: { ...draft.extra, [column]: value } })}
                                />
                            </div>
                        ))}

                        <div className="flex items-end">
                            <Button
                                type="button"
                                className="gap-1.5"
                                title={(pre_switch.message ?? pre_switch.caveat) ?? undefined}
                                disabled={draft.ar.trim() === '' || pre_switch.blocked}
                                onClick={() =>
                                    router.post(
                                        base,
                                        { name: { ar: draft.ar, en: draft.en }, extra: extraPayload(draft.extra) },
                                        { preserveScroll: true, onSuccess: () => setDraft({ ar: '', en: '', extra: {} }) },
                                    )
                                }
                            >
                                <Plus className="h-4 w-4" />
                                {t('common.add', 'إضافة')}
                            </Button>
                        </div>
                    </div>

                    {errors['name.ar'] ? (
                        <p role="alert" className="text-xs font-medium text-destructive">
                            {errors['name.ar']}
                        </p>
                    ) : null}
                </CardContent>
            </Card>
        </ManageLayout>
    );
}

/** One extra column's control, by declared type. */
function ExtraCell({
    field,
    id,
    value,
    urlHint,
    onChange,
}: {
    field: ExtraField;
    id?: string;
    value: string | boolean;
    urlHint: string | null;
    onChange: (value: string | boolean) => void;
}) {
    // Its own hook rather than a `t` prop: this renders once per row per extra column, and
    // threading the translator through every call site would be noise at every one of them.
    const t = useT();

    if (field.type === 'boolean') {
        return <Switch id={id} aria-label={field.label} checked={value === true} onCheckedChange={onChange} />;
    }

    if (field.type === 'image') {
        /*
         * ── A whole upload form does not fit inside a table cell (2026-10-05) ─────────
         *
         * `ImageField` is the product form's control: an 80px preview, a dashed drop frame, two
         * buttons and the stored file path. Rendered once per brand it made every row on this
         * screen **211px tall** and pushed the table 335px past the window at 1366 — 79 brands,
         * three to a screen, and the usage column scrolled off the side.
         *
         * `compact` is the same control with the frame, the padding and the path line dropped and
         * a 40px preview. Nothing is removed that is not still reachable: the file name is on the
         * image's own `title`, and every other property of the row is editable in place beside it.
         */
        return (
            <div className="min-w-[7.5rem]">
                <ImageField
                    compact
                    label={field.label}
                    type={field.media_type ?? 'brand'}
                    value={
                        typeof value === 'string' && value !== ''
                            ? ({ file: value, folder: '', url: urlHint ?? '', width: 0, height: 0, bytes: 0, renditions: {}, skipped: [] } satisfies StoredImage)
                            : null
                    }
                    onChange={(image) => onChange(image === null ? '' : `${image.folder}/${image.file}`)}
                />
            </div>
        );
    }

    if (field.type === 'hex') {
        /*
         * ── A picker AND a hex box, either of which fills the other (item 9, 2026-09-18) ────
         *
         * The swatch used to be a read-only `<span>`: it showed the colour and could not set it, so
         * the only way in was to type six hexadecimal digits from memory. Nobody knows that
         * ذهبي وردي is `#B76E79`.
         *
         * Both controls now write. The picker is for choosing, the box is for pasting a code a
         * supplier sent — two different jobs that happen to share a value, which is why the answer
         * is both and not one.
         *
         * The box keeps whatever is typed, character by character, INVALID INCLUDED. Normalising as
         * somebody types turns `#B7` into a fight with the cursor, and the server refuses a bad hex
         * with a sentence of its own. Only the picker writes a normalised value, because a picker
         * cannot produce an invalid one.
         */
        const text = String(value);
        const valid = /^#[0-9A-Fa-f]{6}$/.test(text);

        return (
            <div className="flex items-center gap-2">
                <input
                    type="color"
                    // `<input type="color">` always HAS a value, so an empty field would show black
                    // and imply somebody chose black. The dashed ring is what says "nothing yet".
                    value={valid ? text : '#000000'}
                    onChange={(event) => onChange(event.target.value.toUpperCase())}
                    aria-label={t('lookups.pick_colour', 'اختر اللون')}
                    title={t('lookups.pick_colour', 'اختر اللون')}
                    className={cn(
                        'h-8 w-10 shrink-0 cursor-pointer rounded border bg-transparent p-0.5',
                        valid ? '' : 'border-dashed',
                    )}
                />
                <Input id={id} dir="ltr" className="w-28" placeholder="#RRGGBB" aria-label={field.label} value={text} onChange={(event) => onChange(event.target.value)} />
            </div>
        );
    }

    return (
        <Input
            id={id}
            dir="ltr"
            className="min-w-[7rem]"
            type={field.type === 'integer' ? 'number' : 'text'}
            aria-label={field.label}
            placeholder={field.placeholder}
            value={String(value)}
            onChange={(event) => onChange(event.target.value)}
        />
    );
}
