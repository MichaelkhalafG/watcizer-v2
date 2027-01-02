import { router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, GripVertical, Plus, Trash2, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { Combobox } from '@/components/form/Combobox';
import { SwitchField } from '@/components/form/SwitchField';
import { TextareaField, TextField } from '@/components/form/TextField';
import { useDirtyGuard } from '@/components/form/useDirtyGuard';
import { ConfirmAction } from '@/components/manage/ConfirmAction';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * One product group (2 Jan 2027): its products in order, what differs between them, its texts, its photo and its shops.
 * Saving it never changes a product, its price or its stock. Every rule is checked again on the server.
 */

interface Product {
    id: number;
    title_ar: string;
    title_en: string;
    description_ar: string;
    description_en: string;
    code: string | null;
    sku: string | null;
    cover: string | null;
    photos: { path: string; url: string }[];
    stock: number;
    active: boolean;
    old_options: boolean;
    color_id: number | null;
    group: { id: number; title_ar: string; title_en: string } | null;
    shops: Record<string, { visible: boolean; slug: string; price: number }>;
}

interface Member {
    product_id: number;
    color_id: number | null;
    size_id: number | null;
    other_ar: string;
    other_en: string;
}

interface Shop {
    storefront_id: number;
    is_visible: boolean;
    slug: string;
    meta_title_ar: string;
    meta_title_en: string;
    meta_description_ar: string;
    meta_description_en: string;
}

interface Values {
    by_color: boolean;
    by_size: boolean;
    by_other: boolean;
    other_name_ar: string;
    other_name_en: string;
    title_ar: string;
    title_en: string;
    description_ar: string;
    description_en: string;
    image_path: string | null;
    default_product_id: number | null;
    members: Member[];
    shops: Shop[];
}

interface Lookup {
    id: number;
    ar: string;
    en: string;
    hex: string | null;
    type: string | null;
}

interface Props {
    id: number | null;
    values: Values;
    shops: { id: number; name: string; url: string | null }[];
    colors: Lookup[];
    sizes: Lookup[];
    max: number;
}

const money = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });

async function read<T>(url: string): Promise<T | null> {
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!response.ok || response.redirected) return null;
        return ((await response.json()) as { data: T }).data;
    } catch {
        return null;
    }
}

export default function VariantsForm({ id, values, shops, colors, sizes, max }: Props) {
    const t = useT();
    const locale = useLocale();
    const form = useForm<Values>(values);
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const [known, setKnown] = useState<Record<number, Product>>({});
    const [dragging, setDragging] = useState<number | null>(null);
    const [renaming, setRenaming] = useState<Record<number, boolean>>({});
    // what the page filled in by itself: replaced while it is still its own, never once somebody typed
    const filled = useRef<Partial<Record<'title_ar' | 'title_en' | 'description_ar' | 'description_en', string>>>({});
    useDirtyGuard(form.isDirty && !form.processing);

    const ids = data.members.map((member) => member.product_id).join(',');
    const missing = data.members.filter((member) => !known[member.product_id]).map((member) => member.product_id).join(',');
    useEffect(() => {
        if (missing === '') return;
        void read<Product[]>(`/manage/variants/products?ids=${missing}`).then((rows) => {
            if (rows) setKnown((now) => ({ ...now, ...Object.fromEntries(rows.map((row) => [row.id, row])) }));
        });
    }, [missing]);

    const mine = (key: 'title_ar' | 'title_en' | 'description_ar' | 'description_en', now: string) => now === '' || now === filled.current[key];

    // the names: what the products' names share, plus an ending
    useEffect(() => {
        if (ids.split(',').length < 2) return;
        const timer = setTimeout(() => {
            void read<{ ar: string; en: string }>(
                `/manage/variants/name?ids=${ids}&color=${data.by_color ? 1 : 0}&size=${data.by_size ? 1 : 0}&other=${data.by_other ? 1 : 0}`,
            ).then((names) => {
                if (!names) return;
                setData((now) => {
                    const next = { ...now };
                    if (mine('title_ar', now.title_ar)) filled.current.title_ar = next.title_ar = names.ar;
                    if (mine('title_en', now.title_en)) filled.current.title_en = next.title_en = names.en;
                    return next;
                });
            });
        }, 250);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ids, data.by_color, data.by_size, data.by_other]);

    // the description starts as the default product's own
    const base = data.default_product_id === null ? undefined : known[data.default_product_id];
    useEffect(() => {
        if (!base || id !== null) return;
        setData((now) => {
            const next = { ...now };
            if (mine('description_ar', now.description_ar)) filled.current.description_ar = next.description_ar = base.description_ar;
            if (mine('description_en', now.description_en)) filled.current.description_en = next.description_en = base.description_en;
            return next;
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [base?.id]);

    const add = (product: Product) => {
        setKnown((now) => ({ ...now, [product.id]: product }));
        setData((now) =>
            now.members.some((member) => member.product_id === product.id) || now.members.length >= max
                ? now
                : {
                      ...now,
                      default_product_id: now.default_product_id ?? product.id,
                      members: [...now.members, { product_id: product.id, color_id: product.color_id, size_id: null, other_ar: '', other_en: '' }],
                  },
        );
    };
    const change = (index: number, patch: Partial<Member>) => setData('members', data.members.map((member, i) => (i === index ? { ...member, ...patch } : member)));
    const move = (from: number, to: number) => {
        if (to < 0 || to >= data.members.length || from === to) return;
        const next = [...data.members];
        const [item] = next.splice(from, 1);
        next.splice(to, 0, item);
        setData('members', next);
    };
    const remove = (index: number) => {
        const next = data.members.filter((_, i) => i !== index);
        const gone = data.members[index].product_id;
        setData((now) => ({ ...now, members: next, default_product_id: now.default_product_id === gone ? (next[0]?.product_id ?? null) : now.default_product_id }));
    };
    const shop = (storefrontId: number, patch: Partial<Shop>) => setData('shops', data.shops.map((s) => (s.storefront_id === storefrontId ? { ...s, ...patch } : s)));

    const save = (moveThem: boolean) => {
        form.transform((now) => ({ ...now, move: moveThem }) as Values);
        const options = { preserveScroll: true, onSuccess: () => setRenaming({}) };
        if (id === null) form.post('/manage/variants', options);
        else form.put(`/manage/variants/${id}`, options);
    };

    const name = (row: { ar: string; en: string } | undefined) => (row ? (locale === 'en' ? row.en : row.ar) : '');
    const colorOptions = useMemo(() => colors.map((c) => ({ value: String(c.id), label: locale === 'en' ? c.en : c.ar, hint: locale === 'en' ? c.ar : c.en })), [colors, locale]);
    const sizeKinds: Record<string, string> = {
        clothing: t('groups.size_clothing', 'ملابس'),
        shoes: t('groups.size_shoes', 'أحذية'),
        watch: t('groups.size_watch', 'ساعات'),
        general: t('groups.size_general', 'عام'),
    };
    const sizeOptions = useMemo(
        () => sizes.map((s) => ({ value: String(s.id), label: locale === 'en' ? s.en : s.ar, hint: sizeKinds[s.type ?? ''] ?? undefined })),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [sizes, locale],
    );
    const photos = data.members.flatMap((member) => known[member.product_id]?.photos ?? []);
    const main = data.image_path ? (photos.find((photo) => photo.path === data.image_path)?.url ?? null) : (base?.cover ?? null);
    const copyOf = Object.values(known).find(
        (product) =>
            data.members.some((member) => member.product_id === product.id) &&
            ((product.title_ar !== '' && product.title_ar.trim() === data.title_ar.trim()) || (product.title_en !== '' && product.title_en.trim() === data.title_en.trim())),
    );
    const sameText = base && id !== null && data.description_ar !== '' && base.description_ar.trim() === data.description_ar.trim();
    const option = (member: Member) =>
        [
            data.by_color ? name(colors.find((c) => c.id === member.color_id)) : '',
            data.by_size ? name(sizes.find((s) => s.id === member.size_id)) : '',
            data.by_other ? (locale === 'en' ? member.other_en : member.other_ar) : '',
        ]
            .filter((part) => part !== '')
            .join(' / ');

    return (
        <ManageLayout title={id === null ? t('groups.new', 'مجموعة جديدة') : t('groups.edit', 'تعديل المجموعة')}>
            <form
                className="space-y-8"
                onSubmit={(event) => {
                    event.preventDefault();
                    save(false);
                }}
            >
                {errors.group ? <Alert tone="error">{errors.group}</Alert> : null}

                <section className="space-y-3">
                    <h2 className="text-base font-semibold">{t('groups.products', 'المنتجات')}</h2>
                    <ProductSearchBox chosen={data.members.map((member) => member.product_id)} full={data.members.length >= max} own={id} onAdd={add} />
                    {errors.members ? <p className="text-sm text-destructive">{errors.members}</p> : null}
                </section>

                <section className="space-y-3">
                    <h2 className="text-base font-semibold">{t('groups.varies', 'ما الذي يختلف بينها؟')}</h2>
                    <div className="flex flex-wrap gap-6">
                        {(
                            [
                                ['by_color', t('groups.color', 'اللون')],
                                ['by_size', t('groups.size', 'المقاس')],
                                ['by_other', t('groups.other', 'شيء آخر')],
                            ] as const
                        ).map(([key, label]) => (
                            <label key={key} className="flex items-center gap-2 text-sm">
                                <Checkbox checked={data[key]} onCheckedChange={(on) => setData(key, on === true)} />
                                {label}
                            </label>
                        ))}
                    </div>
                    {data.by_other ? (
                        <div className="grid max-w-2xl gap-4 sm:grid-cols-2">
                            <TextField label={t('groups.other_name_ar', 'اسم الاختلاف بالعربية')} dir="rtl" value={data.other_name_ar} onChange={(v) => setData('other_name_ar', v)} placeholder={t('groups.other_example', 'السوار')} />
                            <TextField label={t('groups.other_name_en', 'اسم الاختلاف بالإنجليزية')} dir="ltr" value={data.other_name_en} onChange={(v) => setData('other_name_en', v)} placeholder="Strap" />
                        </div>
                    ) : null}
                    {errors.varies ?? errors.other_name ? <p className="text-sm text-destructive">{errors.varies ?? errors.other_name}</p> : null}
                </section>

                {data.members.length > 0 ? (
                    <section className="space-y-3">
                        <h2 className="text-base font-semibold">{t('groups.values', 'القيم والترتيب والمنتج الأساسي')}</h2>
                        <p className="text-sm text-muted-foreground">{t('groups.values_hint', 'اسحب الصف لتغيير الترتيب، أو استخدم الأسهم. صفحة المجموعة تفتح على المنتج الأساسي.')}</p>
                        <ol className="divide-y rounded-md border">
                            {data.members.map((member, index) => {
                                const product = known[member.product_id];
                                const problem = errors[`members.${index}`];
                                return (
                                    <li
                                        key={member.product_id}
                                        onDragOver={(event) => {
                                            event.preventDefault();
                                            if (dragging !== null && dragging !== index) {
                                                move(dragging, index);
                                                setDragging(index);
                                            }
                                        }}
                                        className={cn('space-y-3 bg-card p-3', dragging === index && 'opacity-50', problem && 'bg-destructive/5')}
                                    >
                                        <div className="flex items-center gap-3">
                                            <span
                                                draggable
                                                onDragStart={(event) => {
                                                    setDragging(index);
                                                    event.dataTransfer.effectAllowed = 'move';
                                                }}
                                                onDragEnd={() => setDragging(null)}
                                            >
                                                <GripVertical className="size-4 cursor-grab text-muted-foreground" aria-hidden />
                                            </span>
                                            {product?.cover ? (
                                                <img src={product.cover} alt="" className="size-12 shrink-0 rounded border bg-white object-contain" />
                                            ) : (
                                                <span className="size-12 shrink-0 rounded border bg-muted" />
                                            )}
                                            <span className="min-w-0 flex-1 space-y-1">
                                                <span className="block truncate text-sm">{product ? (locale === 'en' ? product.title_en : product.title_ar) || `#${product.id}` : t('groups.loading', 'جاري التحميل…')}</span>
                                                {product ? <Facts product={product} shops={shops} own={id} /> : null}
                                            </span>
                                            <label className="flex shrink-0 items-center gap-1.5 text-xs">
                                                <input
                                                    type="radio"
                                                    name="default_product"
                                                    checked={data.default_product_id === member.product_id}
                                                    onChange={() => setData('default_product_id', member.product_id)}
                                                />
                                                {t('groups.default', 'المنتج الأساسي')}
                                            </label>
                                            <button type="button" className="rounded p-1 hover:bg-muted disabled:opacity-30" onClick={() => move(index, index - 1)} disabled={index === 0} aria-label={t('picker.up', 'تحريك لأعلى')}>
                                                <ArrowUp className="size-4" />
                                            </button>
                                            <button type="button" className="rounded p-1 hover:bg-muted disabled:opacity-30" onClick={() => move(index, index + 1)} disabled={index === data.members.length - 1} aria-label={t('picker.down', 'تحريك لأسفل')}>
                                                <ArrowDown className="size-4" />
                                            </button>
                                            <button type="button" className="rounded p-1 hover:bg-muted" onClick={() => remove(index)} aria-label={t('groups.unlink', 'إخراج من المجموعة')} title={t('groups.unlink', 'إخراج من المجموعة')}>
                                                <X className="size-4" />
                                            </button>
                                        </div>
                                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                            {data.by_color ? (
                                                <Combobox label={t('groups.color', 'اللون')} value={member.color_id === null ? null : String(member.color_id)} onChange={(v) => change(index, { color_id: v === null ? null : Number(v) })} options={colorOptions} />
                                            ) : null}
                                            {data.by_size ? (
                                                <Combobox label={t('groups.size', 'المقاس')} value={member.size_id === null ? null : String(member.size_id)} onChange={(v) => change(index, { size_id: v === null ? null : Number(v) })} options={sizeOptions} />
                                            ) : null}
                                            {data.by_other ? (
                                                <>
                                                    <TextField label={t('groups.value_ar', ':name بالعربية', { name: data.other_name_ar || t('groups.value', 'القيمة') })} dir="rtl" value={member.other_ar} onChange={(v) => change(index, { other_ar: v })} />
                                                    <TextField label={t('groups.value_en', ':name بالإنجليزية', { name: data.other_name_en || t('groups.value', 'القيمة') })} dir="ltr" value={member.other_en} onChange={(v) => change(index, { other_en: v })} />
                                                </>
                                            ) : null}
                                        </div>
                                        {problem ? <p className="text-sm text-destructive">{problem}</p> : null}
                                    </li>
                                );
                            })}
                        </ol>
                        {errors.default_product_id ? <p className="text-sm text-destructive">{errors.default_product_id}</p> : null}
                    </section>
                ) : null}

                <section className="space-y-4">
                    <h2 className="text-base font-semibold">{t('groups.texts', 'الاسم والوصف')}</h2>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <TextField label={t('groups.title_ar', 'الاسم بالعربية')} required dir="rtl" value={data.title_ar} onChange={(v) => setData('title_ar', v)} error={errors.title_ar ?? null} hint={t('groups.title_hint', 'يُقترح من الكلمات المشتركة بين أسماء المنتجات. إن بقي فارغًا فاكتب اسمًا.')} />
                        <TextField label={t('groups.title_en', 'الاسم بالإنجليزية')} required dir="ltr" value={data.title_en} onChange={(v) => setData('title_en', v)} error={errors.title_en ?? null} />
                        <TextareaField label={t('groups.description_ar', 'الوصف القصير بالعربية')} rows={4} value={data.description_ar} onChange={(v) => setData('description_ar', v)} error={errors.description_ar ?? null} />
                        <TextareaField label={t('groups.description_en', 'الوصف القصير بالإنجليزية')} rows={4} value={data.description_en} onChange={(v) => setData('description_en', v)} error={errors.description_en ?? null} />
                    </div>
                    {copyOf ? <Alert tone="warning">{t('groups.copy_title', 'الاسم مطابق تمامًا لاسم أحد المنتجات. غيّره حتى يفرّق جوجل بين الصفحتين.')}</Alert> : null}
                    {sameText ? <Alert tone="warning">{t('groups.copy_text', 'الوصف نسخة من وصف المنتج الأساسي. الأفضل أن يتحدث عن المجموعة كلها.')}</Alert> : null}
                </section>

                {photos.length > 0 ? (
                    <section className="space-y-3">
                        <h2 className="text-base font-semibold">{t('groups.photo', 'الصورة الرئيسية')}</h2>
                        <p className="text-sm text-muted-foreground">{t('groups.photo_hint', 'صورة بطاقة المجموعة. إن لم تختر، تُستخدم صورة المنتج الأساسي.')}</p>
                        <div className="flex max-h-60 flex-wrap gap-2 overflow-y-auto">
                            {photos.map((photo) => {
                                const on = data.image_path === photo.path;
                                return (
                                    <button
                                        key={photo.path}
                                        type="button"
                                        aria-pressed={on}
                                        aria-label={t('groups.choose_photo', 'اختر هذه الصورة')}
                                        onClick={() => setData('image_path', on ? null : photo.path)}
                                        className={cn('rounded border-2 bg-white', on ? 'border-brand' : 'border-transparent')}
                                    >
                                        <img src={photo.url} alt="" loading="lazy" className="size-20 object-contain" />
                                    </button>
                                );
                            })}
                        </div>
                    </section>
                ) : null}

                <section className="space-y-4">
                    <h2 className="text-base font-semibold">{t('groups.shops', 'المتاجر')}</h2>
                    {errors.shops ? <p className="text-sm text-destructive">{errors.shops}</p> : null}
                    {shops.map((info) => {
                        const row = data.shops.find((s) => s.storefront_id === info.id);
                        if (!row) return null;
                        const saved = values.shops.find((s) => s.storefront_id === info.id)?.slug ?? '';
                        const shown = data.members.filter((member) => known[member.product_id]?.active && known[member.product_id]?.shops[info.id]?.visible).length;
                        return (
                            <div key={info.id} className="space-y-4 rounded-md border p-4">
                                <SwitchField label={info.name} checked={row.is_visible} onChange={(on) => shop(info.id, { is_visible: on })} />
                                {row.is_visible && data.members.length > 1 && shown < 2 && missing === '' ? (
                                    <Alert tone="warning">{t('groups.few', 'الظاهر من منتجاتها في هذا المتجر :count. لن تظهر المجموعة فيه حتى يظهر منتجان على الأقل.', { count: shown })}</Alert>
                                ) : null}
                                {row.is_visible ? (
                                    <>
                                        {saved !== '' && !renaming[info.id] ? (
                                            <p className="flex flex-wrap items-center gap-2 text-sm">
                                                <a href={`${info.url ?? ''}/product/${saved}`} target="_blank" rel="noreferrer" dir="ltr" className="break-all text-brand underline">
                                                    /product/{saved}
                                                </a>
                                                <Button type="button" size="sm" variant="outline" onClick={() => setRenaming((now) => ({ ...now, [info.id]: true }))}>
                                                    {t('groups.rename', 'تغيير الرابط')}
                                                </Button>
                                            </p>
                                        ) : (
                                            <TextField
                                                label={t('groups.address', 'الرابط')}
                                                dir="ltr"
                                                value={row.slug}
                                                onChange={(v) => shop(info.id, { slug: v })}
                                                error={errors[`shops.${info.id}`] ?? null}
                                                hint={
                                                    saved !== ''
                                                        ? t('groups.rename_hint', 'الرابط القديم سيقود إلى الجديد دائمًا.')
                                                        : t('groups.address_hint', 'اتركه فارغًا ليُصنع من الاسم الإنجليزي. إن كان مستخدمًا يُضاف رقم.')
                                                }
                                            />
                                        )}
                                        <details>
                                            <summary className="cursor-pointer text-sm font-medium">{t('groups.search_texts', 'العنوان والوصف في جوجل')}</summary>
                                            <div className="mt-3 grid gap-4 sm:grid-cols-2">
                                                <TextField label={t('groups.meta_title_ar', 'العنوان بالعربية')} dir="rtl" value={row.meta_title_ar} onChange={(v) => shop(info.id, { meta_title_ar: v })} placeholder={data.title_ar} />
                                                <TextField label={t('groups.meta_title_en', 'العنوان بالإنجليزية')} dir="ltr" value={row.meta_title_en} onChange={(v) => shop(info.id, { meta_title_en: v })} placeholder={data.title_en} />
                                                <TextField label={t('groups.meta_description_ar', 'الوصف بالعربية')} dir="rtl" value={row.meta_description_ar} onChange={(v) => shop(info.id, { meta_description_ar: v })} />
                                                <TextField label={t('groups.meta_description_en', 'الوصف بالإنجليزية')} dir="ltr" value={row.meta_description_en} onChange={(v) => shop(info.id, { meta_description_en: v })} />
                                            </div>
                                        </details>
                                    </>
                                ) : null}
                            </div>
                        );
                    })}
                </section>

                {data.members.length > 1 ? (
                    <section className="space-y-3">
                        <h2 className="text-base font-semibold">{t('groups.preview', 'معاينة البطاقة')}</h2>
                        <div className="w-56 overflow-hidden rounded-lg border bg-card">
                            {main ? <img src={main} alt="" className="aspect-square w-full bg-white object-contain" /> : <span className="block aspect-square w-full bg-muted" />}
                            <div className="space-y-2 p-3">
                                <span className="line-clamp-2 block text-sm font-medium">{(locale === 'en' ? data.title_en : data.title_ar) || '…'}</span>
                                <span className="flex flex-wrap gap-1">
                                    {data.members.map((member) => (
                                        <Badge key={member.product_id} variant={(known[member.product_id]?.stock ?? 0) > 0 ? 'neutral' : 'warning'}>
                                            {option(member) || '?'}
                                        </Badge>
                                    ))}
                                </span>
                            </div>
                        </div>
                    </section>
                ) : null}

                {errors.move ? (
                    <Alert tone="warning">
                        <span className="flex flex-wrap items-center gap-3">
                            <span className="flex-1">{errors.move}</span>
                            <Button type="button" size="sm" onClick={() => save(true)} disabled={form.processing}>
                                {t('groups.move_here', 'انقلها إلى هنا')}
                            </Button>
                        </span>
                    </Alert>
                ) : null}

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing || !form.isDirty || data.members.length < 2}>
                            {t('groups.save', 'حفظ')}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => router.visit('/manage/variants')}>
                            {t('groups.back', 'رجوع')}
                        </Button>
                    </div>
                    {id !== null ? (
                        <ConfirmAction
                            title={t('groups.delete', 'حذف المجموعة')}
                            consequence={t('groups.delete_what', 'تُحذف المجموعة فقط، وتبقى منتجاتها كما هي. رابطها سيقود إلى المنتج الأساسي دائمًا.')}
                            confirmLabel={t('groups.delete', 'حذف المجموعة')}
                            onConfirm={() => router.delete(`/manage/variants/${id}`)}
                            trigger={
                                <Button type="button" variant="outline">
                                    <Trash2 className="size-4" />
                                    {t('groups.delete', 'حذف المجموعة')}
                                </Button>
                            }
                        />
                    ) : null}
                </div>
            </form>
        </ManageLayout>
    );
}

function Facts({ product, shops, own }: { product: Product; shops: Props['shops']; own: number | null }) {
    const t = useT();
    const locale = useLocale();
    return (
        <span className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
            {shops.map((info) => {
                const on = product.shops[info.id];
                return on ? (
                    <span key={info.id}>
                        {info.name}: <bdi dir="ltr">EGP {money.format(on.price)}</bdi>
                        {on.visible ? '' : ` (${t('groups.hidden', 'مخفي')})`}
                    </span>
                ) : null;
            })}
            <span>{product.stock > 0 ? t('groups.stock', 'المخزون :count', { count: product.stock }) : t('groups.out', 'غير متوفر')}</span>
            {product.code ? <bdi dir="ltr">{product.code}</bdi> : null}
            {!product.active ? <Badge variant="warning">{t('groups.inactive', 'المنتج متوقف')}</Badge> : null}
            {product.group && product.group.id !== own ? (
                <Badge variant="warning">{t('groups.already', 'في مجموعة «:name»', { name: locale === 'en' ? product.group.title_en : product.group.title_ar })}</Badge>
            ) : null}
            {product.old_options ? <Badge variant="warning">{t('groups.has_old', 'به خيارات قديمة')}</Badge> : null}
        </span>
    );
}

function ProductSearchBox({ chosen, full, own, onAdd }: { chosen: number[]; full: boolean; own: number | null; onAdd: (product: Product) => void }) {
    const t = useT();
    const locale = useLocale();
    const [term, setTerm] = useState('');
    const [hits, setHits] = useState<Product[] | null>([]);
    const [busy, setBusy] = useState(false);
    const latest = useRef(0);

    const search = useCallback(async (q: string) => {
        const ticket = ++latest.current;
        if (q.length < 2) {
            setHits([]);
            return;
        }
        setBusy(true);
        const rows = await read<Product[]>(`/manage/variants/products?q=${encodeURIComponent(q)}`);
        if (ticket !== latest.current) return;
        setBusy(false);
        setHits(rows);
    }, []);
    useEffect(() => {
        const timer = setTimeout(() => void search(term.trim()), 300);
        return () => clearTimeout(timer);
    }, [term, search]);

    return (
        <div className="space-y-2">
            <Input
                value={term}
                onChange={(event) => setTerm(event.target.value)}
                disabled={full}
                autoComplete="off"
                aria-label={t('groups.find', 'ابحث باسم المنتج أو الماركة أو الكود')}
                placeholder={t('groups.find', 'ابحث باسم المنتج أو الماركة أو الكود')}
            />
            <p className="text-xs text-muted-foreground" role="status">
                {full
                    ? t('groups.full', 'اكتمل عدد المنتجات.')
                    : busy
                      ? t('groups.searching', 'جاري البحث…')
                      : hits === null
                        ? t('groups.search_failed', 'تعذّر البحث. حدّث الصفحة وحاول مرة أخرى.')
                        : term.trim().length >= 2 && hits.length === 0
                          ? t('groups.no_product', 'لا يوجد منتج يطابق البحث.')
                          : t('groups.pick', 'اضغط على منتج لإضافته. المنتج يكون في مجموعة واحدة.')}
            </p>
            {hits !== null && hits.length > 0 && !full ? (
                <ul className="max-h-80 divide-y overflow-y-auto rounded-md border">
                    {hits.map((hit) => {
                        const picked = chosen.includes(hit.id);
                        return (
                            <li key={hit.id}>
                                <button type="button" className="flex w-full items-center gap-3 p-2 text-start hover:bg-muted disabled:cursor-default disabled:opacity-50" disabled={picked || hit.old_options} onClick={() => onAdd(hit)}>
                                    {hit.cover ? <img src={hit.cover} alt="" className="size-12 shrink-0 rounded border bg-white object-contain" /> : <span className="size-12 shrink-0 rounded border bg-muted" />}
                                    <span className="min-w-0 flex-1 space-y-1">
                                        <span className="block truncate text-sm">{(locale === 'en' ? hit.title_en : hit.title_ar) || `#${hit.id}`}</span>
                                        <Facts product={hit} shops={shopsOf(hit)} own={own} />
                                    </span>
                                    {picked ? <span className="text-xs text-muted-foreground">{t('picker.added', 'مضاف')}</span> : <Plus className="size-4 shrink-0" />}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            ) : null}
        </div>
    );
}

/** In the search the shops are not named again: one price line is enough there. */
function shopsOf(product: Product): Props['shops'] {
    const first = Object.keys(product.shops)[0];
    return first === undefined ? [] : [{ id: Number(first), name: '', url: null }];
}
