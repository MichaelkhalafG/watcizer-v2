import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { ImageField } from '@/components/form/ImageField';
import { SwitchField } from '@/components/form/SwitchField';
import { TextField } from '@/components/form/TextField';
import { ConfirmAction } from '@/components/manage/ConfirmAction';
import ProductPicker from '@/components/manage/ProductPicker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';

/**
 * Gift guide (the Christmas release, 2026-11-29) — the team's page, per shop.
 *
 * The guide's TILES (a title in both languages, a picture, a link inside the shop, the order, on/off) and the GIFT
 * PICKS: the products that carry the "Gift pick" tag on their card and the "Christmas gift pick" badge on their page.
 * Products are searched and picked, never typed as an id.
 *
 * The shop shows both only while a season is on; what is saved here waits until then.
 */

interface Tile {
    id: number;
    title_en: string;
    title_ar: string;
    image_path: string | null;
    image_url: string | null;
    link: string;
    is_active: boolean;
    sort_order: number;
}

interface Props {
    storefront: { id: number; name: string };
    storefronts: { value: string; label: string }[];
    tiles: Tile[];
    picks: number[];
    limits: { tiles: number; picks: number };
}

function TileForm({ base, tile, nextOrder }: { base: string; tile: Tile | null; nextOrder: number }) {
    const t = useT();
    const form = useForm({
        title_en: tile?.title_en ?? '',
        title_ar: tile?.title_ar ?? '',
        image_path: tile?.image_path ?? '',
        link: tile?.link ?? '',
        is_active: tile?.is_active ?? true,
        sort_order: String(tile?.sort_order ?? nextOrder),
        // a full-record save (FullReplace): every field of the row is in this form
        _complete: 1,
    });
    const errors = form.errors;

    return (
        <form
            className="rounded-md border p-4"
            data-testid={tile === null ? 'tile-new' : `tile-${tile.id}`}
            onSubmit={(event) => {
                event.preventDefault();
                if (tile === null) {
                    form.post(`${base}/tiles`, { preserveScroll: true, onSuccess: () => form.reset() });
                } else {
                    form.put(`${base}/tiles/${tile.id}`, { preserveScroll: true });
                }
            }}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">{tile === null ? t('gift_guide.tile_new', 'بطاقة جديدة') : tile.title_ar}</h3>
                {tile !== null ? (
                    <Badge variant={tile.is_active ? 'default' : 'neutral'}>
                        {tile.is_active ? t('gift_guide.tile_on', 'تظهر') : t('gift_guide.tile_off', 'متوقفة')}
                    </Badge>
                ) : null}
            </div>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <TextField
                    label={t('gift_guide.title_ar', 'العنوان بالعربية')}
                    required
                    dir="rtl"
                    value={form.data.title_ar}
                    onChange={(value) => form.setData('title_ar', value)}
                    error={errors.title_ar ?? null}
                />
                <TextField
                    label={t('gift_guide.title_en', 'العنوان بالإنجليزية')}
                    required
                    dir="ltr"
                    value={form.data.title_en}
                    onChange={(value) => form.setData('title_en', value)}
                    error={errors.title_en ?? null}
                />
                <TextField
                    label={t('gift_guide.link', 'الرابط')}
                    required
                    dir="ltr"
                    value={form.data.link}
                    onChange={(value) => form.setData('link', value)}
                    error={errors.link ?? null}
                    hint={t('gift_guide.link_hint', 'رابط داخل المتجر يبدأ بـ / مثل ‎/category/watches أو ‎/listing?gender=Men.')}
                />
                <TextField
                    label={t('gift_guide.sort_order', 'الترتيب')}
                    required
                    type="number"
                    inputMode="numeric"
                    min={1}
                    step="1"
                    dir="ltr"
                    value={form.data.sort_order}
                    onChange={(value) => form.setData('sort_order', value)}
                    error={errors.sort_order ?? null}
                />
                <div className="flex items-center gap-3">
                    {tile?.image_url && form.data.image_path === (tile.image_path ?? '') ? (
                        <img src={tile.image_url} alt="" className="size-14 rounded border bg-white object-contain" />
                    ) : null}
                    <ImageField
                        type="category"
                        compact
                        label={t('gift_guide.image', 'الصورة')}
                        value={null}
                        onChange={(image) => form.setData('image_path', image === null ? '' : `${image.folder}/${image.file}`)}
                        error={errors.image_path ?? null}
                    />
                    {form.data.image_path !== '' ? (
                        <Button type="button" variant="outline" size="sm" onClick={() => form.setData('image_path', '')}>
                            {t('gift_guide.image_remove', 'بدون صورة')}
                        </Button>
                    ) : null}
                </div>
                <SwitchField
                    label={t('gift_guide.is_active', 'تظهر في دليل الهدايا')}
                    checked={form.data.is_active}
                    onChange={(checked) => form.setData('is_active', checked)}
                />
            </div>
            <div className="mt-4 flex flex-wrap items-center justify-end gap-2">
                {tile !== null ? (
                    <ConfirmAction
                        title={t('gift_guide.tile_delete_title', 'حذف البطاقة')}
                        consequence={t('gift_guide.tile_delete_consequence', 'تُحذف بطاقة «:name» من دليل الهدايا.', { name: tile.title_ar })}
                        confirmLabel={t('gift_guide.delete', 'حذف')}
                        trigger={
                            <Button type="button" variant="outline" size="sm">
                                {t('gift_guide.delete', 'حذف')}
                            </Button>
                        }
                        onConfirm={() => router.delete(`${base}/tiles/${tile.id}`, { preserveScroll: true })}
                    />
                ) : null}
                <Button type="submit" size="sm" disabled={form.processing}>
                    {tile === null ? t('gift_guide.add', 'إضافة') : t('gift_guide.save', 'حفظ')}
                </Button>
            </div>
        </form>
    );
}

export default function GiftGuideIndex({ storefront, storefronts, tiles, picks, limits }: Props) {
    const t = useT();
    const base = `/manage/storefronts/${storefront.id}/gift-guide`;
    const nextOrder = tiles.reduce((max, tile) => Math.max(max, tile.sort_order), 0) + 1;
    const [chosen, setChosen] = useState<number[]>(picks);
    const [saving, setSaving] = useState(false);
    const dirty = chosen.length !== picks.length || chosen.some((id, index) => id !== picks[index]);

    return (
        <ManageLayout title={t('gift_guide.title', 'دليل الهدايا')}>
            <h1 className="text-lg font-semibold">{t('gift_guide.title', 'دليل الهدايا')}</h1>
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <Select
                    aria-label={t('common.storefront', 'المتجر')}
                    className="w-56"
                    value={String(storefront.id)}
                    onChange={(event) => router.visit(`/manage/storefronts/${event.target.value}/gift-guide`)}
                >
                    {storefronts.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                <p className="max-w-3xl text-sm text-muted-foreground">
                    {t(
                        'gift_guide.intro',
                        'بطاقات دليل الهدايا والمنتجات التي تحمل علامة «اختيار هدية». يعرضها المتجر فقط أثناء الموسم؛ ما تحفظه هنا ينتظر حتى يبدأ.',
                    )}
                </p>
            </div>

            <section className="mt-6">
                <h2 className="text-base font-semibold">{t('gift_guide.tiles_heading', 'البطاقات')}</h2>
                <div className="mt-3 grid gap-4">
                    {tiles.length === 0 ? (
                        <p className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                            {t('gift_guide.tiles_empty', 'لا توجد بطاقات لهذا المتجر بعد.')}
                        </p>
                    ) : null}
                    {tiles.map((tile) => (
                        <TileForm key={`${tile.id}-${tile.sort_order}-${tile.is_active}-${tile.image_path}`} base={base} tile={tile} nextOrder={nextOrder} />
                    ))}
                    {tiles.length < limits.tiles ? <TileForm key={`new-${tiles.length}`} base={base} tile={null} nextOrder={nextOrder} /> : null}
                </div>
            </section>

            <section className="mt-8">
                <h2 className="text-base font-semibold">{t('gift_guide.picks_heading', 'اختيارات الهدايا')}</h2>
                <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
                    {t(
                        'gift_guide.picks_intro',
                        'ابحث عن المنتج بالاسم أو الكود واختره. المنتجات هنا تحمل علامة «اختيار هدية» على بطاقتها وشارة «اختيار هدية الكريسماس» في صفحتها، وأول أربعة منها تظهر صورها في بانر الموسم.',
                    )}
                </p>
                <div className="mt-3">
                    <ProductPicker id="gift-picks" searchUrl={`${base}/products`} value={chosen} onChange={setChosen} max={limits.picks} />
                </div>
                <div className="mt-3 flex justify-end">
                    <Button
                        size="sm"
                        disabled={!dirty || saving}
                        onClick={() => {
                            setSaving(true);
                            router.put(`${base}/picks`, { products: chosen }, { preserveScroll: true, onFinish: () => setSaving(false) });
                        }}
                    >
                        {t('gift_guide.picks_save', 'حفظ الاختيارات')}
                    </Button>
                </div>
            </section>
        </ManageLayout>
    );
}
