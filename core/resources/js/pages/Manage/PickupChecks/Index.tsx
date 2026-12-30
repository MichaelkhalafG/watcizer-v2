import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

import { ConfirmAction } from '@/components/manage/ConfirmAction';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Num } from '@/components/ui/bidi';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';
import type { SharedProps } from '@/types';

/**
 * Pickups awaiting confirmation (release 29 Dec 2026) - the pay-at-store pickups of one shop to call about, the one with
 * the least time left first. A marked row says why it looks suspicious; the mark never decides anything by itself. The
 * second view holds the reservations made before the release: nothing cancels those automatically.
 */

interface Item {
    title: string;
    quantity: number;
    gift: boolean;
}

interface PickupRow {
    id: number;
    number: string;
    at: string | null;
    store: string;
    items: Item[];
    name: string | null;
    phone: string | null;
    minutes_left: number | null;
    reasons: string[];
}

interface Props {
    storefront: { id: number; name: string };
    storefronts: { value: string; label: string }[];
    view: 'waiting' | 'old';
    counts: { waiting: number; old: number };
    rows: PickupRow[];
    page: number;
    pages: number;
}

export default function PickupChecksIndex({ storefront, storefronts, view, counts, rows, page, pages }: Props) {
    const t = useT();
    const { errors } = usePage<SharedProps>().props;
    const [busy, setBusy] = useState(false);
    const base = `/manage/storefronts/${storefront.id}/pickup-checks`;
    const post = (id: number, step: 'confirm' | 'cancel') => {
        setBusy(true);
        router.post(`${base}/${id}/${step}`, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const go = (next: Record<string, string | number>) => router.get(base, next, { preserveScroll: true });
    const left = (minutes: number) =>
        minutes >= 60
            ? t('pickup_checks.left_hours', ':h س :m د', { h: Math.floor(minutes / 60), m: minutes % 60 })
            : t('pickup_checks.left_minutes', ':m دقيقة', { m: minutes });

    return (
        <ManageLayout
            title={t('pickup_checks.title', 'حجوزات في انتظار التأكيد')}
            crumbs={[{ label: t('common.home', 'الرئيسية'), href: '/manage' }, { label: t('pickup_checks.title', 'حجوزات في انتظار التأكيد') }]}
        >
            <div className="space-y-4">
                <div className="flex flex-wrap items-center gap-2">
                    <Select
                        aria-label={t('common.storefront', 'المتجر')}
                        className="w-56"
                        value={String(storefront.id)}
                        onChange={(event) => router.visit(`/manage/storefronts/${event.target.value}/pickup-checks`)}
                    >
                        {storefronts.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </Select>
                    <Button size="sm" variant={view === 'waiting' ? 'default' : 'outline'} aria-pressed={view === 'waiting'} onClick={() => go({})}>
                        {t('pickup_checks.view_waiting', 'في انتظار التأكيد (:count)', { count: counts.waiting })}
                    </Button>
                    <Button size="sm" variant={view === 'old' ? 'default' : 'outline'} aria-pressed={view === 'old'} onClick={() => go({ view: 'old' })}>
                        {t('pickup_checks.view_old', 'حجوزات قديمة (:count)', { count: counts.old })}
                    </Button>
                </div>
                <p className="max-w-3xl text-sm text-muted-foreground">
                    {view === 'waiting'
                        ? t('pickup_checks.intro', 'اتصل بالعميل ثم أكّد الحجز. الحجز الذي لا يُؤكَّد قبل انتهاء وقته يُلغى تلقائيًا وتعود قطعه إلى المخزون.')
                        : t('pickup_checks.intro_old', 'حجوزات الدفع في الفرع التي تمت قبل بدء التأكيد. لا يُلغيها النظام تلقائيًا؛ افتح الطلب لتجهيزه أو إلغائه.')}
                </p>
                {errors.pickup ? <Alert tone="error">{errors.pickup}</Alert> : null}
                {rows.length === 0 ? <p className="rounded-lg border bg-card p-6 text-sm text-muted-foreground">{t('pickup_checks.empty', 'لا توجد حجوزات هنا الآن.')}</p> : null}

                <ul className="space-y-3">
                    {rows.map((row) => (
                        <li key={row.id} className={`rounded-lg border bg-card p-4 ${row.reasons.length > 0 ? 'border-warning' : ''}`}>
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                <div className="min-w-0 space-y-1 text-sm">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <Link href={`/manage/orders/${row.id}`} className="font-semibold underline-offset-4 hover:underline">
                                            <Num>#{row.number}</Num>
                                        </Link>
                                        <span className="text-muted-foreground">
                                            <Num>{row.at ?? '—'}</Num> · {row.store}
                                        </span>
                                    </p>
                                    <p>
                                        <bdi>{row.name ?? '—'}</bdi>
                                        {row.phone ? (
                                            <>
                                                {' · '}
                                                <a href={`tel:${row.phone}`} dir="ltr" className="font-medium underline-offset-4 hover:underline">
                                                    {row.phone}
                                                </a>
                                            </>
                                        ) : null}
                                    </p>
                                    {row.items.map((item, i) => (
                                        <p key={i}>
                                            <bdi>{item.title}</bdi> <Num>×{item.quantity}</Num> {item.gift ? <Badge variant="success">{t('orders.gift', 'هدية')}</Badge> : null}
                                        </p>
                                    ))}
                                    {row.reasons.length > 0 ? (
                                        <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                            <Badge variant="destructive">{t('pickup_checks.suspicious', 'مشكوك فيه')}</Badge>
                                            {row.reasons.map((reason) => (
                                                <Badge key={reason} variant="warning">
                                                    {reason}
                                                </Badge>
                                            ))}
                                        </div>
                                    ) : null}
                                </div>
                                {row.minutes_left !== null ? (
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge variant={row.minutes_left < 180 ? 'destructive' : 'neutral'}>{t('pickup_checks.left', 'باقٍ :time', { time: left(row.minutes_left) })}</Badge>
                                        <Button size="sm" disabled={busy} onClick={() => post(row.id, 'confirm')}>
                                            {t('pickup_checks.confirm', 'تأكيد')}
                                        </Button>
                                        <ConfirmAction
                                            title={t('pickup_checks.cancel_title', 'إلغاء الحجز :number', { number: row.number })}
                                            confirmLabel={t('pickup_checks.cancel_confirm', 'ألغِ الحجز')}
                                            consequence={t('pickup_checks.cancel_consequence', 'يُلغى الطلب، وتعود قطعه إلى المخزون، وتصل للعميل رسالة الإلغاء المعتادة إن كان قد كتب بريدًا إلكترونيًا.')}
                                            onConfirm={() => post(row.id, 'cancel')}
                                            disabled={busy}
                                            trigger={
                                                <Button size="sm" variant="outline" disabled={busy}>
                                                    {t('pickup_checks.cancel', 'إلغاء')}
                                                </Button>
                                            }
                                        />
                                    </div>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ul>

                {pages > 1 ? (
                    <div className="flex items-center gap-2 text-sm">
                        {[page - 1, page + 1].map((next, i) => (
                            <Button key={i} size="sm" variant="outline" disabled={next < 1 || next > pages} onClick={() => go(view === 'old' ? { view, page: next } : { page: next })}>
                                {i === 0 ? t('pickup_checks.previous', 'السابق') : t('pickup_checks.next', 'التالي')}
                            </Button>
                        ))}
                        <Num>{`${page} / ${pages}`}</Num>
                    </div>
                ) : null}
            </div>
        </ManageLayout>
    );
}
