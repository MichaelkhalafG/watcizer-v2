import { Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useLocale, useT } from '@/lib/i18n';

/** Variants (2 Jan 2027) - the groups that link the colours and sizes of one model. Every colour or size is a product. */

interface GroupRow {
    id: number;
    title_ar: string;
    title_en: string;
    image: string | null;
    count: number;
    in_stock: number;
    default_hidden: boolean;
    shops: { id: number; name: string; is_visible: boolean; slug: string; shown: number }[];
}

interface Props {
    groups: GroupRow[];
    q: string;
    pages: { current: number; last: number; total: number };
}

export default function VariantsIndex({ groups, q, pages }: Props) {
    const t = useT();
    const locale = useLocale();
    const [term, setTerm] = useState(q);
    const go = (to: number) => router.visit(`/manage/variants?${new URLSearchParams({ ...(q ? { q } : {}), page: String(to) }).toString()}`);

    return (
        <ManageLayout title={t('groups.nav', 'المتغيرات')}>
            <p className="max-w-3xl text-sm text-muted-foreground">
                {t('groups.intro', 'كل لون أو مقاس منتج مستقل بسعره ومخزونه. المجموعة تربط هذه المنتجات، ولها صفحة وبطاقة في المتجر، ولا تغيّر المنتجات نفسها.')}
            </p>
            <div className="mt-4 flex flex-wrap items-center gap-2">
                <form
                    className="flex flex-1 gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        router.visit(term.trim() === '' ? '/manage/variants' : `/manage/variants?q=${encodeURIComponent(term.trim())}`);
                    }}
                >
                    <Input
                        className="max-w-sm"
                        value={term}
                        onChange={(event) => setTerm(event.target.value)}
                        placeholder={t('groups.search', 'ابحث باسم المجموعة أو كود منتج')}
                        aria-label={t('groups.search', 'ابحث باسم المجموعة أو كود منتج')}
                    />
                    <Button type="submit" variant="outline">
                        {t('groups.search_button', 'بحث')}
                    </Button>
                </form>
                <Button asChild>
                    <Link href="/manage/variants/create">
                        <Plus className="size-4" />
                        {t('groups.new', 'مجموعة جديدة')}
                    </Link>
                </Button>
            </div>

            {groups.length === 0 ? (
                <p className="mt-8 rounded-md border p-6 text-center text-sm text-muted-foreground">
                    {q === '' ? t('groups.none', 'لا توجد مجموعات بعد.') : t('groups.no_match', 'لا توجد مجموعة تطابق البحث.')}
                </p>
            ) : (
                <ul className="mt-4 divide-y rounded-md border bg-card">
                    {groups.map((group) => (
                        <li key={group.id}>
                            <Link href={`/manage/variants/${group.id}/edit`} className="flex items-center gap-3 p-3 hover:bg-muted">
                                {group.image ? (
                                    <img src={group.image} alt="" className="size-14 shrink-0 rounded border bg-white object-contain" />
                                ) : (
                                    <span className="size-14 shrink-0 rounded border bg-muted" />
                                )}
                                <span className="min-w-0 flex-1 space-y-1">
                                    <span className="block truncate text-sm font-medium">{locale === 'en' ? group.title_en : group.title_ar}</span>
                                    <span className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                        <span>{t('groups.count', ':count منتجات، المتوفر منها :stock', { count: group.count, stock: group.in_stock })}</span>
                                        {group.shops.map((shop) => (
                                            <Badge key={shop.id} variant={!shop.is_visible ? 'neutral' : shop.shown < 2 ? 'warning' : 'default'}>
                                                {!shop.is_visible
                                                    ? t('groups.shop_off', ':shop: مخفية', { shop: shop.name })
                                                    : shop.shown < 2
                                                      ? t('groups.shop_few', ':shop: لا تظهر، لأن المنتجات الظاهرة أقل من اثنين', { shop: shop.name })
                                                      : t('groups.shop_on', ':shop: تظهر', { shop: shop.name })}
                                            </Badge>
                                        ))}
                                        {group.in_stock === 0 ? <Badge variant="warning">{t('groups.sold_out', 'نفدت كل المنتجات')}</Badge> : null}
                                        {group.default_hidden ? <Badge variant="warning">{t('groups.default_hidden', 'المنتج الأساسي غير معروض')}</Badge> : null}
                                    </span>
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            {pages.last > 1 ? (
                <div className="mt-4 flex items-center justify-center gap-3 text-sm">
                    <Button type="button" variant="outline" size="sm" disabled={pages.current <= 1} onClick={() => go(pages.current - 1)}>
                        {t('groups.previous', 'السابق')}
                    </Button>
                    <span className="tabular-nums" dir="ltr">
                        {pages.current} / {pages.last}
                    </span>
                    <Button type="button" variant="outline" size="sm" disabled={pages.current >= pages.last} onClick={() => go(pages.current + 1)}>
                        {t('groups.next', 'التالي')}
                    </Button>
                </div>
            ) : null}
        </ManageLayout>
    );
}
