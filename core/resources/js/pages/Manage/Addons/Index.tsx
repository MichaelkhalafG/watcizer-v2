import { router, useForm } from '@inertiajs/react';

import { ImageField } from '@/components/form/ImageField';
import { SwitchField } from '@/components/form/SwitchField';
import { TextField } from '@/components/form/TextField';
import { ConfirmAction } from '@/components/manage/ConfirmAction';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';

/**
 * Cart add-ons (the Christmas release, 2026-11-29) — the team's page, per shop, administrators only.
 *
 * An add-on is something the cart offers for a fixed price, ONCE PER ORDER: gift wrapping first, and whatever the
 * team adds after it. The cart shows every active one as a checkbox row in this order. The price is charged as its own
 * line under delivery: it does not count toward free shipping, and no discount code reduces it.
 *
 * Switching one off (or deleting it) takes it out of every cart at once; orders already placed keep the name and the
 * price they were charged.
 */

interface Addon {
    id: number;
    name_en: string;
    name_ar: string;
    line_en: string | null;
    line_ar: string | null;
    image_path: string | null;
    image_url: string | null;
    price: string;
    is_active: boolean;
    sort_order: number;
}

interface Props {
    storefront: { id: number; name: string; currency: string };
    storefronts: { value: string; label: string }[];
    addons: Addon[];
}

function AddonForm({ base, addon, nextOrder }: { base: string; addon: Addon | null; nextOrder: number }) {
    const t = useT();
    const form = useForm({
        name_en: addon?.name_en ?? '',
        name_ar: addon?.name_ar ?? '',
        line_en: addon?.line_en ?? '',
        line_ar: addon?.line_ar ?? '',
        image_path: addon?.image_path ?? '',
        price: addon?.price ?? '',
        is_active: addon?.is_active ?? true,
        sort_order: String(addon?.sort_order ?? nextOrder),
        // a full-record save (FullReplace): every field of the row is in this form
        _complete: 1,
    });
    const errors = form.errors;

    return (
        <form
            className="rounded-md border p-4"
            data-testid={addon === null ? 'addon-new' : `addon-${addon.id}`}
            onSubmit={(event) => {
                event.preventDefault();
                if (addon === null) {
                    form.post(base, { preserveScroll: true, onSuccess: () => form.reset() });
                } else {
                    form.put(`${base}/${addon.id}`, { preserveScroll: true });
                }
            }}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-sm font-semibold">
                    {addon === null ? t('addons.new', 'إضافة جديدة') : addon.name_ar}
                </h2>
                {addon !== null ? (
                    <Badge variant={addon.is_active ? 'default' : 'neutral'}>
                        {addon.is_active ? t('addons.state_on', 'تظهر في السلة') : t('addons.state_off', 'متوقفة')}
                    </Badge>
                ) : null}
            </div>

            <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <TextField
                    label={t('addons.name_ar', 'الاسم بالعربية')}
                    required
                    dir="rtl"
                    value={form.data.name_ar}
                    onChange={(value) => form.setData('name_ar', value)}
                    error={errors.name_ar ?? null}
                />
                <TextField
                    label={t('addons.name_en', 'الاسم بالإنجليزية')}
                    required
                    dir="ltr"
                    value={form.data.name_en}
                    onChange={(value) => form.setData('name_en', value)}
                    error={errors.name_en ?? null}
                />
                <TextField
                    label={t('addons.line_ar', 'سطر قصير بالعربية')}
                    dir="rtl"
                    value={form.data.line_ar}
                    onChange={(value) => form.setData('line_ar', value)}
                    error={errors.line_ar ?? null}
                    hint={t('addons.line_hint', 'يظهر تحت الاسم في السلة، مثل: تغليفة واحدة للطلب كله.')}
                />
                <TextField
                    label={t('addons.line_en', 'سطر قصير بالإنجليزية')}
                    dir="ltr"
                    value={form.data.line_en}
                    onChange={(value) => form.setData('line_en', value)}
                    error={errors.line_en ?? null}
                />
                <TextField
                    label={t('addons.price', 'السعر (ج.م)')}
                    required
                    type="number"
                    inputMode="decimal"
                    min={0}
                    step="0.01"
                    dir="ltr"
                    value={form.data.price}
                    onChange={(value) => form.setData('price', value)}
                    error={errors.price ?? null}
                    hint={t('addons.price_hint', 'سعر ثابت يُضاف مرة واحدة للطلب، تحت الشحن. لا يدخل في حد الشحن المجاني ولا تُخصم منه أكواد الخصم.')}
                />
                <TextField
                    label={t('addons.sort_order', 'الترتيب')}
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
                    {addon?.image_url && form.data.image_path === (addon.image_path ?? '') ? (
                        <img src={addon.image_url} alt="" className="size-14 rounded border object-cover" />
                    ) : null}
                    <ImageField
                        type="category"
                        compact
                        label={t('addons.image', 'الصورة')}
                        value={null}
                        onChange={(image) => form.setData('image_path', image === null ? '' : `${image.folder}/${image.file}`)}
                        error={errors.image_path ?? null}
                    />
                    {form.data.image_path !== '' ? (
                        <Button type="button" variant="outline" size="sm" onClick={() => form.setData('image_path', '')}>
                            {t('addons.image_remove', 'بدون صورة')}
                        </Button>
                    ) : null}
                </div>
                <SwitchField
                    label={t('addons.is_active', 'تظهر في السلة')}
                    checked={form.data.is_active}
                    onChange={(checked) => form.setData('is_active', checked)}
                    hint={t('addons.is_active_hint', 'عند الإيقاف تختفي من كل السلال فورًا.')}
                />
            </div>

            <div className="mt-4 flex flex-wrap items-center justify-end gap-2">
                {addon !== null ? (
                    <ConfirmAction
                        title={t('addons.delete_title', 'حذف الإضافة')}
                        consequence={t(
                            'addons.delete_consequence',
                            'تُحذف «:name» من السلة ومن كل سلة اختارتها. الطلبات السابقة تحتفظ باسمها وسعرها كما كانا.',
                            { name: addon.name_ar },
                        )}
                        confirmLabel={t('addons.delete', 'حذف')}
                        trigger={
                            <Button type="button" variant="outline" size="sm">
                                {t('addons.delete', 'حذف')}
                            </Button>
                        }
                        onConfirm={() => router.delete(`${base}/${addon.id}`, { preserveScroll: true })}
                    />
                ) : null}
                <Button type="submit" size="sm" disabled={form.processing}>
                    {addon === null ? t('addons.add', 'إضافة') : t('addons.save', 'حفظ')}
                </Button>
            </div>
        </form>
    );
}

export default function AddonsIndex({ storefront, storefronts, addons }: Props) {
    const t = useT();
    const base = `/manage/storefronts/${storefront.id}/addons`;
    const nextOrder = addons.reduce((max, addon) => Math.max(max, addon.sort_order), 0) + 1;

    return (
        <ManageLayout title={t('addons.title', 'إضافات السلة')}>
            <h1 className="text-lg font-semibold">{t('addons.title', 'إضافات السلة')}</h1>
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <Select
                    aria-label={t('common.storefront', 'المتجر')}
                    className="w-56"
                    value={String(storefront.id)}
                    onChange={(event) => router.visit(`/manage/storefronts/${event.target.value}/addons`)}
                >
                    {storefronts.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                <p className="max-w-3xl text-sm text-muted-foreground">
                    {t(
                        'addons.intro',
                        'ما تعرضه السلة بسعر ثابت، مرة واحدة لكل طلب: تغليف الهدايا أولًا، وما تضيفونه بعده. كل إضافة مفعّلة تظهر في السلة كخانة اختيار بهذا الترتيب، وتُضاف كسطر مستقل تحت الشحن.',
                    )}
                </p>
            </div>

            <div className="mt-4 grid gap-4">
                {addons.length === 0 ? (
                    <p className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                        {t('addons.empty', 'لا توجد إضافات لهذا المتجر بعد. أضف الأولى من النموذج بالأسفل.')}
                    </p>
                ) : null}
                {addons.map((addon) => (
                    <AddonForm key={`${addon.id}-${addon.price}-${addon.sort_order}-${addon.is_active}`} base={base} addon={addon} nextOrder={nextOrder} />
                ))}
                <AddonForm key={`new-${addons.length}`} base={base} addon={null} nextOrder={nextOrder} />
            </div>
        </ManageLayout>
    );
}
