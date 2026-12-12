import { Link, router, usePage } from "@inertiajs/react";
import { RotateCcw, Trash2 } from "lucide-react";
import { useState } from "react";

import { ConfirmAction } from "@/components/manage/ConfirmAction";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Ltr, Num } from "@/components/ui/bidi";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import ManageLayout from "@/layouts/ManageLayout";
import { useLocale, useT } from "@/lib/i18n";
import { titleOrCode } from "@/lib/title";

interface TrashRow {
    id: number;
    wa_code: string | null;
    sku: string | null;
    brand: string | null;
    title: Record<string, string>;
    deleted_at: string | null;
    deleted_by: string | null;
    in_orders: boolean;
    held_by: string[];
}

interface Props {
    storefront: { id: number; code: string; name: string };
    rows: TrashRow[];
    q: string;
    pagination: { current: number; last: number; total: number };
}

/**
 * /manage/storefronts/{id}/products/trash — THE TRASH (Michael, 12 Dec 2026). Administrators only (the route answers
 * 403 to every other role, and nobody else is shown the link).
 *
 * Every deleted product, newest delete first. A restore brings it back to both shops exactly as it was. A permanent
 * delete is offered only for a product nothing points at - never one that has been in an order - and the row says
 * what holds the others, so the button is never a click that is then refused.
 */
export default function ProductsTrash({ storefront, rows, q, pagination }: Props) {
    const t = useT();
    const locale = useLocale();
    const [search, setSearch] = useState(q);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const base = `/manage/storefronts/${storefront.id}/products`;
    const go = (page: number, query = search) =>
        router.get(`${base}/trash`, { ...(query ? { q: query } : {}), ...(page > 1 ? { page } : {}) }, { preserveState: true });

    return (
        <ManageLayout
            title={t("products.trash_title", "سلة المحذوفات")}
            crumbs={[
                { label: t("common.home", "الرئيسية"), href: "/manage" },
                { label: t("products.title", "المنتجات"), href: base },
                { label: t("products.trash_title", "سلة المحذوفات") },
            ]}
        >
            <div className="space-y-4">
                <p className="text-sm text-muted-foreground">
                    {t(
                        "products.trash_intro",
                        "المنتجات المحذوفة لا تظهر في أي متجر، وصفحاتها تجيب 410. «إرجاع» يعيد المنتج كما كان. «حذف نهائي» متاح فقط لمنتج لم يدخل أي طلب ولا يرتبط بشيء آخر.",
                    )}
                </p>
                {errors.purge ? <Alert tone="error">{errors.purge}</Alert> : null}
                <form
                    className="flex flex-wrap items-center gap-2"
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        go(1);
                    }}
                >
                    <Input
                        aria-label={t("products.trash_search", "ابحث بالاسم أو الكود")}
                        placeholder={t("products.trash_search", "ابحث بالاسم أو الكود")}
                        className="h-11 w-72 max-w-full"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                    />
                    <Button type="submit" variant="outline" className="h-11">
                        {t("common.search", "ابحث")}
                    </Button>
                    <span className="text-sm text-muted-foreground">
                        {t("products.trash_count", ":count منتجًا في السلة", { count: pagination.total })}
                    </span>
                </form>

                {rows.length === 0 ? (
                    <p className="rounded-md border p-6 text-center text-sm text-muted-foreground">
                        {t("products.trash_empty", "سلة المحذوفات فارغة.")}
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-md border">
                        <Table className="w-full text-sm">
                            <caption className="sr-only">{t("products.trash_title", "سلة المحذوفات")}</caption>
                            <TableHeader className="bg-muted/50">
                                <TableRow>
                                    <TableHead scope="col">{t("products.trash_product", "المنتج")}</TableHead>
                                    <TableHead scope="col">{t("products.trash_deleted", "حُذف")}</TableHead>
                                    <TableHead scope="col">{t("products.trash_state", "الحذف النهائي")}</TableHead>
                                    <TableHead scope="col" align="end">
                                        <span className="sr-only">{t("common.actions", "إجراءات")}</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((row) => {
                                    const name = titleOrCode(row.title, locale, row.wa_code ?? `#${row.id}`);
                                    const purgeable = row.held_by.length === 0;
                                    return (
                                        <TableRow key={row.id} className="align-top">
                                            <TableCell className="align-top">
                                                <div className="font-medium">{name}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    <Num>#{row.id}</Num>
                                                    {row.wa_code ? <> · <Ltr>{row.wa_code}</Ltr></> : null}
                                                    {row.brand ? <> · {row.brand}</> : null}
                                                </div>
                                            </TableCell>
                                            <TableCell className="align-top text-xs">
                                                <div><Ltr>{row.deleted_at ?? "—"}</Ltr></div>
                                                {row.deleted_by ? <div className="text-muted-foreground">{row.deleted_by}</div> : null}
                                            </TableCell>
                                            <TableCell className="align-top text-xs">
                                                {row.in_orders ? (
                                                    <Badge variant="warning">{t("products.trash_in_orders", "في طلبات — يبقى في السلة")}</Badge>
                                                ) : purgeable ? (
                                                    <Badge variant="neutral">{t("products.trash_purgeable", "يمكن حذفه نهائيًا")}</Badge>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        {t("products.trash_held", "مرتبط بـ :what", {
                                                            what: row.held_by.join(t("common.list_separator", "، ")),
                                                        })}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell className="align-top">
                                                <div className="flex flex-wrap justify-end gap-2">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        className="min-h-11 gap-1.5"
                                                        aria-label={t("products.trash_restore_row", "إرجاع :name", { name })}
                                                        onClick={() => router.post(`${base}/${row.id}/restore`, {}, { preserveScroll: true })}
                                                    >
                                                        <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                                        {t("products.trash_restore", "إرجاع")}
                                                    </Button>
                                                    {purgeable ? (
                                                        <ConfirmAction
                                                            title={t("products.purge_title", "حذف :name نهائيًا", { name })}
                                                            confirmLabel={t("products.purge_confirm", "احذف نهائيًا")}
                                                            consequence={
                                                                <p>
                                                                    {t(
                                                                        "products.purge_consequence",
                                                                        "يُحذف المنتج وصوره ونصوصه ومتغيراته من قاعدة البيانات ولا يمكن إرجاعه. لم يدخل أي طلب.",
                                                                    )}
                                                                </p>
                                                            }
                                                            onConfirm={() => router.delete(`${base}/${row.id}/purge`, { preserveScroll: true })}
                                                            trigger={
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    className="min-h-11 gap-1.5 text-destructive"
                                                                    aria-label={t("products.purge_row", "حذف :name نهائيًا", { name })}
                                                                >
                                                                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                                                                    {t("products.purge_action", "حذف نهائي")}
                                                                </Button>
                                                            }
                                                        />
                                                    ) : null}
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {pagination.last > 1 ? (
                    <nav className="flex items-center justify-between gap-2" aria-label={t("products.trash_pages", "الصفحات")}>
                        <Button type="button" variant="outline" disabled={pagination.current <= 1} onClick={() => go(pagination.current - 1)}>
                            {t("products.trash_previous", "السابق")}
                        </Button>
                        <span className="text-sm text-muted-foreground">
                            {t("products.trash_page_of", "صفحة :page من :last", { page: pagination.current, last: pagination.last })}
                        </span>
                        <Button type="button" variant="outline" disabled={pagination.current >= pagination.last} onClick={() => go(pagination.current + 1)}>
                            {t("common.next", "التالي")}
                        </Button>
                    </nav>
                ) : null}
                <p>
                    <Link href={base} className="text-sm underline">
                        {t("products.trash_back", "العودة إلى المنتجات")}
                    </Link>
                </p>
            </div>
        </ManageLayout>
    );
}
