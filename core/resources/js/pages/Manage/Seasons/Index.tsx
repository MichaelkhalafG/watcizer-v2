import { useForm } from '@inertiajs/react';

import { Badge } from '@/components/ui/badge';
import { Ltr } from '@/components/ui/bidi';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';

/**
 * Seasons (the Christmas release, 2026-11-29) — DEVELOPER ONLY.
 *
 * One card per shop: the season chosen for it and an optional start and end that switch it on and off by themselves.
 * The dates are typed in the shops' time (Africa/Cairo); the server stores them in UTC. The badge says what is on
 * RIGHT NOW, which is what the shop is told: a season chosen with a start that has not come reads "off now".
 *
 * With "no season" a shop renders exactly as it always did. A save reaches the shop's pages within its page-cache
 * check (seconds), like any other dashboard edit.
 */

interface Shop {
    id: number;
    name: string;
    season: string;
    /** Cairo wall-clock, `YYYY-MM-DDTHH:mm`, or null */
    starts_at: string | null;
    ends_at: string | null;
    /** the season that is on this second: a season's code, or `none` */
    active: string;
}

interface Option {
    value: string;
    label: string;
}

interface Props {
    shops: Shop[];
    options: Option[];
    timezone: string;
    now: string | null;
}

function ShopSeason({ shop, options }: { shop: Shop; options: Option[] }) {
    const t = useT();
    const form = useForm({
        season: shop.season,
        starts_at: shop.starts_at ?? '',
        ends_at: shop.ends_at ?? '',
    });
    const activeLabel = options.find((option) => option.value === shop.active)?.label ?? shop.active;

    return (
        <form
            className="rounded-md border p-4"
            data-testid={`season-${shop.id}`}
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) => ({
                    season: data.season,
                    starts_at: data.starts_at === '' ? null : data.starts_at,
                    ends_at: data.ends_at === '' ? null : data.ends_at,
                }));
                form.put(`/manage/seasons/${shop.id}`, { preserveScroll: true });
            }}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-sm font-semibold">{shop.name}</h2>
                <Badge variant={shop.active === 'none' ? 'neutral' : 'default'}>
                    {shop.active === 'none'
                        ? t('seasons.off_now', 'لا موسم الآن')
                        : t('seasons.on_now', 'يعمل الآن: :season', { season: activeLabel })}
                </Badge>
            </div>

            <div className="mt-4 grid gap-4 sm:grid-cols-3">
                <label className="grid gap-1 text-sm">
                    <span className="font-medium">{t('seasons.season', 'الموسم')}</span>
                    <select
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={form.data.season}
                        onChange={(event) => form.setData('season', event.target.value)}
                    >
                        {options.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    {form.errors.season ? <span className="text-xs text-destructive">{form.errors.season}</span> : null}
                </label>
                <label className="grid gap-1 text-sm">
                    <span className="font-medium">{t('seasons.starts_at', 'يبدأ (اختياري)')}</span>
                    <Input
                        type="datetime-local"
                        dir="ltr"
                        value={form.data.starts_at}
                        onChange={(event) => form.setData('starts_at', event.target.value)}
                    />
                    {form.errors.starts_at ? <span className="text-xs text-destructive">{form.errors.starts_at}</span> : null}
                </label>
                <label className="grid gap-1 text-sm">
                    <span className="font-medium">{t('seasons.ends_at', 'ينتهي (اختياري)')}</span>
                    <Input
                        type="datetime-local"
                        dir="ltr"
                        value={form.data.ends_at}
                        onChange={(event) => form.setData('ends_at', event.target.value)}
                    />
                    {form.errors.ends_at ? <span className="text-xs text-destructive">{form.errors.ends_at}</span> : null}
                </label>
            </div>

            <div className="mt-4 flex justify-end">
                <Button type="submit" size="sm" disabled={form.processing}>
                    {t('seasons.save', 'حفظ')}
                </Button>
            </div>
        </form>
    );
}

export default function SeasonsIndex({ shops, options, timezone, now }: Props) {
    const t = useT();

    return (
        <ManageLayout title={t('seasons.title', 'المواسم')}>
            <h1 className="text-lg font-semibold">{t('seasons.title', 'المواسم')}</h1>
            <p className="mt-1 text-sm text-muted-foreground">
                {t(
                    'seasons.intro',
                    'موسم كل متجر وموعد بدايته ونهايته. «بدون موسم» يُبقي المتجر كما هو تمامًا. بدون تاريخ بداية يعمل الموسم فور الحفظ، وبدون تاريخ نهاية يبقى حتى تغيّره.',
                )}
            </p>
            <p className="mt-1 text-xs text-muted-foreground">
                {t('seasons.clock', 'التواريخ بتوقيت :timezone. الوقت الآن:', { timezone })} <Ltr>{now ?? ''}</Ltr>
            </p>

            <div className="mt-4 grid gap-4">
                {shops.map((shop) => (
                    <ShopSeason key={shop.id} shop={shop} options={options} />
                ))}
            </div>
        </ManageLayout>
    );
}
