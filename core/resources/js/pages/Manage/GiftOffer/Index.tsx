import { router, useForm } from '@inertiajs/react';

import { SwitchField } from '@/components/form/SwitchField';
import { TextField } from '@/components/form/TextField';
import ProductPicker from '@/components/manage/ProductPicker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';

/**
 * Gift offer (release 29 Dec 2026) - one offer per shop: each watch whose price is above the threshold lets the
 * customer choose a free perfume, and never together with a discount code. The perfumes are picked from the shop's own, with their photo and stock.
 */

interface Offer {
    is_active: boolean;
    starts_at: string;
    ends_at: string;
    threshold: string;
    stock_mode: 'both' | 'express';
    products: number[];
    badge_en: string;
    badge_ar: string;
    title_en: string;
    title_ar: string;
    policy_en: string;
    policy_ar: string;
}

interface Props {
    storefront: { id: number; name: string };
    storefronts: { value: string; label: string }[];
    offer: Offer;
    now: { live: boolean; available: number };
    max: number;
}

export default function GiftOfferIndex({ storefront, storefronts, offer, now, max }: Props) {
    const t = useT();
    const base = `/manage/storefronts/${storefront.id}/gift-offer`;
    const form = useForm<Offer>(offer);
    const { data, setData, errors } = form;

    return (
        <ManageLayout title={t('gift_offer.title', 'عرض الهدية')}>
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant={now.live && now.available > 0 ? 'default' : 'neutral'}>
                    {!now.live
                        ? t('gift_offer.state_off', 'لا يظهر في المتجر الآن')
                        : now.available > 0
                          ? t('gift_offer.state_live', 'يظهر الآن، والعطور المتاحة: :count', { count: now.available })
                          : t('gift_offer.state_empty', 'لا يظهر: كل العطور المختارة غير متوفرة')}
                </Badge>
            </div>
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <Select
                    aria-label={t('common.storefront', 'المتجر')}
                    className="w-56"
                    value={String(storefront.id)}
                    onChange={(event) => router.visit(`/manage/storefronts/${event.target.value}/gift-offer`)}
                >
                    {storefronts.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                <p className="max-w-3xl text-sm text-muted-foreground">
                    {t(
                        'gift_offer.intro',
                        'من يشتري ساعة سعرها أعلى من الحد يختار عطرًا هدية.',
                    )}
                </p>
            </div>
            <ul className="mt-3 max-w-3xl list-disc space-y-1 ps-5 text-sm text-muted-foreground">
                <li>
                    {t(
                        'gift_offer.rule_each',
                        'عطر لكل ساعة: كل ساعة سعرها أعلى من الحد لها عطر واحد. ثلاث ساعات، أو ساعة واحدة بكمية 3، تعني ثلاثة عطور، ويختار العميل عطر كل ساعة على حدة. إن رجعت ساعة يرجع عطرها وحده.',
                    )}
                </li>
                <li>
                    {t(
                        'gift_offer.rule_code',
                        'لا هدية مع كود خصم: أي كود يكتبه العميل (كوبون أو كود العجلة أو دعوة أو شحن مجاني) يُطبَّق وتُزال الهدايا، وإن أزال الكود عاد العرض. لا تُعرض أيضًا مع هدية عرض آخر.',
                    )}
                </li>
                <li>
                    {t('gift_offer.rule_price', 'السعر المحسوب هو سعر الساعة الواحدة بعد التخفيض أو سعر الحملة.')}
                </li>
            </ul>

            <form
                className="mt-6 space-y-8"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(base, { preserveScroll: true });
                }}
            >
                <section className="grid gap-4 rounded-md border p-4 sm:grid-cols-2">
                    <SwitchField label={t('gift_offer.is_active', 'العرض يعمل')} checked={data.is_active} onChange={(checked) => setData('is_active', checked)} />
                    <TextField
                        label={t('gift_offer.threshold', 'سعر الساعة أعلى من (جنيه)')}
                        required
                        type="number"
                        min={0}
                        step="0.01"
                        dir="ltr"
                        value={data.threshold}
                        onChange={(value) => setData('threshold', value)}
                        error={errors.threshold ?? null}
                        hint={t('gift_offer.threshold_hint', 'ساعة بهذا السعر بالضبط لا تحصل على هدية.')}
                    />
                    <TextField
                        label={t('gift_offer.starts_at', 'يبدأ (بتوقيت القاهرة)')}
                        type="datetime-local"
                        dir="ltr"
                        value={data.starts_at}
                        onChange={(value) => setData('starts_at', value)}
                        error={errors.starts_at ?? null}
                    />
                    <TextField
                        label={t('gift_offer.ends_at', 'ينتهي (بتوقيت القاهرة)')}
                        type="datetime-local"
                        dir="ltr"
                        value={data.ends_at}
                        onChange={(value) => setData('ends_at', value)}
                        error={errors.ends_at ?? null}
                    />
                    <label className="grid gap-1.5 text-sm">
                        <span className="font-medium">{t('gift_offer.stock_mode', 'من أي مخزون تُعطى الهدية')}</span>
                        <Select value={data.stock_mode} onChange={(event) => setData('stock_mode', event.target.value === 'express' ? 'express' : 'both')}>
                            <option value="both">{t('gift_offer.stock_both', 'إكسبريس والماركت')}</option>
                            <option value="express">{t('gift_offer.stock_express', 'إكسبريس فقط')}</option>
                        </Select>
                        <span className="text-xs text-muted-foreground">
                            {t('gift_offer.stock_hint', 'يُستخدم مخزون إكسبريس أولًا دائمًا.')}
                        </span>
                    </label>
                </section>

                <section>
                    <h2 className="text-base font-semibold">{t('gift_offer.perfumes', 'العطور الهدية')}</h2>
                    <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
                        {t('gift_offer.perfumes_hint', 'ابحث في عطور هذا المتجر واختر حتى :max. العطر الذي ينفد يختفي من العرض وحده.', { max })}
                    </p>
                    <div className="mt-3">
                        <ProductPicker id="gift-perfumes" searchUrl={`${base}/products`} value={data.products} onChange={(ids) => setData('products', ids)} max={max} showStock />
                    </div>
                    {errors.products ? <p className="mt-2 text-sm text-destructive">{errors.products}</p> : null}
                </section>

                <section>
                    <h2 className="text-base font-semibold">{t('gift_offer.texts', 'النصوص في المتجر')}</h2>
                    <div className="mt-3 grid gap-4 sm:grid-cols-2">
                        <TextField
                            label={t('gift_offer.badge_ar', 'الشارة على الصورة (عربي)')}
                            required
                            dir="rtl"
                            value={data.badge_ar}
                            onChange={(value) => setData('badge_ar', value)}
                            error={errors.badge_ar ?? null}
                        />
                        <TextField
                            label={t('gift_offer.badge_en', 'الشارة على الصورة (إنجليزي)')}
                            required
                            dir="ltr"
                            value={data.badge_en}
                            onChange={(value) => setData('badge_en', value)}
                            error={errors.badge_en ?? null}
                        />
                        <TextField
                            label={t('gift_offer.title_ar', 'عنوان نافذة الاختيار (عربي)')}
                            required
                            dir="rtl"
                            value={data.title_ar}
                            onChange={(value) => setData('title_ar', value)}
                            error={errors.title_ar ?? null}
                        />
                        <TextField
                            label={t('gift_offer.title_en', 'عنوان نافذة الاختيار (إنجليزي)')}
                            required
                            dir="ltr"
                            value={data.title_en}
                            onChange={(value) => setData('title_en', value)}
                            error={errors.title_en ?? null}
                        />
                        <TextField
                            label={t('gift_offer.policy_ar', 'سطر سياسة الاسترجاع (عربي)')}
                            required
                            dir="rtl"
                            value={data.policy_ar}
                            onChange={(value) => setData('policy_ar', value)}
                            error={errors.policy_ar ?? null}
                        />
                        <TextField
                            label={t('gift_offer.policy_en', 'سطر سياسة الاسترجاع (إنجليزي)')}
                            required
                            dir="ltr"
                            value={data.policy_en}
                            onChange={(value) => setData('policy_en', value)}
                            error={errors.policy_en ?? null}
                        />
                    </div>
                </section>

                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing || !form.isDirty}>
                        {t('gift_offer.save', 'حفظ')}
                    </Button>
                </div>
            </form>
        </ManageLayout>
    );
}
