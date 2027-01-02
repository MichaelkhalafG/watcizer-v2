import { router, usePage } from "@inertiajs/react";
import { type ReactNode, useState } from "react";

import { ConfirmAction } from "@/components/manage/ConfirmAction";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/components/ui/table";
import ManageLayout from "@/layouts/ManageLayout";
import type { SharedProps } from "@/types";
import { Ltr, Name, Num } from "@/components/ui/bidi";
import { useLocale, useT } from "@/lib/i18n";
import { methodLabel, paymentText, providerLabel } from "@/lib/labels";
import { ColourChip, type StoredColour } from "@/components/manage/ColourChip";
import { PickupPanel, type PickupInfo } from "@/components/manage/PickupPanel";
import {
    ProductPeekDialog,
    type Peek,
    type PeekLine,
} from "@/components/manage/ProductPeekDialog";

/**
 * One order (wave 4C).
 *
 * ── The screen is a LEDGER, not a form ───────────────────────────────────────────────────────
 *
 * Almost everything here is read-only, and that is the design. An order's lines, prices and
 * address are what the customer agreed to; editing them afterwards would make the order disagree
 * with the money taken for it. Exactly two controls write: advance the status, and cancel. Both go
 * through the domain (`OrderFulfilment`), and cancel returns stock through `InventoryService` —
 * never a column write (D-21).
 *
 * ── Why the movements table is on this page ──────────────────────────────────────────────────
 *
 * "Did the cancellation give the stock back?" has to be answerable by a person standing at a
 * counter, not only by a test. So the ledger rows this order caused are rendered with their reason
 * and the resulting quantity: a cancelled order shows the `order` reservation AND the
 * `order_cancel` release, and the pair is the proof.
 */

/** What `useT()` hands back — the label maps below are built from it, not from literals. */
type Translate = ReturnType<typeof useT>;

/**
 * The colours ONE line carries, labelled (item 12).
 *
 * `order_items` has two slots and they are a watch's vocabulary: the dial and the band. A legacy
 * line may carry one, both, or neither, and an order placed against a VARIANT carries neither
 * because the variant names the colour itself.
 *
 * It exists as a function rather than inline JSX because two places render the same list — the
 * table cell and the product panel — and two copies would drift the moment a third slot appears.
 */
function lineColours(
    item: Item,
    t: Translate,
): Array<{ label: string; colours: StoredColour[] }> {
    // Each slot is the product's FINISH: one colour, or several for a two-tone finish (2026-09-27).
    const out: Array<{ label: string; colours: StoredColour[] }> = [];

    if (item.color_dial !== null && item.color_dial.length > 0) {
        out.push({
            label: t("orders.colour_dial", "لون القرص"),
            colours: item.color_dial,
        });
    }
    if (item.color_band !== null && item.color_band.length > 0) {
        out.push({
            label: t("orders.colour_band", "لون السوار"),
            colours: item.color_band,
        });
    }

    return out;
}

interface Item {
    id: number;
    product_id: number | null;
    wa_code: string | null;
    title: string | null;
    variant_id: number | null;
    variant: string | null;
    variant_sku: string | null;
    offer_id: number | null;
    quantity: number;
    piece_price: string;
    total_price: string;
    bucket: string | null;
    /*
     * A stored colour is `{hex, name}` since item 12, not a bare hex string. The hex is what the
     * legacy cart wrote and what draws the swatch; the name is what `catalog_colors` calls it, and
     * is null for a hex the catalogue has never seen.
     */
    /** The line's finish: one colour, or several for a two-tone finish. */
    color_band: StoredColour[] | null;
    color_dial: StoredColour[] | null;
    /** A free item; `gift_for` names the watch the gift offer gave it with. */
    is_gift: boolean;
    gift_for: string | null;
    /** "2 / 3": which of the line's watches it is for, when there are several. */
    gift_unit: string | null;
    gift_returned_at: string | null;
    gift_returnable: boolean;
}

interface Attempt {
    id: number;
    provider: string | null;
    method: string | null;
    transaction_id: string | null;
    provider_order_id: string | null;
    amount: string | null;
    success: boolean;
    /** The payment could not be STARTED; `detail` is what the provider answered. */
    start_failed: boolean;
    detail: string | null;
    over_total: string | null;
    /** Money that came in beside the payment that pays this order: to be refunded by hand. */
    extra: boolean;
    integration_id: string | null;
    created_at: string | null;
}

interface Movement {
    id: number;
    product_id: number | null;
    wa_code: string | null;
    variant: string | null;
    bucket: string;
    delta: number;
    after: number;
    reason: string;
    actor: string | null;
    note: string | null;
    created_at: string | null;
}

interface Finding {
    id: number;
    kind: string;
    outcome: string | null;
    /** Why the order could not be brought back when money arrived after its cancellation, or null. */
    refused: string | null;
    /** The provider's transaction id, to find the payment in its portal. */
    transaction: string | null;
    /** The same shopper's later live orders, when a late payment brought this one back. */
    newer_orders: string[];
    /** The order's status WHEN the callback arrived — compare it with the current one. */
    order_status: string | null;
    amount: string | null;
    created_at: string | null;
    resolved_at: string | null;
    resolved_by: string | null;
    note: string | null;
}

/**
 * One order e-mail: what it was, who it was for, and whether it got as far as the relay
 * (prerequisite (a)). `status` is the outbox row's own — sent | pending | sending | failed |
 * skipped — so a message still waiting for a retry and a message nobody will ever receive do not
 * look the same on this screen.
 */
interface Notification {
    id: number;
    event: string;
    kind: string;
    kind_label: string;
    recipient: string | null;
    status: string;
    attempts: number;
    created_at: string | null;
    processed_at: string | null;
    available_at: string | null;
    /*
     * The failure's CLASSIFICATION and the sentence for it. `last_error` deliberately does not
     * reach the client at all (🟠-2): even masked it is a developer's artefact, and it used to
     * carry the SMTP username and the relay endpoint.
     */
    error_kind: "auth" | "connect" | "refused" | "unknown" | null;
    error_label: string | null;
}

interface Props {
    order: {
        id: number;
        order_number: string;
        status: string;
        status_label: string;
        total: string;
        payment_method: string | null;
        paid_via_provider: string | null;
        paid_via_method: string | null;
        /** Whose payment page was opened (30 Dec 2026); NULL on older orders. */
        started_provider: string | null;
        started_method: string | null;
        /** Placed by a dashboard user through a payment contract in TEST mode. */
        is_test: boolean;
        note: string | null;
        customer: {
            name: string | null;
            email: string | null;
            phone: string | null;
            user_id: number | null;
        };
        storefront: string | null;
        storefront_id: number | null;
        created_at: string | null;
        updated_at: string | null;
    };
    /**
     * What the total is made of (D-22). Every figure is DERIVED — `orders` has one money column
     * and no subtotal, shipping or discount — so `unexplained` is a real field and not a rounding
     * artefact: it is whatever the lines and today's delivery price do not account for.
     */
    totals: {
        items: string;
        shipping: string | null;
        total: string;
        unexplained: string;
        shipping_is_current: boolean;
        /** A MONEY promotion's amount (OrderTotals); free shipping is shown on the shipping line instead. */
        promotion: string;
        free_shipping: boolean;
        /** The order's cart add-ons as charged (gift wrapping and the like): each its own line, inside the total. */
        addons: { name_ar: string; name_en: string; price: string }[];
        addons_total: string;
    };
    items: Item[];
    /** The product behind each line, keyed by product id — see `App\Domain\Orders\ProductPeek`. */
    products: Record<string, Peek>;
    address: {
        id: number;
        line: string | null;
        phone: string | null;
        phone_alt: string | null;
        city: string | null;
    } | null;
    attempts: Attempt[];
    movements: Movement[];
    /** Units that came back to a retired old option (2 Jan 2027): on no shelf, the team adds them by hand. */
    came_back: Array<{ units: number; name: string; product_id: number; wa_code: string }>;
    /**
     * What a money reward took off this order, and which rule took it — NULL for nearly every
     * order. Without it a total lower than the lines has nothing explaining it (M1r).
     */
    discount: {
        rule_id: number;
        rule_name: string | null;
        amount: string;
        free_shipping: boolean;
    } | null;
    /** Every order e-mail this order caused, newest first. */
    notifications: Notification[];
    /** What the domain says may happen next — never computed here (see OrderFulfilment). */
    options: { advance: string[]; may_cancel: boolean };
    /** A pickup order's store, code, clock and steps (click & collect) — null for a delivery. */
    pickup: PickupInfo | null;
    /** Payment callbacks that need a human decision (🔴-1). Open ones first. */
    findings: Finding[];
    abilities: {
        fulfil: boolean;
        cancel: boolean;
        settle: boolean;
        resolve_findings: boolean;
        /** May this operator open the product screen? Decides whether the peek panel links. */
        catalog: boolean;
    };
}

/**
 * The tone of a notification row. `failed` is destructive because a failed notification is a real
 * person who was not told something; `skipped` is merely neutral because there was nobody to tell
 * (a guest order with no e-mail address), which is information, not a fault.
 */
const MAIL_TONE: Record<
    string,
    "default" | "neutral" | "success" | "warning" | "destructive" | "outline"
> = {
    sent: "success",
    pending: "warning",
    sending: "warning",
    failed: "destructive",
    skipped: "neutral",
};

const mailStatusLabels = (t: Translate): Record<string, string> => ({
    sent: t("orders.mail_sent", "تم الإرسال"),
    pending: t("orders.mail_pending", "في الانتظار"),
    sending: t("orders.mail_sending", "جاري الإرسال"),
    failed: t("orders.mail_failed", "فشل"),
    skipped: t("orders.mail_skipped", "لا يوجد مستلم"),
});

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

/** Mirrors `OrderFulfilment::label()` — the server is the source, this is the button text. */
const statusLabels = (t: Translate): Record<string, string> => ({
    pending: t("common.status_pending", "قيد الانتظار"),
    processing: t("common.status_processing", "قيد التنفيذ"),
    shipped: t("common.status_shipped", "تم الشحن"),
    delivered: t("common.status_delivered", "تم التوصيل"),
    completed: t("common.status_completed", "مغلق"),
    cancelled: t("common.status_cancelled", "ملغى"),
});

/** The ledger reasons in Arabic — the same vocabulary the inventory screens use, translated once. */
const reasonLabels = (t: Translate): Record<string, string> => ({
    order: t("common.reason_order", "حجز لطلب"),
    order_cancel: t("common.reason_order_cancel", "إرجاع بعد إلغاء"),
    payment_failed: t("common.reason_payment_failed", "إرجاع بعد فشل دفع"),
    gift_return: t("common.reason_gift_return", "هدية رجعت مع ساعتها"),
    restock: t("common.reason_restock", "توريد"),
    manual: t("common.reason_manual", "تعديل يدوي"),
    import: t("common.reason_import", "استيراد"),
    adjustment: t("orders.reason_adjustment", "تسوية"),
    erp_sync: t("common.reason_erp_sync", "مزامنة ERP"),
    transform: t("common.reason_transform", "بناء أولي"),
    promotion_reward: t("common.reason_promotion_reward", "هدية عرض ترويجي"),
    order_reinstate: t(
        "common.reason_order_reinstate",
        "إعادة حجز بعد دفع متأخر",
    ),
    reinstate_cancel: t(
        "common.reason_reinstate_cancel",
        "إرجاع طلب أُعيد بعد دفع متأخر",
    ),
});

const bucketLabels = (t: Translate): Record<string, string> => ({
    express: t("common.stock_express", "إكسبريس"),
    market: t("common.stock_market", "ماركت"),
});

/**
 * What each finding kind means, in the words an operator needs to act.
 *
 * Every one of them is "the money and the order disagree, and the system deliberately did NOT
 * guess": the attempt is recorded, the order was left alone, and nothing re-reserved stock.
 */
const findingLabels = (
    t: Translate,
): Record<string, { title: string; what: string }> => ({
    callback_on_terminal_order: {
        title: t(
            "orders.finding_terminal_title",
            "رد دفع على طلب مُغلق أو ملغى",
        ),
        what: t(
            "orders.finding_terminal_what",
            "وصل رد من المزوّد بعد أن انتهى الطلب أو أُلغي. لم تُغيَّر حالة الطلب ولم يُحجز مخزون من جديد — قرِّر أنت: هل يُعاد المبلغ، أم يُنشأ طلب جديد؟",
        ),
    },
    decline_after_payment: {
        title: t("orders.finding_decline_title", "محاولة فاشلة بعد دفعة ناجحة"),
        what: t(
            "orders.finding_decline_what",
            "فشلت محاولة لاحقة على طلب مدفوع بالفعل. الطلب لم يُلغَ ومخزونه لم يُحرَّر — تحقّق في لوحة المزوّد أيّ العمليتين هي الحقيقية.",
        ),
    },
    refund_or_void: {
        title: t("orders.finding_refund_title", "استرجاع أو إلغاء عملية"),
        what: t(
            "orders.finding_refund_what",
            "رجع المبلغ للعميل. عكس البيع ليس تغيير حالة: هو قرار عن البضاعة والمخزون معًا، ولهذا لم يفعله النظام وحده.",
        ),
    },
    late_payment_with_newer_order: {
        title: t(
            "orders.finding_newer_title",
            "دفع متأخر أعاد الطلب — وللعميل طلب أحدث",
        ),
        what: t(
            "orders.finding_newer_what",
            "نجح الدفع بعد إلغاء هذا الطلب، فأُعيد حجز مخزونه وأصبح مدفوعًا. العميل نفسه لديه طلب أحدث ما زال قائمًا: تأكد أنه لن يستلم أو يدفع ثمن المنتجات نفسها مرتين، ثم ألغِ أحدهما إن لزم.",
        ),
    },
    payment_not_applied: {
        title: t(
            "orders.finding_not_applied_title",
            "دفعة ناجحة لم تُحسب على الطلب",
        ),
        what: t(
            "orders.finding_not_applied_what",
            "وصلت دفعة ناجحة كانت معلّقة، لكن الطلب مدفوع بعملية أخرى أو سبق أن رجع مبلغه للعميل. لم يتغير الطلب ولا مخزونه — راجع العمليتين في لوحة المزوّد، وأرجع المبلغ إن دُفع مرتين.",
        ),
    },
    second_payment: {
        title: t("orders.finding_second_title", "العميل دفع مرتين"),
        what: t(
            "orders.finding_second_what",
            "نجحت دفعتان منفصلتان لهذا الطلب. الطلب مدفوع مرة واحدة ولم يتغير هو ولا مخزونه — أرجع الدفعة الزائدة يدويًا من لوحة المزوّد. رقمها هنا، وهي معلَّمة في «محاولات الدفع».",
        ),
    },
    amount_mismatch: {
        title: t("orders.finding_amount_title", "المبلغ لا يطابق الطلب"),
        what: t(
            "orders.finding_amount_what",
            "المزوّد ذكر مبلغًا مختلفًا عن إجمالي الطلب. لم يُعتبر الطلب مدفوعًا — طابِق المبلغ في لوحة المزوّد قبل أي إجراء.",
        ),
    },
});

/**
 * A finding whose outcome is `success` on a cancelled order: the customer was CHARGED and the order
 * could not be brought back. The sentence depends on WHY — the person reading it has to refund,
 * source the item or call, and "a callback arrived" tells them none of that (2026-11-05).
 */
const chargedText = (
    t: Translate,
    refused: string | null,
): { title: string; what: string } | null => {
    if (refused === "insufficient_stock") {
        return {
            title: t(
                "orders.finding_charged_no_stock_title",
                "العميل دُفع منه المبلغ — والمخزون لم يعد متاحًا",
            ),
            what: t(
                "orders.finding_charged_no_stock_what",
                "نجح الدفع بعد إلغاء الطلب، وبيعت القطعة أو نفدت في الأثناء، لذلك لم يُعَد الطلب ولم يُحجز شيء. وفِّر القطعة ونفِّذ الطلب، أو استرجع المبلغ للعميل — واتصل به اليوم.",
            ),
        };
    }
    if (refused === "no_longer_sellable") {
        return {
            title: t(
                "orders.finding_charged_withdrawn_title",
                "العميل دُفع منه المبلغ — وأحد المنتجات أُوقف بيعه",
            ),
            what: t(
                "orders.finding_charged_withdrawn_what",
                "نجح الدفع بعد إلغاء الطلب، وأحد منتجاته أُوقف بيعه منذ ذلك الحين، لذلك لم يُعَد الطلب. اتفق مع العميل ثم استرجع المبلغ أو نفِّذ الطلب يدويًا.",
            ),
        };
    }
    if (refused === "cancelled_by_operator") {
        return {
            title: t(
                "orders.finding_charged_operator_title",
                "العميل دُفع منه المبلغ — والطلب أُلغي من لوحة التحكم",
            ),
            what: t(
                "orders.finding_charged_operator_what",
                "نجح الدفع على طلب ألغاه أحد أفراد الفريق. لم يتغير شيء. استرجع المبلغ للعميل، أو أعد الطلب إن كان الإلغاء خطأ.",
            ),
        };
    }
    if (refused !== null) {
        return {
            title: t(
                "orders.finding_charged_title",
                "العميل دُفع منه المبلغ — والطلب ملغى",
            ),
            what: t(
                "orders.finding_charged_what",
                "نجح الدفع بعد إلغاء الطلب ولم يمكن إعادته تلقائيًا. راجع العملية في لوحة مزوّد الدفع، ثم نفِّذ الطلب أو استرجع المبلغ.",
            ),
        };
    }
    return null;
};

const outcomeLabels = (t: Translate): Record<string, string> => ({
    success: t("orders.outcome_success", "نجحت"),
    failed: t("orders.outcome_failed", "فشلت"),
    refunded: t("orders.outcome_refunded", "استرجاع"),
    voided: t("orders.outcome_voided", "إلغاء عملية"),
    pending: t("orders.outcome_pending", "معلّقة"),
});

function Line({
    label,
    hint,
    children,
}: {
    label: string;
    /** Why this figure is what it is — a derived total owes the reader that (D-22). */
    hint?: string;
    children: ReactNode;
}) {
    return (
        <div className="flex items-start justify-between gap-4 py-1.5 text-sm">
            <span className="shrink-0 text-muted-foreground" title={hint}>
                {label}
            </span>
            <span className="text-end font-medium">{children}</span>
        </div>
    );
}

export default function OrderShow({
    order,
    totals,
    items,
    products,
    discount,
    address,
    attempts,
    movements,
    came_back,
    notifications,
    options,
    pickup,
    findings,
    abilities,
}: Props) {
    const t = useT();
    const locale = useLocale();
    const { errors } = usePage<SharedProps>().props;
    const [note, setNote] = useState("");
    const [busy, setBusy] = useState(false);
    const [resolving, setResolving] = useState<number | null>(null);
    const [resolveNote, setResolveNote] = useState("");
    /** The line whose product panel is open, or null. Keyed on the LINE, not the product: two
        lines can carry the same product in different colours, and the panel shows the line. */
    const [peeking, setPeeking] = useState<Item | null>(null);

    const MAIL_STATUS_LABEL = mailStatusLabels(t);
    const STATUS_LABEL = statusLabels(t);
    const REASON_LABEL = reasonLabels(t);
    const BUCKET_LABEL = bucketLabels(t);
    const FINDING_LABEL = findingLabels(t);
    const OUTCOME_LABEL = outcomeLabels(t);

    const openFindings = findings.filter(
        (finding) => finding.resolved_at === null,
    );
    const clearedFindings = findings.filter(
        (finding) => finding.resolved_at !== null,
    );

    const advance = (status: string) => {
        setBusy(true);
        router.put(
            `/manage/orders/${order.id}/status`,
            { status },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    const cancel = () => {
        setBusy(true);
        router.post(
            `/manage/orders/${order.id}/cancel`,
            { note },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    // What cancelling will actually do to stock, counted from the rows already on the page: a
    // reservation that has not been released yet. This is the sentence ConfirmAction wants — a
    // consequence with a number in it, not "are you sure?". The server decides regardless; this
    // only tells the truth about what it is about to decide.
    const reserved = movements.filter(
        (movement) => movement.reason === "order",
    );
    const released = movements.filter(
        (movement) =>
            movement.reason === "order_cancel" ||
            movement.reason === "payment_failed",
    );
    const willRestore = released.length === 0 && reserved.length > 0;

    return (
        <ManageLayout
            title={t("orders.show_title", "طلب :number", {
                number: order.order_number,
            })}
            crumbs={[
                { label: t("common.home", "الرئيسية"), href: "/manage" },
                {
                    label: t("common.orders", "الطلبات"),
                    href: "/manage/orders",
                },
                { label: order.order_number },
            ]}
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    {/* The status buttons come from the domain's transition map, so a status with
                        nowhere to go renders no button at all — and exactly ONE button shows at a
                        time, because the flow is one step per move: processing → shipped →
                        delivered → completed (`completed` = closed). */}
                    {abilities.fulfil
                        ? options.advance.map((next) => (
                              /* ── Advancing an order asks first (J-7, 2026-09-19) ─────────

                                 Marking an order shipped e-mails the customer and cannot be
                                 undone through this interface — while HIDING a product, which is
                                 reversible and silent, got a full confirmation dialog naming the
                                 open carts. The two were the wrong way round.

                                 What the dialog says is what this project's confirmations are
                                 for: not "are you sure?", which asks somebody to re-affirm an
                                 intention they already had, but the consequence they had not
                                 thought of — that a message goes out, to this address, now. The
                                 address is named because "an e-mail will be sent" is a fact the
                                 operator cannot check, and `adam@…` is one they can. */
                              <ConfirmAction
                                  key={next}
                                  tone="default"
                                  title={t(
                                      "orders.advance_title",
                                      "تغيير حالة الطلب :number إلى «:status»",
                                      {
                                          number: order.order_number,
                                          status: STATUS_LABEL[next] ?? next,
                                      },
                                  )}
                                  confirmLabel={t(
                                      "orders.advance_confirm",
                                      "غيّر الحالة وأبلغ العميل",
                                  )}
                                  consequence={
                                      <div className="space-y-2">
                                          <p>
                                              {order.customer.email === null
                                                  ? t(
                                                        "orders.advance_mail_none",
                                                        "لا يوجد بريد إلكتروني مسجَّل لهذا الطلب، فلن تُرسَل رسالة — ستتغيّر الحالة فقط.",
                                                    )
                                                  : t(
                                                        "orders.advance_mail",
                                                        "ستُرسَل رسالة إلى :email تخبر العميل بأن حالة طلبه أصبحت «:status». الرسالة تُرسل فورًا ولا يمكن سحبها.",
                                                        {
                                                            email: order.customer
                                                                .email,
                                                            status:
                                                                STATUS_LABEL[
                                                                    next
                                                                ] ?? next,
                                                        },
                                                    )}
                                          </p>
                                          <p>
                                              {t(
                                                  "orders.advance_one_way",
                                                  "حالات الطلب تتقدّم في اتجاه واحد: لا توجد شاشة تُرجع الحالة خطوة إلى الوراء.",
                                              )}
                                          </p>
                                      </div>
                                  }
                                  onConfirm={() => advance(next)}
                                  disabled={busy}
                                  trigger={
                                      <Button size="sm" disabled={busy}>
                                          {STATUS_LABEL[next] ?? next}
                                      </Button>
                                  }
                              />
                          ))
                        : null}

                    {abilities.cancel && options.may_cancel ? (
                        <ConfirmAction
                            title={t("orders.cancel_order", "إلغاء الطلب")}
                            confirmLabel={t(
                                "orders.cancel_confirm",
                                "ألغِ الطلب وأرجع المخزون",
                            )}
                            consequence={
                                <div className="space-y-2">
                                    <p>
                                        {t(
                                            "orders.cancel_consequence",
                                            "سيصبح الطلب :number ملغى، ولا يمكن التراجع عن ذلك.",
                                            { number: order.order_number },
                                        )}
                                    </p>
                                    {willRestore ? (
                                        <p>
                                            {t(
                                                "orders.cancel_restores",
                                                "سيُرجَع المخزون المحجوز: :count حركة في سجل المخزون، عبر خدمة المخزون وليس بتعديل مباشر للأرصدة.",
                                                { count: reserved.length },
                                            )}
                                        </p>
                                    ) : (
                                        <p>
                                            {t(
                                                "orders.cancel_already_restored",
                                                "المخزون كان قد أُرجع سابقًا (:count حركة إرجاع مسجّلة)، فلن تُسجَّل حركة جديدة — الإرجاع يحدث مرة واحدة فقط.",
                                                { count: released.length },
                                            )}
                                        </p>
                                    )}
                                    <div className="pt-1">
                                        <label
                                            className="mb-1 block text-xs text-muted-foreground"
                                            htmlFor="cancel-note"
                                        >
                                            {t(
                                                "orders.cancel_note_label",
                                                "سبب الإلغاء (يُكتب في السجل)",
                                            )}
                                        </label>
                                        <Input
                                            id="cancel-note"
                                            value={note}
                                            maxLength={255}
                                            onChange={(event) =>
                                                setNote(event.target.value)
                                            }
                                            placeholder={t(
                                                "orders.cancel_note_placeholder",
                                                "مثال: العميل ألغى بالهاتف",
                                            )}
                                        />
                                    </div>
                                </div>
                            }
                            trigger={
                                <Button
                                    variant="destructive"
                                    size="sm"
                                    disabled={busy}
                                >
                                    {t("orders.cancel_order", "إلغاء الطلب")}
                                </Button>
                            }
                            onConfirm={cancel}
                        />
                    ) : null}
                </div>
            }
        >
            <div className="space-y-6">
                {errors.status ? (
                    <Alert tone="error">{errors.status}</Alert>
                ) : null}
                {errors.cancel ? (
                    <Alert tone="error">{errors.cancel}</Alert>
                ) : null}

                {/* THE ORDER'S CART ADD-ONS, FIRST AND LOUD (2026-11-29). The team does not print a slip: whoever
                    packs this order reads this page, so what must go in the box beside the products (gift
                    wrapping, and whatever the team adds later) is the first thing on it, not a line in the
                    totals alone. Absent on an order with none. */}
                {totals.addons.length > 0 ? (
                    <div
                        className="rounded-lg border-2 border-amber-500 bg-amber-50 p-4 text-amber-950"
                        role="note"
                        data-testid="order-addons"
                    >
                        <p className="text-xs font-semibold uppercase tracking-wide">
                            {t("orders.addons_heading", "إضافات مطلوبة مع هذا الطلب")}
                        </p>
                        <ul className="mt-2 flex flex-wrap gap-x-6 gap-y-1">
                            {totals.addons.map((addon, index) => (
                                <li key={index} className="text-lg font-bold">
                                    {locale === "en" ? addon.name_en : addon.name_ar}
                                    <span className="ms-2 text-sm font-normal">
                                        <Num>+{addon.price}</Num>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {pickup !== null ? (
                    <PickupPanel
                        orderId={order.id}
                        orderNumber={order.order_number}
                        email={order.customer.email}
                        pickup={pickup}
                        canFulfil={abilities.fulfil}
                    />
                ) : null}

                {/* `orders.storefront_id` is new this wave and NULL on every order that predates it.
                    Saying so on the screen is cheaper than someone concluding the data is broken. */}
                {order.storefront_id === null ? (
                    <Alert
                        tone="info"
                        title={t(
                            "orders.no_storefront_title",
                            "هذا الطلب بلا متجر محدد",
                        )}
                    >
                        {t(
                            "orders.no_storefront_body",
                            "عمود المتجر أُضيف في هذه الموجة، فالطلبات الأقدم منه لا تحمله. تُعامل هذه الطلبات على أنها تابعة للمتجر الأساسي (Watchizer).",
                        )}
                    </Alert>
                ) : null}

                {order.is_test ? (
                    <Alert tone="warning" title={t("orders.test_title", "TEST — طلب تجريبي")}>
                        {t(
                            "orders.test_body",
                            "وُضع عبر عقد دفع في وضع الاختبار. لا يدخل في الأرقام ولا الملفات، ورسائله تصل إلى من وضعه فقط. لا يُشحن: ألغِه عند الانتهاء ليعود مخزونه، أو يُلغى تلقائيًا بعد ساعتين (أربع إن لم يُدفع).",
                        )}
                    </Alert>
                ) : null}

                {/* Payment findings, ABOVE everything else on the page: each one means money and
                    this order disagree, and the system deliberately did not guess (review item 1). */}
                {openFindings.length > 0 ? (
                    <Alert
                        tone="error"
                        title={
                            openFindings.some(
                                (finding) => finding.outcome === "success",
                            )
                                ? t(
                                      "orders.findings_charged_title",
                                      "العميل دُفع منه المبلغ وحالة الطلب لا تُظهر ذلك — :count مطابقة تحتاج قرارًا اليوم",
                                      { count: openFindings.length },
                                  )
                                : t(
                                      "orders.findings_open_title",
                                      ":count مطابقة دفع تحتاج قرارًا",
                                      { count: openFindings.length },
                                  )
                        }
                    >
                        <div className="space-y-4">
                            {openFindings.map((finding) => (
                                <div
                                    key={finding.id}
                                    className="space-y-2 border-t border-destructive/20 pt-3 first:border-0 first:pt-0"
                                >
                                    <div className="font-medium">
                                        {chargedText(t, finding.refused)
                                            ?.title ??
                                            FINDING_LABEL[finding.kind]
                                                ?.title ??
                                            finding.kind}
                                        {finding.outcome !== null ? (
                                            <Badge
                                                variant="outline"
                                                className="mx-2"
                                            >
                                                {OUTCOME_LABEL[
                                                    finding.outcome
                                                ] ?? finding.outcome}
                                            </Badge>
                                        ) : null}
                                        {finding.amount !== null ? (
                                            <span dir="ltr">
                                                {" "}
                                                {finding.amount}
                                            </span>
                                        ) : null}
                                    </div>

                                    <p className="text-sm">
                                        {chargedText(t, finding.refused)
                                            ?.what ??
                                            FINDING_LABEL[finding.kind]?.what ??
                                            ""}
                                    </p>

                                    {finding.newer_orders.length > 0 ? (
                                        <p className="text-sm font-medium">
                                            {t(
                                                "orders.finding_newer_list",
                                                "الطلب الأحدث للعميل نفسه:",
                                            )}{" "}
                                            <span dir="ltr">
                                                {finding.newer_orders
                                                    .map((n) => `#${n}`)
                                                    .join(", ")}
                                            </span>
                                        </p>
                                    ) : null}

                                    {finding.transaction !== null ? (
                                        <p className="text-xs opacity-80">
                                            {t(
                                                "orders.finding_transaction",
                                                "رقم العملية لدى مزوّد الدفع:",
                                            )}{" "}
                                            <span dir="ltr">
                                                {finding.transaction}
                                            </span>
                                        </p>
                                    ) : null}

                                    {/* The order's state WHEN the callback arrived, beside its state now: if they
                                        differ, someone has already acted and this may be stale. */}
                                    <p className="text-xs opacity-80">
                                        {t(
                                            "orders.finding_state_line",
                                            "حالة الطلب وقت وصول الرد: :then · الآن: :now",
                                            {
                                                then:
                                                    finding.order_status ?? "—",
                                                now: order.status,
                                            },
                                        )}
                                        {finding.created_at !== null ? (
                                            <span dir="ltr">
                                                {" "}
                                                · {finding.created_at}
                                            </span>
                                        ) : null}
                                    </p>

                                    {abilities.resolve_findings ? (
                                        resolving === finding.id ? (
                                            <div className="space-y-2">
                                                <Input
                                                    value={resolveNote}
                                                    maxLength={255}
                                                    placeholder={t(
                                                        "orders.resolve_note_placeholder",
                                                        "ماذا تحقّقت منه، وما القرار؟",
                                                    )}
                                                    onChange={(event) =>
                                                        setResolveNote(
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                                {errors.note ? (
                                                    <p className="text-xs font-medium">
                                                        {errors.note}
                                                    </p>
                                                ) : null}
                                                <div className="flex flex-wrap gap-2">
                                                    <Button
                                                        size="sm"
                                                        disabled={
                                                            resolveNote.trim()
                                                                .length < 3
                                                        }
                                                        onClick={() =>
                                                            router.post(
                                                                `/manage/orders/${order.id}/findings/${finding.id}/resolve`,
                                                                {
                                                                    note: resolveNote,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () => {
                                                                            setResolving(
                                                                                null,
                                                                            );
                                                                            setResolveNote(
                                                                                "",
                                                                            );
                                                                        },
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            "orders.resolve_confirm",
                                                            "صفِّ المطابقة",
                                                        )}
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setResolving(null)
                                                        }
                                                    >
                                                        {t(
                                                            "common.cancel",
                                                            "إلغاء",
                                                        )}
                                                    </Button>
                                                </div>
                                            </div>
                                        ) : (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setResolving(finding.id)
                                                }
                                            >
                                                {t(
                                                    "orders.resolve_start",
                                                    "صفِّ هذه المطابقة",
                                                )}
                                            </Button>
                                        )
                                    ) : (
                                        // A sentence, not a hidden control: the reader should know the finding is
                                        // real and who can clear it.
                                        <p className="text-xs opacity-80">
                                            {t(
                                                "orders.resolve_forbidden",
                                                "تصفية المطابقة من صلاحية إدارة المدفوعات.",
                                            )}
                                        </p>
                                    )}
                                </div>
                            ))}
                        </div>
                    </Alert>
                ) : null}

                {clearedFindings.length > 0 ? (
                    <Alert
                        tone="info"
                        title={t(
                            "orders.findings_cleared_title",
                            ":count مطابقة مُصفّاة",
                            { count: clearedFindings.length },
                        )}
                    >
                        <ul className="space-y-1 text-xs">
                            {clearedFindings.map((finding) => (
                                <li key={finding.id}>
                                    {FINDING_LABEL[finding.kind]?.title ??
                                        finding.kind}{" "}
                                    — {finding.note ?? "—"}
                                    <span className="opacity-70">
                                        {" "}
                                        ({finding.resolved_by ?? "—"}
                                        {finding.resolved_at !== null ? (
                                            <span dir="ltr">
                                                , {finding.resolved_at}
                                            </span>
                                        ) : null}
                                        )
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Alert>
                ) : null}

                {/* `min-w-0` on every card: a grid item is as wide as its content by default, so a card holding a
                    table stretched the whole page past a phone's width (677 px on a 390 px screen, every order type,
                    2026-11-14). The table now scrolls inside its own box, as the Table component intends. */}
                <div className="grid gap-6 lg:grid-cols-3 [&>*]:min-w-0">
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t("orders.order_card", "الطلب")}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="divide-y divide-border">
                            <Line label={t("common.status", "الحالة")}>
                                <Badge
                                    variant={
                                        STATUS_TONE[order.status] ?? "neutral"
                                    }
                                >
                                    {order.status_label}
                                </Badge>
                            </Line>
                            {/* ── What the total is MADE OF (D-22, 2026-09-19) ─────────────────

                                Order 000009 showed `الإجمالي 4300.00` against a single line of
                                `4200.00 × 1`. The difference is the Cairo delivery price, and
                                nothing on the screen said so: somebody checking an invoice saw a
                                total that contradicted the only line on the page.

                                Every figure here is DERIVED — `orders` carries one money column
                                and no subtotal, shipping or discount — so the block says what it
                                worked out and, when something is still missing, says that too
                                rather than labelling it "shipping" and being wrong the day a
                                discount is the real cause. */}
                            <Line label={t("orders.items_total", "الأصناف")}>
                                <Num>{totals.items}</Num>
                            </Line>
                            {/* The same block as the customer's e-mail (OrderTotals), so the column
                                adds up: items − promotion + shipping + unexplained = total. A
                                promotion is named by its RULE — an amount alone would replace one
                                unexplained number with two. */}
                            {Number(totals.promotion) > 0 ? (
                                <Line label={t("orders.discount", "الخصم")}>
                                    <span dir="ltr">−{totals.promotion}</span>
                                    {discount !== null ? (
                                        <span className="block text-xs text-muted-foreground">
                                            {t("orders.discount_from_rule", "من عرض: :name", {
                                                name: discount.rule_name ?? `#${discount.rule_id}`,
                                            })}
                                        </span>
                                    ) : null}
                                </Line>
                            ) : null}
                            {totals.free_shipping ? (
                                <Line label={t("orders.discount_shipping", "خصم (شحن مجاني)")}>
                                    {t("orders.shipping_free", "مجاني")}
                                    {discount !== null ? (
                                        <span className="block text-xs text-muted-foreground">
                                            {t("orders.discount_from_rule", "من عرض: :name", {
                                                name: discount.rule_name ?? `#${discount.rule_id}`,
                                            })}
                                        </span>
                                    ) : null}
                                </Line>
                            ) : totals.shipping === null ? null : (
                                <Line
                                    label={t("orders.shipping_total", "الشحن")}
                                    hint={t(
                                        "orders.shipping_current_price",
                                        "سعر الشحن الحالي لمدينة العنوان. لم يُخزَّن سعر الشحن وقت الطلب في أي عمود، فهذا هو السعر المعمول به اليوم.",
                                    )}
                                >
                                    <Num>{totals.shipping}</Num>
                                </Line>
                            )}
                            {/* each cart add-on is its own line, under delivery (2026-11-29) */}
                            {totals.addons.map((addon, index) => (
                                <Line key={index} label={locale === "en" ? addon.name_en : addon.name_ar}>
                                    <Num>+{addon.price}</Num>
                                </Line>
                            ))}
                            {Number(totals.unexplained) === 0 ? null : (
                                <Line
                                    label={t(
                                        "orders.unexplained_total",
                                        "فرق غير مفسَّر",
                                    )}
                                    hint={t(
                                        "orders.unexplained_hint",
                                        "ما لا تفسّره الأصناف ولا سعر الشحن: غالبًا خصم أو تعديل يدوي أو سعر تغيّر بعد الطلب.",
                                    )}
                                >
                                    <Num>{totals.unexplained}</Num>
                                </Line>
                            )}
                            <Line label={t("common.total", "الإجمالي")}>
                                <strong>
                                    <Num>{order.total}</Num>
                                </strong>
                            </Line>
                            <Line label={t("common.payment", "الدفع")}>
                                {/* Item 10: the company and the method in words. It read
                                    "paymob · card" — two stored tokens — on the line a person
                                    checks when a customer telephones about a payment. */}
                                {order.paid_via_provider !== null ? (
                                    <span>
                                        <Name>{providerLabel(t, order.paid_via_provider)}</Name>
                                        {order.paid_via_method !== null ? (
                                            <>
                                                {" · "}
                                                <Name>{methodLabel(t, order.paid_via_method)}</Name>
                                            </>
                                        ) : null}
                                    </span>
                                ) : (
                                    // Through `methodLabel`, like the queue (D-10). This branch
                                    // rendered the column verbatim, so the SAME order read
                                    // «نقدًا» on the list and `cash` here.
                                    <span className="text-muted-foreground">
                                        {order.payment_method === null
                                            ? t("orders.unpaid", "غير مدفوع")
                                            : paymentText(t, order)}
                                    </span>
                                )}
                            </Line>
                            <Line label={t("common.storefront", "المتجر")}>
                                {order.storefront ??
                                    t(
                                        "orders.storefront_default",
                                        "الأساسي (غير محدد)",
                                    )}
                            </Line>
                            <Line label={t("orders.created", "أُنشئ")}>
                                <span dir="ltr">{order.created_at ?? "—"}</span>
                            </Line>
                            <Line label={t("common.last_updated", "آخر تحديث")}>
                                <span dir="ltr">{order.updated_at ?? "—"}</span>
                            </Line>
                            {order.note !== null ? (
                                <Line label={t("common.note", "ملاحظة")}>
                                    {order.note}
                                </Line>
                            ) : null}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t("common.customer", "العميل")}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="divide-y divide-border">
                            <Line label={t("common.name", "الاسم")}>
                                {order.customer.name ?? "—"}
                            </Line>
                            <Line label={t("common.phone", "الهاتف")}>
                                <span dir="ltr">
                                    {order.customer.phone ?? "—"}
                                </span>
                            </Line>
                            <Line label={t("common.email", "البريد")}>
                                <span dir="ltr">
                                    {order.customer.email ?? "—"}
                                </span>
                            </Line>
                            <Line
                                label={t("orders.account_type", "نوع الحساب")}
                            >
                                {order.customer.user_id === null
                                    ? t("common.guest", "ضيف")
                                    : t(
                                          "orders.account_registered",
                                          "مسجَّل (#:id)",
                                          { id: order.customer.user_id },
                                      )}
                            </Line>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t("orders.shipping", "الشحن")}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="divide-y divide-border">
                            {address === null && pickup !== null ? (
                                <p className="py-2 text-sm text-muted-foreground">
                                    {t(
                                        "pickup.no_shipping",
                                        "استلام من الفرع — لا شحن ولا عنوان.",
                                    )}
                                </p>
                            ) : address === null ? (
                                <p className="py-2 text-sm text-muted-foreground">
                                    {t(
                                        "orders.no_address",
                                        "لا يوجد عنوان مرفق بهذا الطلب.",
                                    )}
                                </p>
                            ) : (
                                <>
                                    <Line label={t("common.city", "المدينة")}>
                                        {address.city ?? "—"}
                                    </Line>
                                    <Line
                                        label={t("common.address", "العنوان")}
                                    >
                                        {address.line ?? "—"}
                                    </Line>
                                    <Line label={t("common.phone", "الهاتف")}>
                                        <span dir="ltr">
                                            {address.phone ?? "—"}
                                        </span>
                                    </Line>
                                    {address.phone_alt !== null ? (
                                        <Line
                                            label={t(
                                                "orders.phone_alt",
                                                "هاتف بديل",
                                            )}
                                        >
                                            <span dir="ltr">
                                                {address.phone_alt}
                                            </span>
                                        </Line>
                                    ) : null}
                                </>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t("orders.items_count", "الأصناف (:count)", {
                                count: items.length,
                            })}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="overflow-x-auto p-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t("common.product", "المنتج")}
                                    </TableHead>
                                    <TableHead>
                                        {t("orders.variant", "المتغيّر")}
                                    </TableHead>
                                    <TableHead>
                                        {t("orders.bucket", "المخزن")}
                                    </TableHead>
                                    <TableHead>
                                        {t("common.quantity", "الكمية")}
                                    </TableHead>
                                    <TableHead>
                                        {t("orders.unit_price", "سعر الوحدة")}
                                    </TableHead>
                                    <TableHead>
                                        {t("common.total", "الإجمالي")}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {items.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell>
                                            {/* A button, not a link (item 12): confirming a pick
                                                must not cost the operator the order they are
                                                looking at. A line whose product row is gone — a
                                                legacy order pointing at a deleted product — is
                                                plain text, because there is nothing to open. */}
                                            {item.product_id !== null &&
                                            products[String(item.product_id)] !== undefined ? (
                                                <button
                                                    type="button"
                                                    onClick={() => setPeeking(item)}
                                                    className="space-y-0.5 text-start underline-offset-2 hover:underline focus-visible:underline"
                                                    title={t(
                                                        "orders.peek_open",
                                                        "عرض تفاصيل المنتج للتأكد منه",
                                                    )}
                                                >
                                                    <div className="font-medium">
                                                        {item.title ?? "—"}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        <Ltr>
                                                            {item.wa_code ?? "—"}
                                                            {item.offer_id !== null
                                                                ? ` · ${t("orders.offer", "عرض")}`
                                                                : ""}
                                                        </Ltr>
                                                    </div>
                                                </button>
                                            ) : (
                                                <div className="space-y-0.5">
                                                    <div className="font-medium">
                                                        {item.title ?? "—"}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        <Ltr>
                                                            {item.wa_code ?? "—"}
                                                            {item.offer_id !== null
                                                                ? ` · ${t("orders.offer", "عرض")}`
                                                                : ""}
                                                        </Ltr>
                                                    </div>
                                                </div>
                                            )}
                                            {item.is_gift ? (
                                                <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                                    <Badge variant="default">
                                                        {t("orders.gift", "هدية")}
                                                    </Badge>
                                                    {item.gift_for !== null
                                                        ? t("orders.gift_for", "مع الساعة: :name", { name: item.gift_for })
                                                        : null}
                                                    {item.gift_unit !== null ? <Ltr>({item.gift_unit})</Ltr> : null}
                                                    {item.gift_returned_at !== null ? (
                                                        <Badge variant="outline">
                                                            {t("orders.gift_back", "عاد إلى المخزون :date", { date: item.gift_returned_at })}
                                                        </Badge>
                                                    ) : null}
                                                    {item.gift_returnable && abilities.cancel && order.status !== "cancelled" ? (
                                                        <ConfirmAction
                                                            title={t("orders.gift_return_title", "رجعت الساعة: أعد عطرها إلى المخزون")}
                                                            confirmLabel={t("orders.gift_return_confirm", "أعد العطر إلى المخزون")}
                                                            consequence={
                                                                <p>
                                                                    {t(
                                                                        "orders.gift_return_what",
                                                                        "يعود «:gift» وحده إلى المخزون. الطلب وإجماليه وهداياه الأخرى لا تتغير، ومخزون الساعة نفسها يُعدَّل من صفحة المخزون كالمعتاد.",
                                                                        { gift: item.title ?? "—" },
                                                                    )}
                                                                </p>
                                                            }
                                                            onConfirm={() =>
                                                                router.post(`/manage/orders/${order.id}/gifts/${item.id}/return`, {}, { preserveScroll: true })
                                                            }
                                                            trigger={
                                                                <Button size="sm" variant="outline">
                                                                    {t("orders.gift_return", "رجعت الساعة؟ أعد العطر")}
                                                                </Button>
                                                            }
                                                        />
                                                    ) : null}
                                                </div>
                                            ) : null}
                                        </TableCell>
                                        <TableCell>
                                            {/* The variant is what the warehouse picks. An order that predates
                                                variants has none, so the colours the legacy cart stored on the
                                                LINE are shown instead of an empty cell. */}
                                            {item.variant !== null ? (
                                                <div className="space-y-0.5">
                                                    <div>{item.variant}</div>
                                                    {item.variant_sku !==
                                                    null ? (
                                                        <div className="text-xs text-muted-foreground">
                                                            <Ltr>
                                                                {
                                                                    item.variant_sku
                                                                }
                                                            </Ltr>
                                                        </div>
                                                    ) : null}
                                                </div>
                                            ) : (
                                                <div className="space-y-1 text-xs">
                                                    {/* Item 12: a name and a swatch, not a hex
                                                        code. `lineColours` is the one place that
                                                        decides which slots this line has. */}
                                                    {lineColours(item, t).length === 0 ? (
                                                        <span className="text-muted-foreground">
                                                            —
                                                        </span>
                                                    ) : (
                                                        lineColours(item, t).map(
                                                            ({ label, colours }) => (
                                                                <div
                                                                    key={label}
                                                                    className="flex flex-wrap items-center gap-1.5"
                                                                >
                                                                    <span className="text-muted-foreground">
                                                                        {label}
                                                                    </span>
                                                                    {colours.map((colour, i) => (
                                                                        <span key={i} className="inline-flex items-center gap-1.5">
                                                                            {i > 0 && <span aria-hidden="true">+</span>}
                                                                            <ColourChip colour={colour} />
                                                                        </span>
                                                                    ))}
                                                                </div>
                                                            ),
                                                        )
                                                    )}
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {item.bucket === null
                                                ? "—"
                                                : (BUCKET_LABEL[item.bucket] ??
                                                  item.bucket)}
                                        </TableCell>
                                        <TableCell>
                                            <Num>{item.quantity}</Num>
                                        </TableCell>
                                        <TableCell>
                                            <Num>{item.piece_price}</Num>
                                        </TableCell>
                                        <TableCell className="font-medium">
                                            <Num>
    {item.total_price}
                                            </Num>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {items.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={6}
                                            className="py-6 text-center text-sm text-muted-foreground"
                                        >
                                            {t(
                                                "orders.no_items",
                                                "لا توجد أصناف على هذا الطلب.",
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ) : null}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {/* `min-w-0` on every card: a grid item is as wide as its content by default, so a card holding a
                    table stretched the whole page past a phone's width (677 px on a 390 px screen, every order type,
                    2026-11-14). The table now scrolls inside its own box, as the Table component intends. */}
                <div className="grid gap-6 lg:grid-cols-2 [&>*]:min-w-0">
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t(
                                    "orders.attempts_count",
                                    "محاولات الدفع (:count)",
                                    { count: attempts.length },
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="overflow-x-auto p-0">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t(
                                                "orders.provider_method",
                                                "المزوّد / الطريقة",
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                "orders.transaction_id",
                                                "رقم العملية",
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t("orders.amount", "المبلغ")}
                                        </TableHead>
                                        <TableHead>
                                            {t("orders.outcome", "النتيجة")}
                                        </TableHead>
                                        <TableHead>
                                            {t("common.date", "التاريخ")}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {attempts.map((attempt) => (
                                        <TableRow key={attempt.id}>
                                            <TableCell>
                                                <div className="space-y-0.5">
                                                    <div>
                                                        <Name>
                                                            {providerLabel(t, attempt.provider)}
                                                            {attempt.method !== null
                                                                ? ` · ${methodLabel(t, attempt.method)}`
                                                                : ""}
                                                        </Name>
                                                    </div>
                                                    {/* The integration id is NOT a credential: the provider puts it
                                                        in the signed payload, and it is how an admin finds this row
                                                        in the merchant portal. No secret is ever sent to a screen. */}
                                                    {attempt.integration_id !==
                                                    null ? (
                                                        <div className="text-xs text-muted-foreground">
                                                            <Ltr>
                                                                integration{" "}
                                                                {
                                                                    attempt.integration_id
                                                                }
                                                            </Ltr>
                                                        </div>
                                                    ) : null}
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-xs">
                                                <Ltr>
    <div>
                                                        {attempt.transaction_id ??
                                                            "—"}
                                                    </div>
                                                    {attempt.provider_order_id !==
                                                    null ? (
                                                        <div className="text-muted-foreground">
                                                            {
                                                                attempt.provider_order_id
                                                            }
                                                        </div>
                                                    ) : null}
                                                </Ltr>
                                            </TableCell>
                                            <TableCell>
                                                <Num>{attempt.amount ?? "—"}</Num>
                                                {attempt.over_total !== null ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {t(
                                                            "orders.over_total",
                                                            ":amount زيادة على إجمالي الطلب (رسوم مزود الدفع)",
                                                            {
                                                                amount: attempt.over_total,
                                                            },
                                                        )}
                                                    </div>
                                                ) : null}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        attempt.success || attempt.extra
                                                            ? "success"
                                                            : "destructive"
                                                    }
                                                >
                                                    {attempt.success || attempt.extra
                                                        ? t(
                                                              "orders.outcome_success",
                                                              "نجحت",
                                                          )
                                                        : attempt.start_failed
                                                          ? t(
                                                                "orders.start_failed",
                                                                "تعذّر بدء الدفع",
                                                            )
                                                          : t(
                                                                "orders.outcome_failed",
                                                                "فشلت",
                                                            )}
                                                </Badge>
                                                {attempt.extra ? (
                                                    <div className="mt-1">
                                                        <Badge variant="destructive">
                                                            {t("orders.attempt_extra", "دفعة زائدة: تُرجَع يدويًا")}
                                                        </Badge>
                                                    </div>
                                                ) : null}
                                                {attempt.start_failed && attempt.detail ? (
                                                    <div className="mt-1 max-w-xs text-xs text-muted-foreground">
                                                        <Ltr className="whitespace-normal">{attempt.detail}</Ltr>
                                                    </div>
                                                ) : null}
                                            </TableCell>
                                            <TableCell className="text-xs text-muted-foreground">
                                                <Num>
    {attempt.created_at ?? "—"}
                                                </Num>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {attempts.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={5}
                                                className="py-6 text-center text-sm text-muted-foreground"
                                            >
                                                {t(
                                                    "orders.no_attempts",
                                                    "لا توجد محاولات دفع مسجّلة — دفع عند الاستلام، أو طلب أقدم من جدول المحاولات.",
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ) : null}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t(
                                    "orders.movements_count",
                                    "حركات المخزون لهذا الطلب (:count)",
                                    { count: movements.length },
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3 p-0">
                            {came_back.map((back) => (
                                <div key={back.name + back.product_id} className="px-4">
                                    <Alert tone="warning">
                                        {t(
                                            "orders.came_back",
                                            "رجعت :units قطعة من «:name» (:code). ليست معروضة للبيع — أضفها يدويًا إلى المنتج الصحيح.",
                                            { units: back.units, name: back.name, code: back.wa_code },
                                        )}
                                    </Alert>
                                </div>
                            ))}
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t("common.product", "المنتج")}
                                            </TableHead>
                                            <TableHead>
                                                {t("orders.bucket", "المخزن")}
                                            </TableHead>
                                            <TableHead>
                                                {t("common.change", "التغيير")}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    "orders.balance_after",
                                                    "الرصيد بعدها",
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t("common.reason", "السبب")}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {movements.map((movement) => (
                                            <TableRow key={movement.id}>
                                                <TableCell>
                                                    <div className="space-y-0.5">
                                                        <div className="text-xs">
                                                            <Ltr>
                                                                {movement.wa_code ??
                                                                    `#${movement.product_id ?? "—"}`}
                                                            </Ltr>
                                                        </div>
                                                        {movement.variant !==
                                                        null ? (
                                                            <div className="text-xs text-muted-foreground">
                                                                {
                                                                    movement.variant
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                                <TableCell>
                                                    {BUCKET_LABEL[
                                                        movement.bucket
                                                    ] ?? movement.bucket}
                                                </TableCell>
                                                <TableCell>
                                                    <span
                                                        className={
                                                            movement.delta > 0
                                                                ? "font-medium text-emerald-700 dark:text-emerald-400"
                                                                : "font-medium text-destructive"
                                                        }
                                                    >
                                                        {movement.delta > 0
                                                            ? `+${movement.delta}`
                                                            : movement.delta}
                                                    </span>
                                                </TableCell>
                                                <TableCell>
                                                    <Num>{movement.after}</Num>
                                                </TableCell>
                                                <TableCell>
                                                    <div className="space-y-0.5">
                                                        <Badge variant="outline">
                                                            {REASON_LABEL[
                                                                movement.reason
                                                            ] ??
                                                                movement.reason}
                                                        </Badge>
                                                        {movement.note !==
                                                        null ? (
                                                            <div className="text-xs text-muted-foreground">
                                                                {movement.note}
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                        {movements.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={5}
                                                    className="py-6 text-center text-sm text-muted-foreground"
                                                >
                                                    {t(
                                                        "orders.no_movements",
                                                        "لا توجد حركات مخزون لهذا الطلب.",
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : null}
                                    </TableBody>
                                </Table>
                            </div>
                            <p className="px-4 pb-4 text-xs text-muted-foreground">
                                {t(
                                    "orders.ledger_read_only",
                                    "السجل للقراءة فقط: لا توجد شاشة ولا مسار يعدّله. كل سطر هنا كتبته خدمة المخزون.",
                                )}
                            </p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t(
                                    "orders.notifications_count",
                                    "رسائل هذا الطلب (:count)",
                                    { count: notifications.length },
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3 p-0">
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t("orders.message", "الرسالة")}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    "orders.recipient",
                                                    "المستلم",
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t("common.status", "الحالة")}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    "orders.attempts",
                                                    "المحاولات",
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t("common.date", "التاريخ")}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {notifications.map((notification) => (
                                            <TableRow key={notification.id}>
                                                <TableCell>
                                                    <div className="space-y-0.5">
                                                        <div className="text-sm">
                                                            {
                                                                notification.kind_label
                                                            }
                                                        </div>
                                                        <div className="text-xs text-muted-foreground">
                                                            <Ltr>
                                                                {
                                                                    notification.event
                                                                }
                                                            </Ltr>
                                                        </div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-xs">
                                                    <Ltr>
    {notification.recipient ??
                                                            "—"}
                                                    </Ltr>
                                                </TableCell>
                                                <TableCell>
                                                    <div className="space-y-0.5">
                                                        <Badge
                                                            variant={
                                                                MAIL_TONE[
                                                                    notification
                                                                        .status
                                                                ] ?? "outline"
                                                            }
                                                        >
                                                            {MAIL_STATUS_LABEL[
                                                                notification
                                                                    .status
                                                            ] ??
                                                                notification.status}
                                                        </Badge>
                                                        {/*
                                                         * The CLASSIFICATION, not the transport's
                                                         * own words (🟠-2). This used to render
                                                         * `last_error`, which for a rejected SMTP
                                                         * login carried the mail account's username
                                                         * and the relay's host:port. It is also not
                                                         * what an operator needs: the question is
                                                         * whose problem this is, and the label says
                                                         * so in a sentence they can repeat.
                                                         *
                                                         * Not `<Ltr>`: this is Arabic prose now, not
                                                         * a Latin transport string.
                                                         */}
                                                        {notification.error_label !==
                                                        null ? (
                                                            <div className="max-w-xs text-xs break-words text-muted-foreground">
                                                                {
                                                                    notification.error_label
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                                <TableCell>
                                                    <Num>{notification.attempts}</Num>
                                                </TableCell>
                                                <TableCell className="text-xs">
                                                    <Num>
    {notification.processed_at ??
                                                            notification.created_at ??
                                                            "—"}
                                                    </Num>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                        {notifications.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={5}
                                                    className="py-6 text-center text-sm text-muted-foreground"
                                                >
                                                    {t(
                                                        "orders.no_notifications",
                                                        "لم تُرسل أي رسالة عن هذا الطلب.",
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : null}
                                    </TableBody>
                                </Table>
                            </div>
                            {/* D-18: `mail:drain` is the name of a scheduled command. The operator
                                cannot run it, cannot see it, and does not need to know it exists —
                                what they need is that a failed message retries by itself and that
                                «فشل» means a customer was not told. */}
                            <p className="px-4 pb-4 text-xs text-muted-foreground">
                                {t(
                                    "orders.mail_note",
                                    "الرسائل تُرسل فور تغيّر حالة الطلب. لو فشل الإرسال يبقى السطر في الانتظار وتُعاد المحاولة تلقائيًا كل دقيقة؛ و«فشل» يعني أن أحدًا لم يُبلَّغ ويحتاج تدخّلًا.",
                                )}
                            </p>
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* ── the product panel (item 12) ──────────────────────────────────────────────
                Mounted once at the page level rather than once per row: twenty lines would
                otherwise mount twenty dialogs, nineteen of which are closed, and each one carries
                a focus trap and a portal. */}
            <ProductPeekDialog
                open={peeking !== null}
                onClose={() => setPeeking(null)}
                peek={peekFor(peeking, products)}
                line={peeking === null ? null : peekLine(peeking, t)}
                productUrl={
                    peeking === null ||
                    peeking.product_id === null ||
                    order.storefront_id === null ||
                    abilities.catalog !== true
                        ? null
                        : `/manage/storefronts/${order.storefront_id}/products/${peeking.product_id}/edit`
                }
            />
        </ManageLayout>
    );
}

/** The product behind a line, or null when the line has none the page was given. */
function peekFor(item: Item | null, products: Record<string, Peek>): Peek | null {
    if (item === null || item.product_id === null) {
        return null;
    }

    return products[String(item.product_id)] ?? null;
}

/** What the LINE contributes to the panel, as opposed to what the product does. */
function peekLine(item: Item, t: Translate): PeekLine {
    return {
        variant: item.variant,
        variant_sku: item.variant_sku,
        colours: lineColours(item, t),
        quantity: item.quantity,
        piece_price: item.piece_price,
    };
}
