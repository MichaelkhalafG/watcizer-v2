import { Link, usePage } from "@inertiajs/react";

import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/input";
import { Name, Num } from "@/components/ui/bidi";
import { DataTable, type Column } from "@/components/table/DataTable";
import { DateRangeFilter } from "@/components/table/DateRangeFilter";
import ManageLayout from "@/layouts/ManageLayout";
import type { SharedProps, TablePayload } from "@/types";
import { useT } from "@/lib/i18n";
import { methodLabel, paymentText, providerLabel } from "@/lib/labels";

/**
 * The order queue (wave 4C).
 *
 * Cross-storefront on purpose: the team works ONE queue and filters it. An order belongs to a
 * storefront through a column, but partitioning the screen by storefront would mean opening two
 * tabs to run one shop day.
 *
 * Every control here is a FILTER on the server's whitelist — nothing is computed in the browser,
 * so the number the list shows and the number a report shows cannot drift.
 */

interface OrderRow {
    id: number;
    order_number: string;
    status: string;
    status_label: string;
    total: string;
    payment_method: string | null;
    /**
     * Who took the money, written by the attempt that succeeded (§3.9.6).
     *
     * NOT "written once": it is a plain column update, so a second successful callback would
     * overwrite it. What stops a second one arriving on an order that has moved on is
     * `CallbackPolicy` — the column is not the guard, and the comment used to claim it was.
     */
    paid_via_provider: string | null;
    paid_via_method: string | null;
    /** Whose payment page was opened (30 Dec 2026): what an unpaid order says. NULL on older orders. */
    started_provider: string | null;
    started_method: string | null;
    /** Placed by a dashboard user through a payment contract in TEST mode. */
    is_test: boolean;
    customer: string;
    phone: string | null;
    storefront: string | null;
    storefront_id: number | null;
    created_at: string | null;
    items: number;
    /** The order's cart add-ons by name (gift wrapping and the like); empty for an order with none. */
    addons: string[];
    /** The last attempt's outcome, so "paid but still pending" is visible from the list. */
    last_attempt: {
        provider: string | null;
        method: string | null;
        success: boolean;
        /** The payment could not be STARTED; `detail` is what the provider answered. */
        start_failed: boolean;
        detail: string | null;
    } | null;
    url: string;
    /** Click & collect: the pickup badge ("Pickup · Arkadia Mall", its state) — null for a delivery. */
    pickup: {
        status: string;
        label: string;
        store_en: string;
        store_ar: string;
        overdue: boolean;
        late: boolean;
    } | null;
}

interface Option {
    value: string;
    label: string;
}

interface Props {
    table: TablePayload<OrderRow>;
    filters: {
        storefronts: Option[];
        statuses: Option[];
        providers: Option[];
        methods: Option[];
        /** Click & collect: the stores (all shops in scope) and where a pickup stands. */
        pickup_stores: Option[];
        pickup_states: Option[];
    };
    abilities: { fulfil: boolean; cancel: boolean; settle: boolean };
    /**
     * Customers who were charged while their order does not show it — open payment findings whose
     * outcome is "success". The queue opens with them (2026-11-05, order 000092).
     */
    money_alerts: MoneyAlerts;
    /** Money that went BACK to a customer while the order stands as it was (30 Dec 2026). */
    refund_alerts: MoneyAlerts;
}

interface MoneyAlerts {
    count: number;
    rows: {
        finding_id: number;
        order_id: number;
        order_number: string;
        kind: string;
        is_test: boolean;
        refused: string | null;
        amount: string | null;
        status: string;
        created_at: string | null;
        url: string;
    }[];
}

/** One short clause per situation — the full sentence and the action are on the order's page. */
function moneyAlertReason(
    t: ReturnType<typeof useT>,
    kind: string,
    refused: string | null,
): string {
    if (kind === "late_payment_with_newer_order") {
        return t(
            "orders.money_alert_newer",
            "أُعيد الطلب بعد دفع متأخر، وللعميل طلب أحدث",
        );
    }
    if (kind === "payment_not_applied") {
        return t(
            "orders.money_alert_not_applied",
            "دفعة ثانية على طلب مدفوع أو مُسترجع",
        );
    }
    if (kind === "second_payment") {
        return t(
            "orders.money_alert_second_payment",
            "العميل دفع مرتين: أرجع الدفعة الزائدة يدويًا",
        );
    }
    if (kind === "amount_mismatch") {
        return t("orders.money_alert_amount", "المبلغ لا يطابق الطلب");
    }
    if (refused === "insufficient_stock") {
        return t(
            "orders.money_alert_no_stock",
            "دُفع بعد الإلغاء والمخزون لم يعد متاحًا",
        );
    }
    if (refused === "cancelled_by_operator") {
        return t(
            "orders.money_alert_operator",
            "دُفع على طلب أُلغي من لوحة التحكم",
        );
    }
    return t("orders.money_alert_terminal", "دُفع على طلب ملغى أو مُغلق");
}

const STATUS_TONE: Record<
    string,
    "default" | "neutral" | "success" | "warning" | "destructive" | "outline"
> = {
    pending: "warning",
    processing: "default",
    shipped: "default",
    // `delivered` is the green one: it is the state the customer cares about. `completed` means
    // CLOSED and is deliberately quiet, so a queue of green rows reads as "arrived", not "filed".
    delivered: "success",
    completed: "neutral",
    cancelled: "destructive",
};

export default function OrdersIndex({
    table,
    filters,
    abilities,
    money_alerts,
    refund_alerts,
}: Props) {
    const t = useT();
    const { locale } = usePage<SharedProps>().props;
    const columns: Array<Column<OrderRow>> = [
        {
            key: "o.order_number",
            header: t("common.order_number", "رقم الطلب"),
            sortable: true,
            cell: (row) => (
                <div className="space-y-0.5">
                    <Link
                        href={row.url}
                        className="font-medium text-brand-strong hover:underline"
                        dir="ltr"
                    >
                        {row.order_number}
                    </Link>
                    {/* Name and phone are laid out by FLEX, not by the bidi algorithm. A bare
                        `{row.customer}` beside a `dir="ltr"` span put the separator at the far
                        left of the cell and glued the phone to the name: `· 01022315422Adam
                        Ayoub`. Flex gives the separator its own box and a real gap, and the two
                        `bdi` wrappers keep each value in its own direction without touching the
                        cell's alignment — a customer name may be Arabic or Latin, so `Name`
                        (dir="auto") decides per value. */}
                    <div className="flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground">
                        <Name>{row.customer}</Name>
                        {row.phone ? (
                            <>
                                <span aria-hidden="true">·</span>
                                <Num>{row.phone}</Num>
                            </>
                        ) : null}
                    </div>
                </div>
            ),
        },
        {
            key: "o.status",
            header: t("common.status", "الحالة"),
            sortable: true,
            cell: (row) => (
                <div className="flex flex-wrap items-center gap-1">
                    <Badge variant={STATUS_TONE[row.status] ?? "neutral"}>
                        {row.status_label}
                    </Badge>
                    {/* Click & collect: which store, and where the pickup stands. */}
                    {row.pickup !== null ? (
                        <Badge
                            variant={
                                row.pickup.overdue
                                    ? "destructive"
                                    : row.pickup.late
                                      ? "warning"
                                      : "outline"
                            }
                            title={row.pickup.label}
                        >
                            {t("pickup.badge", "استلام · :store", {
                                store:
                                    locale === "en"
                                        ? row.pickup.store_en
                                        : row.pickup.store_ar,
                            })}
                            {row.pickup.status === "ready" ||
                            row.pickup.overdue ||
                            row.pickup.late
                                ? ` · ${
                                      row.pickup.overdue
                                          ? t("pickup.state_overdue", "تجاوز موعد الاستلام")
                                          : row.pickup.late
                                            ? t("pickup.state_late", "متأخر التجهيز")
                                            : row.pickup.label
                                  }`
                                : ""}
                        </Badge>
                    ) : null}
                    {row.is_test ? <Badge variant="destructive">{t("orders.test_badge", "TEST")}</Badge> : null}
                    {/* The order's cart add-ons (2026-11-29): one small badge each, so the packer sees "gift
                        wrapping" from the queue without opening the order. */}
                    {row.addons.map((name, index) => (
                        <Badge key={index} variant="warning" title={t("orders.addon_badge_hint", "إضافة مطلوبة مع الطلب")}>
                            {name}
                        </Badge>
                    ))}
                    {/* A paid order still sitting in `pending` is the thing worth seeing early. */}
                    {row.last_attempt && !row.last_attempt.success ? (
                        <Badge
                            variant="warning"
                            title={
                                row.last_attempt.start_failed && row.last_attempt.detail
                                    ? row.last_attempt.detail
                                    : t(
                                          "orders.last_attempt_failed",
                                          "آخر محاولة دفع فشلت",
                                      )
                            }
                        >
                            {row.last_attempt.start_failed
                                ? t("orders.start_failed", "تعذّر بدء الدفع")
                                : t("orders.failed_attempt", "محاولة فاشلة")}
                        </Badge>
                    ) : null}
                </div>
            ),
        },
        {
            key: "payment",
            header: t("common.payment", "الدفع"),
            sortable: false,
            hideOnMobile: true,
            cell: (row) => (
                <div className="space-y-0.5 text-sm">
                    {/* Item 10: words, not tokens. This column is read down a queue of
                        orders, so `paymob · card` repeated forty times taught nobody anything. */}
                    <span className={row.paid_via_provider ? undefined : "text-muted-foreground"}>
                        {paymentText(t, row)}
                    </span>
                </div>
            ),
        },
        {
            key: "o.total_price_for_order",
            header: t("common.total", "الإجمالي"),
            sortable: true,
            cell: (row) => (
                <span className="font-medium" dir="ltr">
                    {row.total}
                </span>
            ),
        },
        {
            key: "items",
            header: t("orders.items", "الأصناف"),
            sortable: false,
            hideOnMobile: true,
            cell: (row) => <span>{row.items}</span>,
        },
        {
            key: "storefront",
            header: t("common.storefront", "المتجر"),
            sortable: false,
            hideOnMobile: true,
            cell: (row) => (
                <span className="text-sm">{row.storefront ?? "—"}</span>
            ),
        },
        {
            key: "o.created_at",
            header: t("common.date", "التاريخ"),
            sortable: true,
            hideOnMobile: true,
            cell: (row) => (
                <span className="text-xs text-muted-foreground" dir="ltr">
                    {row.created_at ?? "—"}
                </span>
            ),
        },
    ];

    return (
        <ManageLayout
            title={t("common.orders", "الطلبات")}
            crumbs={[
                { label: t("common.home", "الرئيسية"), href: "/manage" },
                { label: t("common.orders", "الطلبات") },
            ]}
        >
            {/* Money given back while the order stands: the goods are still to be decided (30 Dec 2026). */}
            {refund_alerts.count > 0 ? (
                <Alert
                    tone="error"
                    className="mb-4"
                    title={t("orders.refund_alert_title", ":count مبلغ رجع إلى عميل وطلبه لم يتغير — قرّر ماذا يحدث للبضاعة", {
                        count: refund_alerts.count,
                    })}
                >
                    <ul className="space-y-1">
                        {refund_alerts.rows.map((row) => (
                            <li key={row.finding_id}>
                                <Link href={row.url} className="font-medium underline underline-offset-2">
                                    <Num>#{row.order_number}</Num>
                                </Link>
                                {row.is_test ? <Badge variant="destructive" className="mx-1">{t("orders.test_badge", "TEST")}</Badge> : null}
                                {row.amount !== null ? <span dir="ltr"> · {row.amount} EGP</span> : null}
                                <span> · {row.status}</span>
                                {row.created_at !== null ? <span dir="ltr" className="opacity-80">{" "}· {row.created_at}</span> : null}
                            </li>
                        ))}
                    </ul>
                </Alert>
            ) : null}

            {/* Money in, order not showing it: above the queue, in the alarm colour, each one a link.
                It stays until someone clears the finding on the order's own page, with a reason. */}
            {money_alerts.count > 0 ? (
                <Alert
                    tone="error"
                    className="mb-4"
                    title={t(
                        "orders.money_alert_title",
                        ":count طلب دُفع ثمنه ولا يظهر ذلك في حالته — يحتاج تصرفًا اليوم",
                        { count: money_alerts.count },
                    )}
                >
                    <p>
                        {t(
                            "orders.money_alert_body",
                            "أبلغ مزوّد الدفع عن دفعة ناجحة، والطلب ملغى أو مُغلق أو بمبلغ مختلف. افتح الطلب: اتصل بالعميل، ثم نفّذ الطلب أو استرجع المبلغ، وصفِّ المطابقة مع السبب.",
                        )}
                    </p>
                    <ul className="mt-2 space-y-1">
                        {money_alerts.rows.map((row) => (
                            <li key={row.finding_id}>
                                <Link
                                    href={row.url}
                                    className="font-medium underline underline-offset-2"
                                >
                                    <Num>#{row.order_number}</Num>
                                </Link>
                                {row.is_test ? <Badge variant="destructive" className="mx-1">{t("orders.test_badge", "TEST")}</Badge> : null}
                                {row.amount !== null ? (
                                    <span dir="ltr"> · {row.amount} EGP</span>
                                ) : null}
                                <span> · {row.status}</span>
                                <span>
                                    {" · "}
                                    {moneyAlertReason(t, row.kind, row.refused)}
                                </span>
                                {row.created_at !== null ? (
                                    <span dir="ltr" className="opacity-80">
                                        {" "}
                                        · {row.created_at}
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                </Alert>
            ) : null}

            <DataTable
                table={table}
                columns={columns}
                rowId={(row) => row.id}
                searchPlaceholder={t(
                    "orders.search_placeholder_full",
                    "رقم الطلب، أو اسم العميل، أو الهاتف، أو البريد…",
                )}
                emptyTitle={t("orders.empty_title", "لا توجد طلبات")}
                emptyDescription={t(
                    "orders.empty_description",
                    "جرِّب تعديل التصفية أو نطاق التاريخ.",
                )}
                rowActions={(row) => (
                    <Button asChild variant="outline" size="sm">
                        <Link href={row.url}>
                            {t("orders.details", "تفاصيل")}
                        </Link>
                    </Button>
                )}
                filters={(setFilter, current) => (
                    <>
                        <Select
                            className="w-full sm:w-48"
                            aria-label={t("common.storefront", "المتجر")}
                            value={current.storefront_id ?? ""}
                            onChange={(event) =>
                                setFilter(
                                    "storefront_id",
                                    event.target.value || null,
                                )
                            }
                        >
                            <option value="">
                                {t("common.all_storefronts", "كل المتاجر")}
                            </option>
                            {filters.storefronts.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>

                        <Select
                            className="w-full sm:w-48"
                            aria-label={t("common.status", "الحالة")}
                            value={current.status ?? ""}
                            onChange={(event) =>
                                setFilter("status", event.target.value || null)
                            }
                        >
                            <option value="">
                                {t("common.all_statuses", "كل الحالات")}
                            </option>
                            {filters.statuses.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>

                        {/* Provider and method: a failed card attempt never reaches
                            `orders.paid_via_provider`, and the server's filter matches attempts
                            too — which is exactly what someone chasing a provider is looking for. */}
                        <Select
                            className="w-full sm:w-48"
                            aria-label={t(
                                "orders.payment_provider",
                                "مزوّد الدفع",
                            )}
                            value={current.provider ?? ""}
                            onChange={(event) =>
                                setFilter(
                                    "provider",
                                    event.target.value || null,
                                )
                            }
                        >
                            <option value="">
                                {t("orders.all_providers", "كل المزوّدين")}
                            </option>
                            {/* Item 10: the server sends these options with the stored token in
                                BOTH fields, so the filter read `paymob` while the column beside it
                                now reads the company name. */}
                            {filters.providers.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {providerLabel(t, option.value)}
                                </option>
                            ))}
                        </Select>

                        <Select
                            className="w-full sm:w-48"
                            aria-label={t(
                                "orders.payment_method",
                                "طريقة الدفع",
                            )}
                            value={current.method ?? ""}
                            onChange={(event) =>
                                setFilter("method", event.target.value || null)
                            }
                        >
                            <option value="">
                                {t("orders.all_methods", "كل الطرق")}
                            </option>
                            {filters.methods.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {methodLabel(t, option.value)}
                                </option>
                            ))}
                        </Select>

                        {/* Click & collect: delivery or pickup, the store, and where the pickup stands. */}
                        <Select
                            className="w-full sm:w-40"
                            aria-label={t("pickup.fulfilment", "الاستلام")}
                            value={current.fulfilment ?? ""}
                            onChange={(event) =>
                                setFilter("fulfilment", event.target.value || null)
                            }
                        >
                            <option value="">
                                {t("pickup.all_fulfilment", "توصيل واستلام")}
                            </option>
                            <option value="delivery">
                                {t("pickup.delivery", "توصيل")}
                            </option>
                            <option value="pickup">
                                {t("pickup.pickup", "استلام من الفرع")}
                            </option>
                        </Select>

                        {filters.pickup_stores.length > 0 ? (
                            <Select
                                className="w-full sm:w-56"
                                aria-label={t("pickup.store", "الفرع")}
                                value={current.pickup_store ?? ""}
                                onChange={(event) =>
                                    setFilter("pickup_store", event.target.value || null)
                                }
                            >
                                <option value="">
                                    {t("pickup.all_stores", "كل الفروع")}
                                </option>
                                {filters.pickup_stores.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                        ) : null}

                        <Select
                            className="w-full sm:w-48"
                            aria-label={t("pickup.state", "حالة الاستلام")}
                            value={current.pickup_state ?? ""}
                            onChange={(event) =>
                                setFilter("pickup_state", event.target.value || null)
                            }
                        >
                            <option value="">
                                {t("pickup.all_states", "كل حالات الاستلام")}
                            </option>
                            {filters.pickup_states.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>

                        {/* An order queue is filtered by "today" and "this week" far more often
                            than by a typed pair of dates, which is why the presets are here
                            (§2.8). */}
                        <DateRangeFilter
                            from={current.from ?? null}
                            to={current.to ?? null}
                            onChange={(from, to) => {
                                setFilter("from", from);
                                setFilter("to", to);
                            }}
                        />
                    </>
                )}
            />

            {/* The settlement export is payment reconciliation, so it is admin-only on the server
                (`can:manage-payments`) and the button only appears for the ability that route
                actually asks for — not for a neighbouring one that happens to be admin-only too. */}
            {abilities.settle ? (
                <div className="pt-4">
                    <Button asChild variant="outline" size="sm">
                        <a href="/manage/orders/export/settlement">
                            {t(
                                "orders.settlement_export",
                                "تصدير تسويات الدفع (CSV)",
                            )}
                        </a>
                    </Button>
                </div>
            ) : null}
        </ManageLayout>
    );
}
