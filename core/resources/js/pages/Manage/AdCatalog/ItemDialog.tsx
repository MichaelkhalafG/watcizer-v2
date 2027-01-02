import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import { TextareaField, TextField } from '@/components/form/TextField';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** One product of the ad catalog: what Meta and Google receive of it, and the texts and photo used for the catalog only. */

interface Loaded {
    meta: Record<string, string> | null;
    google: Record<string, string> | null;
    warnings: string[];
    photos: { path: string; url: string }[];
    set: { title: string | null; description: string | null; image_path: string | null; label_3: string | null; label_4: string | null };
}

export function ItemDialog({ base, id, onClose }: { base: string; id: number; onClose: () => void }) {
    const t = useT();
    const [item, setItem] = useState<Loaded | null>(null);
    const [failed, setFailed] = useState(false);
    const form = useForm<{ title: string; description: string; image_path: string | null; label_3: string; label_4: string }>({ title: '', description: '', image_path: null, label_3: '', label_4: '' });
    const { data, setData, errors } = form;

    useEffect(() => {
        void fetch(`${base}/items/${id}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((body: { data: Loaded }) => {
                setItem(body.data);
                const { set } = body.data;
                setData({ title: set.title ?? '', description: set.description ?? '', image_path: set.image_path, label_3: set.label_3 ?? '', label_4: set.label_4 ?? '' });
            })
            .catch(() => setFailed(true));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [base, id]);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={t('ad_catalog.item', 'المنتج في الكتالوج')} className="max-h-[90vh] max-w-3xl overflow-y-auto">
                {failed ? <Alert tone="error">{t('ad_catalog.item_failed', 'تعذّر تحميل المنتج. أغلق النافذة وحاول مرة أخرى.')}</Alert> : null}
                {item ? (
                    <div className="space-y-6">
                        {item.warnings.length > 0 ? (
                            <Alert tone="warning">
                                <ul className="list-disc ps-5">
                                    {item.warnings.map((warning) => (
                                        <li key={warning}>{warning}</li>
                                    ))}
                                </ul>
                            </Alert>
                        ) : null}
                        <form
                            className="space-y-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                form.put(`${base}/items/${id}`, { preserveScroll: true, preserveState: true, onSuccess: onClose });
                            }}
                        >
                            <p className="text-sm text-muted-foreground">{t('ad_catalog.item_hint', 'للكتالوج فقط، والمنتج نفسه لا يتغير. الخانة الفارغة تعني نص المنتج. يجب أن يصف العنوان المنتج بصدق.')}</p>
                            <TextField label={t('ad_catalog.item_title', 'العنوان (بالإنجليزية)')} dir="ltr" value={data.title} onChange={(value) => setData('title', value)} placeholder={item.set.title ? undefined : (item.meta?.title ?? '')} error={errors.title ?? null} />
                            <TextareaField label={t('ad_catalog.item_description', 'الوصف (بالإنجليزية)')} rows={4} value={data.description} onChange={(value) => setData('description', value)} placeholder={item.set.description ? undefined : (item.meta?.description ?? '').slice(0, 300)} error={errors.description ?? null} />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <TextField label={t('ad_catalog.label_3', 'العلامة 3')} value={data.label_3} onChange={(value) => setData('label_3', value)} error={errors.label_3 ?? null} />
                                <TextField label={t('ad_catalog.label_4', 'العلامة 4')} value={data.label_4} onChange={(value) => setData('label_4', value)} error={errors.label_4 ?? null} />
                            </div>
                            <div className="space-y-2">
                                <span className="text-sm font-medium">{t('ad_catalog.item_photo', 'الصورة')}</span>
                                <div className="flex max-h-44 flex-wrap gap-2 overflow-y-auto">
                                    {item.photos.map((photo, index) => {
                                        const on = data.image_path === null ? index === 0 : data.image_path === photo.path;
                                        return (
                                            <button key={photo.path} type="button" aria-pressed={on} aria-label={t('ad_catalog.choose_photo', 'اختر هذه الصورة')} onClick={() => setData('image_path', index === 0 ? null : photo.path)} className={cn('rounded border-2 bg-white', on ? 'border-brand' : 'border-transparent')}>
                                                <img src={photo.url} alt="" loading="lazy" className="size-16 object-contain" />
                                            </button>
                                        );
                                    })}
                                </div>
                                {errors.image_path ? <p className="text-sm text-destructive">{errors.image_path}</p> : null}
                            </div>
                            <Button type="submit" disabled={form.processing}>{t('ad_catalog.save', 'حفظ')}</Button>
                        </form>
                        {item.meta === null ? (
                            <Alert tone="info">{t('ad_catalog.no_line', 'هذا المنتج غير معروض في المتجر، فلا يوجد ما يُرسل.')}</Alert>
                        ) : (
                            (['meta', 'google'] as const).map((feed) => (
                                <details key={feed}>
                                    <summary className="cursor-pointer text-sm font-medium">{feed === 'meta' ? t('ad_catalog.as_meta', 'كما يستلمه Meta') : t('ad_catalog.as_google', 'كما يستلمه Google')}</summary>
                                    <dl className="mt-2 grid grid-cols-[12rem_1fr] gap-x-3 gap-y-1 text-xs" dir="ltr">
                                        {Object.entries(item[feed] ?? {}).map(([field, value]) => (
                                            <div key={field} className="contents">
                                                <dt className="text-muted-foreground">{field}</dt>
                                                <dd className="break-all">{value === '' ? '—' : value}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                </details>
                            ))
                        )}
                    </div>
                ) : failed ? null : (
                    <p className="text-sm text-muted-foreground">{t('ad_catalog.loading', 'جاري التحميل…')}</p>
                )}
            </DialogContent>
        </Dialog>
    );
}
