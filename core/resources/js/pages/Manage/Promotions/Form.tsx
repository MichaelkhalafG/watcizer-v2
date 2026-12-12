import { router, useForm } from "@inertiajs/react";
import { useCallback, useEffect, useState } from "react";

import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import { Input, Select } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
    CouponFields,
    couponDefaults,
    type CouponData,
    type CouponRule,
    type ScopeOptions,
} from "@/components/manage/promotions/CouponFields";
import { OfferBuilderPanel, type BuilderData } from "@/components/manage/promotions/OfferBuilderPanel";
import type { FormPatch } from "@/lib/offerBuilder";
import ManageLayout from "@/layouts/ManageLayout";
import { Ltr } from "@/components/ui/bidi";
import { useLocale, useT } from "@/lib/i18n";
import { bucketLabel } from "@/lib/labels";

/**
 * Authoring a promotion (wave 4D, study §3.16.6).
 *
 * ── Two things this screen exists to prevent ─────────────────────────────────────────────────
 *
 * 1. **An admin publishing three promotions expecting three discounts.** Rules do not stack. The
 *    sentence is on the page, above the fields, in the operator's own language — and it comes from
 *    the server so this screen and the list cannot drift into saying different things.
 *
 * 2. **An admin approving a gift without seeing what it costs the shelf.** The sample cart shows
 *    BOTH outcomes: what the customer pays, and what stock leaves the shop, per order. A promotion
 *    is a stock decision, and "buy 2 get 1 free" means a third unit off the shelf on every order
 *    that qualifies — which is easy to agree to and hard to picture.
 *
 * Products are chosen by SEARCH, never by a typed id: an admin who has to look an id up in another
 * tab will eventually type the wrong one, and the wrong one here means the shop gives away the
 * wrong thing.
 */

interface Storefront {
    id: number;
    name: string;
    /** Does this storefront's frontend show a promotion-aware total? */
    money_rewards?: boolean;
}

interface TypeOption {
    value: string;
    label: string;
    /** True for the three types that reduce what the customer pays. */
    money?: boolean;
    /** Storefront ids this type CAN be delivered on, and the ones it cannot. */
    live_on?: number[];
    blocked_on?: number[];
    available?: boolean;
    reason?: string | null;
}

interface ProductHit {
    id: number;
    title: string;
    wa_code: string | null;
    price: number;
    stock_express: number;
    stock_market: number;
    is_visible: boolean;
    cover: string | null;
}

interface ConditionRow {
    type: string;
    product_id: number | null;
    variant_id: number | null;
    storefront_category_id: number | null;
    brand_id: number | null;
    quantity: number | null;
    amount: string | null;
    methods: string | null;
}

interface RewardRow {
    type: string;
    product_id: number | null;
    variant_id: number | null;
    quantity: number;
    /** The money reward's value: a RATE for percent_discount, EGP for fixed_discount. */
    amount: string | null;
    product?: {
        id: number;
        title: string;
        wa_code: string | null;
        stock_express: number;
        stock_market: number;
    } | null;
}

interface RuleState {
    state: string;
    label: string;
    tone: string;
    skips: {
        stock: number;
        visibility: Record<number, number>;
        last_at: string | null;
    };
}

interface Rule extends CouponRule {
    id: number;
    name: string;
    priority: number;
    is_active: boolean;
    starts_at: string | null;
    ends_at: string | null;
    storefronts: number[];
    conditions: ConditionRow[];
    rewards: RewardRow[];
    state: RuleState;
    /** The offer builder (2026-11-19). */
    max_units?: number | null;
    on_wheel?: boolean;
    product_labels?: Record<string, string>;
}

interface PreviewStockRow {
    product_id: number | null;
    title: string;
    quantity: number;
    bucket: string;
    stock_before: number;
    stock_after: number;
}

interface Preview {
    ok: true;
    applies: boolean;
    winner: "draft" | "other_rule" | null;
    customer: {
        subtotal: number;
        shipping: number;
        /** What the cart came to before any promotion — the number the frontend quotes. */
        total_before: number;
        discount: number;
        /** What the order will actually be written for. */
        total: number;
        free_shipping: boolean;
        total_unchanged: boolean;
    };
    stock: PreviewStockRow[];
    skipped: { id: number; name: string; reason: string; label: string }[];
    notice: string;
    /** What the shopper reads about the code, when the offer has one. */
    coupon?: { status: string; messages: { en: string; ar: string } } | null;
    /** Other running offers on the same items. */
    overlaps?: string[];
    line_discounts?: { index: number; amount: number }[];
    /** The code test (2026-11-24): what the pasted SKUs became, what the shop does not sell, the account looked up. */
    sku_lines?: { sku: string; product_id: number; title: string; price: number; quantity: number }[];
    unknown_skus?: UnknownSku[];
    account?: { email: string; found: boolean } | null;
}

interface UnknownSku {
    sku: string;
    reason: "not_found" | "not_on_shop" | "too_many" | string;
}

/** The server REFUSED the test (a draft it cannot save yet, a cart with no product): its reasons, never a result. */
interface PreviewRefusal {
    ok: false;
    errors: Record<string, string[]>;
    unknown_skus?: UnknownSku[];
}

type PreviewAnswer = Preview | PreviewRefusal;

/** A quantity the server accepts: a whole number from 1 to 99, whatever was typed (an emptied box is 1, not 0). */
const testQuantity = (raw: string): number => {
    const n = Math.trunc(Number(raw));
    return Number.isFinite(n) && n >= 1 ? Math.min(99, n) : 1;
};

interface Props {
    rule: Rule | null;
    storefronts: Storefront[];
    condition_types: TypeOption[];
    reward_types: TypeOption[];
    stacking_notice: string;
    max_reward_quantity: number;
    /** M1u: what a coupon or a "buy from X" can be about. */
    scope_options: ScopeOptions;
}

/** One line of the sample cart the admin builds by searching. */
interface SampleLine {
    product: ProductHit;
    quantity: number;
}

const emptyCondition = (): ConditionRow => ({
    type: "cart_subtotal_min",
    product_id: null,
    variant_id: null,
    storefront_category_id: null,
    brand_id: null,
    quantity: null,
    amount: null,
    methods: null,
});

const emptyReward = (): RewardRow => ({
    type: "free_product",
    product_id: null,
    variant_id: null,
    quantity: 1,
    amount: null,
});

/** Search box + results, shared by the reward picker and the sample cart. */
function ProductSearch({
    storefrontId,
    onPick,
    label,
}: {
    storefrontId: number;
    onPick: (product: ProductHit) => void;
    label: string;
}) {
    const t = useT();
    const [term, setTerm] = useState("");
    const [hits, setHits] = useState<ProductHit[]>([]);
    const [busy, setBusy] = useState(false);

    const search = useCallback(async () => {
        if (term.trim().length < 2) {
            setHits([]);

            return;
        }
        setBusy(true);
        try {
            const response = await fetch(
                `/manage/promotions/products?q=${encodeURIComponent(term)}&storefront_id=${storefrontId}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            const payload: unknown = await response.json();
            const data =
                typeof payload === "object" &&
                payload !== null &&
                "data" in payload
                    ? ((payload as { data: ProductHit[] }).data ?? [])
                    : [];
            setHits(data);
        } catch {
            setHits([]);
        } finally {
            setBusy(false);
        }
    }, [term, storefrontId]);

    useEffect(() => {
        const timer = setTimeout(() => void search(), 300);

        return () => clearTimeout(timer);
    }, [search]);

    return (
        <div className="space-y-2">
            <Label>{label}</Label>
            <Input
                value={term}
                onChange={(event) => setTerm(event.target.value)}
                placeholder={t(
                    "promotions.search_placeholder",
                    "اكتب اسم المنتج أو كوده…",
                )}
            />
            {busy ? (
                <p className="text-xs text-muted-foreground">
                    {t("promotions.searching", "جاري البحث…")}
                </p>
            ) : null}
            {hits.length > 0 ? (
                <ul className="max-h-60 divide-y overflow-y-auto rounded-md border">
                    {hits.map((hit) => (
                        <li key={hit.id}>
                            <button
                                type="button"
                                className="flex w-full items-center gap-3 p-2 text-right hover:bg-muted"
                                onClick={() => {
                                    onPick(hit);
                                    setTerm("");
                                    setHits([]);
                                }}
                            >
                                {hit.cover ? (
                                    <img
                                        src={hit.cover}
                                        alt=""
                                        className="size-10 rounded object-contain"
                                    />
                                ) : (
                                    <span className="size-10 rounded bg-muted" />
                                )}
                                <span className="flex-1 space-y-0.5">
                                    <span className="block text-sm">
                                        {hit.title}
                                    </span>
                                    <span
                                        className="block text-xs text-muted-foreground"
                                        dir="ltr"
                                    >
                                        {hit.wa_code ?? "—"} · {hit.price} EGP ·
                                        express {hit.stock_express} / market{" "}
                                        {hit.stock_market}
                                    </span>
                                </span>
                                {/* Said in the picker, so a gift that can never be given is visible before saving. */}
                                {hit.is_visible ? null : (
                                    <Badge variant="destructive">
                                        {t(
                                            "promotions.not_visible",
                                            "غير معروض",
                                        )}
                                    </Badge>
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

export default function PromotionForm({
    rule,
    storefronts,
    condition_types,
    reward_types,
    stacking_notice,
    max_reward_quantity,
    scope_options,
}: Props) {
    const t = useT();
    const locale = useLocale();
    const form = useForm({
        name: rule?.name ?? "",
        priority: rule?.priority ?? 0,
        is_active: rule?.is_active ?? false,
        starts_at: rule?.starts_at?.slice(0, 16) ?? "",
        ends_at: rule?.ends_at?.slice(0, 16) ?? "",
        storefronts:
            rule?.storefronts ??
            [storefronts[0]?.id].filter(
                (id): id is number => typeof id === "number",
            ),
        conditions: rule?.conditions ?? [emptyCondition()],
        rewards: rule?.rewards ?? [emptyReward()],
        // M1u: the code, the items, the limits (CouponFields)
        ...couponDefaults(rule),
        // the offer builder (2026-11-19): a fixed maximum of discounted items; a new offer kept for the wheel
        max_units: rule?.max_units === null || rule?.max_units === undefined ? "" : String(rule.max_units),
        for_wheel: false,
    });
    const [productLabels, setProductLabels] = useState<Record<string, string>>(rule?.product_labels ?? {});
    // the detailed settings: closed for a new offer (the steps are enough), open on an existing one
    const [detailsOpen, setDetailsOpen] = useState(rule !== null);
    const [phone, setPhone] = useState("");
    const patch = (next: FormPatch) => form.setData((data) => ({ ...data, ...(next as Partial<typeof data>) }));

    const [sample, setSample] = useState<SampleLine[]>([]);
    const [method, setMethod] = useState("cash");
    // what the server answered; `preview` is that answer only when it IS a preview (2026-11-24: a refusal used to be
    // read as one, and the panel broke on its missing totals)
    const [answer, setAnswer] = useState<PreviewAnswer | null>(null);
    const preview: Preview | null = answer !== null && answer.ok ? answer : null;
    const [previewing, setPreviewing] = useState(false);
    const [skus, setSkus] = useState("");
    const [account, setAccount] = useState("");

    const storefrontId = form.data.storefronts[0] ?? storefronts[0]?.id ?? 1;

    /*
     * Which of the CHOSEN storefronts can (and cannot) deliver a reward type.
     *
     * Scoped to the rule's own storefronts rather than to every storefront in the shop: a warning
     * about a storefront this rule does not run on is noise, and noise on a money screen is how a
     * real warning stops being read. The server computed the per-storefront lists; this only
     * intersects them with what the admin has ticked.
     */
    const chosen = (ids: number[] | undefined): Storefront[] =>
        storefronts.filter(
            (storefront) =>
                form.data.storefronts.includes(storefront.id) &&
                (ids ?? []).includes(storefront.id),
        );

    const blockedStorefronts = (type: TypeOption): Storefront[] =>
        chosen(type.blocked_on);

    const liveStorefronts = (type: TypeOption): Storefront[] =>
        chosen(type.live_on);

    const isMoneyType = (value: string): boolean =>
        reward_types.find((type) => type.value === value)?.money === true;

    const runPreview = async () => {
        setPreviewing(true);
        try {
            const response = await fetch("/manage/promotions/preview", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? "",
                },
                credentials: "same-origin",
                body: JSON.stringify({
                    storefront_id: storefrontId,
                    payment_method: method,
                    lines: sample.map((line) => ({
                        product_id: line.product.id,
                        quantity: line.quantity,
                    })),
                    conditions: form.data.conditions,
                    rewards: form.data.rewards,
                    // the whole offer, as it will be saved (the builder's test cart)
                    code: form.data.code,
                    apply_per: form.data.apply_per,
                    max_discount: form.data.max_discount || null,
                    max_units: form.data.max_units || null,
                    min_order_amount: form.data.min_order_amount || null,
                    include_sale_items: form.data.include_sale_items,
                    unit_floor: form.data.unit_floor || null,
                    qualify_min_quantity: form.data.qualify_min_quantity || null,
                    qualify_min_amount: form.data.qualify_min_amount || null,
                    scopes: form.data.scopes,
                    phone: phone || null,
                    skus: skus.trim() || null,
                    account: account.trim() || null,
                    rule_id: rule?.id ?? null,
                    starts_at: form.data.starts_at || null,
                    ends_at: form.data.ends_at || null,
                }),
            });
            const payload = (await response.json().catch(() => null)) as { ok?: unknown; errors?: Record<string, string[]>; message?: string; unknown_skus?: UnknownSku[] } | null;
            if (response.ok && payload !== null && payload.ok === true) {
                setAnswer(payload as unknown as Preview);
            } else {
                // a refusal (422: the draft's own reasons, or Laravel's validation), or anything else, said in words
                const errors = payload?.errors && typeof payload.errors === "object" ? payload.errors : {};
                setAnswer({
                    ok: false,
                    errors: Object.keys(errors).length > 0 ? errors : { _: [payload?.message || t("promotions.test_failed", "تعذّرت التجربة الآن. أعد المحاولة بعد لحظة.")] },
                    unknown_skus: payload?.unknown_skus ?? [],
                });
            }
        } catch {
            setAnswer({ ok: false, errors: { _: [t("promotions.test_failed", "تعذّرت التجربة الآن. أعد المحاولة بعد لحظة.")] } });
        } finally {
            setPreviewing(false);
        }
    };

    const submit = () => {
        if (rule === null) {
            form.post("/manage/promotions");
        } else {
            form.put(`/manage/promotions/${rule.id}`);
        }
    };

    return (
        <ManageLayout
            title={
                rule === null
                    ? t("promotions.new_title", "عرض ترويجي جديد")
                    : rule.name
            }
            crumbs={[
                { label: t("common.home", "الرئيسية"), href: "/manage" },
                {
                    label: t("promotions.title", "العروض الترويجية"),
                    href: "/manage/promotions",
                },
                {
                    label:
                        rule === null
                            ? t("promotions.crumb_new", "جديد")
                            : t("common.edit", "تعديل"),
                },
            ]}
            actions={
                <div className="flex gap-2">
                    {rule !== null ? (
                        <Button
                            variant="outline"
                            onClick={() =>
                                router.delete(`/manage/promotions/${rule.id}`)
                            }
                        >
                            {t("common.delete", "حذف")}
                        </Button>
                    ) : null}
                    <Button onClick={submit} disabled={form.processing}>
                        {t("common.save", "حفظ")}
                    </Button>
                </div>
            }
        >
            <div className="space-y-4">
                <div
                    className="rounded-lg border border-amber-300/60 bg-amber-50/60 p-4 text-sm leading-relaxed dark:border-amber-900/50 dark:bg-amber-950/20"
                    role="note"
                >
                    {stacking_notice}
                </div>

                {/* When editing: what this rule is actually doing, without leaving the page. */}
                {rule !== null ? (
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge
                            variant={
                                rule.state.tone === "success"
                                    ? "success"
                                    : rule.state.tone === "destructive"
                                      ? "destructive"
                                      : "neutral"
                            }
                        >
                            {rule.state.label}
                        </Badge>
                        {rule.state.skips.stock > 0 ? (
                            <span className="text-xs text-destructive">
                                {t(
                                    "promotions.gift_missed",
                                    "فات العميل الهدية :count مرة لعدم توفر المخزون",
                                    {
                                        count: rule.state.skips.stock,
                                    },
                                )}
                            </span>
                        ) : null}
                    </div>
                ) : null}

                {/* ── THE OFFER BUILDER: five steps, the templates, the sentence and the checks ─────────────── */}
                <OfferBuilderPanel
                    data={form.data as unknown as BuilderData}
                    patch={patch}
                    options={scope_options}
                    storefronts={form.data.storefronts}
                    productLabels={productLabels}
                    onProductLabel={(id, title) => setProductLabels((labels) => ({ ...labels, [String(id)]: title }))}
                    productPicker={(onPick) => (
                        <ProductSearch
                            storefrontId={storefrontId}
                            label={t("promotions.scope_products", "أو منتجات بعينها")}
                            onPick={(hit) => onPick(hit.id, hit.title)}
                        />
                    )}
                    isNew={rule === null}
                    onWheel={rule?.on_wheel === true}
                    overlaps={preview?.overlaps ?? []}
                    openDetails={() => setDetailsOpen(true)}
                />

                <details
                    className="space-y-4 rounded-lg border p-3 [&[open]>summary]:mb-4"
                    open={detailsOpen}
                    onToggle={(event) => setDetailsOpen((event.currentTarget as HTMLDetailsElement).open)}
                >
                    <summary className="cursor-pointer text-sm font-semibold">
                        {t("promotions.details_title", "كل الإعدادات (الاسم، الأولوية، المتاجر، الهدايا، الاستثناءات)")}
                    </summary>
                <div className="grid gap-4 lg:grid-cols-2">
                    {/* ── the rule ─────────────────────────────────────────────────────────── */}
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t("promotions.rule", "القاعدة")}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="name">
                                    {t("common.name", "الاسم")}
                                </Label>
                                <Input
                                    id="name"
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData("name", event.target.value)
                                    }
                                />
                                {form.errors.name ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.name}
                                    </p>
                                ) : null}
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="starts_at">
                                        {t("common.starts", "يبدأ")}
                                    </Label>
                                    <Input
                                        id="starts_at"
                                        type="datetime-local"
                                        value={form.data.starts_at}
                                        onChange={(event) =>
                                            form.setData(
                                                "starts_at",
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="ends_at">
                                        {t("common.ends", "ينتهي")}
                                    </Label>
                                    <Input
                                        id="ends_at"
                                        type="datetime-local"
                                        value={form.data.ends_at}
                                        onChange={(event) =>
                                            form.setData(
                                                "ends_at",
                                                event.target.value,
                                            )
                                        }
                                    />
                                    {form.errors.ends_at ? (
                                        <p className="text-xs text-destructive">
                                            {form.errors.ends_at}
                                        </p>
                                    ) : null}
                                </div>
                                <p className="text-xs text-muted-foreground sm:col-span-2">
                                    {t("promotions.window_cairo", "التاريخ والوقت بتوقيت القاهرة.")}
                                </p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="priority">
                                    {t(
                                        "promotions.priority",
                                        "الأولوية (الأعلى تفوز)",
                                    )}
                                </Label>
                                <Input
                                    id="priority"
                                    type="number"
                                    value={String(form.data.priority)}
                                    onChange={(event) =>
                                        form.setData(
                                            "priority",
                                            Number(event.target.value),
                                        )
                                    }
                                />
                                {form.errors.priority ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.priority}
                                    </p>
                                ) : null}
                            </div>

                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.is_active}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            "is_active",
                                            checked === true,
                                        )
                                    }
                                />
                                {t("promotions.active", "مفعّلة")}
                            </label>

                            <div className="space-y-2">
                                <Label>
                                    {t("common.storefronts", "المتاجر")}
                                </Label>
                                {/*
                                 * Checkboxes, like product placement: a rule is authored ONCE and the
                                 * operator ticks where it applies (developer decision 2026-09-13).
                                 */}
                                <div className="flex flex-wrap gap-3">
                                    {storefronts.map((storefront) => (
                                        <label
                                            key={storefront.id}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <Checkbox
                                                checked={form.data.storefronts.includes(
                                                    storefront.id,
                                                )}
                                                onCheckedChange={(checked) =>
                                                    form.setData(
                                                        "storefronts",
                                                        checked === true
                                                            ? [
                                                                  ...form.data
                                                                      .storefronts,
                                                                  storefront.id,
                                                              ]
                                                            : form.data.storefronts.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      storefront.id,
                                                              ),
                                                    )
                                                }
                                            />
                                            {storefront.name}
                                            {/*
                                             * Marked on the storefront itself as well as on the
                                             * reward row, because the two answer different
                                             * questions: "why is my discount greyed out" and "which
                                             * of these can take one at all".
                                             */}
                                            {storefront.money_rewards ===
                                            false ? (
                                                <Badge variant="neutral">
                                                    {t(
                                                        "promotions.no_money_rewards",
                                                        "بدون خصومات",
                                                    )}
                                                </Badge>
                                            ) : null}
                                        </label>
                                    ))}
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        "promotions.money_rewards_hint",
                                        "المتاجر المعلَّمة «بدون خصومات» تقبل الهدايا فقط: واجهتها لا تعرض خصمًا، فلو غيّر العرض المبلغ لظهر للعميل رقم وحُوسب على غيره.",
                                    )}
                                </p>
                                {form.errors.storefronts ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.storefronts}
                                    </p>
                                ) : null}
                            </div>
                        </CardContent>
                    </Card>

                    {/* ── conditions and rewards ───────────────────────────────────────────── */}
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t(
                                    "promotions.conditions_and_rewards",
                                    "الشروط والمكافآت",
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-5">
                            <div className="space-y-3">
                                <Label>
                                    {t(
                                        "promotions.conditions",
                                        "الشروط (كلها لازم تتحقق)",
                                    )}
                                </Label>
                                {form.data.conditions.map(
                                    (condition, index) => (
                                        <div
                                            key={index}
                                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-2"
                                        >
                                            <Select
                                                aria-label={t(
                                                    "promotions.condition_type",
                                                    "نوع الشرط",
                                                )}
                                                value={condition.type}
                                                onChange={(event) => {
                                                    const next = [
                                                        ...form.data.conditions,
                                                    ];
                                                    next[index] = {
                                                        ...condition,
                                                        type: event.target
                                                            .value,
                                                    };
                                                    form.setData(
                                                        "conditions",
                                                        next,
                                                    );
                                                }}
                                            >
                                                {condition_types.map((type) => (
                                                    <option
                                                        key={type.value}
                                                        value={type.value}
                                                    >
                                                        {type.label}
                                                    </option>
                                                ))}
                                            </Select>

                                            {condition.type ===
                                            "cart_subtotal_min" ? (
                                                <Input
                                                    type="number"
                                                    placeholder={t(
                                                        "promotions.amount",
                                                        "المبلغ",
                                                    )}
                                                    value={
                                                        condition.amount ?? ""
                                                    }
                                                    onChange={(event) => {
                                                        const next = [
                                                            ...form.data
                                                                .conditions,
                                                        ];
                                                        next[index] = {
                                                            ...condition,
                                                            amount: event.target
                                                                .value,
                                                        };
                                                        form.setData(
                                                            "conditions",
                                                            next,
                                                        );
                                                    }}
                                                />
                                            ) : (
                                                <Input
                                                    type="number"
                                                    placeholder={t(
                                                        "common.quantity",
                                                        "الكمية",
                                                    )}
                                                    value={
                                                        condition.quantity ===
                                                        null
                                                            ? ""
                                                            : String(
                                                                  condition.quantity,
                                                              )
                                                    }
                                                    onChange={(event) => {
                                                        const next = [
                                                            ...form.data
                                                                .conditions,
                                                        ];
                                                        next[index] = {
                                                            ...condition,
                                                            quantity: Number(
                                                                event.target
                                                                    .value,
                                                            ),
                                                        };
                                                        form.setData(
                                                            "conditions",
                                                            next,
                                                        );
                                                    }}
                                                />
                                            )}
                                        </div>
                                    ),
                                )}
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        form.setData("conditions", [
                                            ...form.data.conditions,
                                            emptyCondition(),
                                        ])
                                    }
                                >
                                    {t("promotions.add_condition", "إضافة شرط")}
                                </Button>
                                {form.errors.conditions ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.conditions}
                                    </p>
                                ) : null}
                            </div>

                            <div className="space-y-3">
                                <Label>
                                    {t("promotions.rewards", "المكافآت")}
                                </Label>
                                {form.data.rewards.map((reward, index) => (
                                    <div
                                        key={index}
                                        className="space-y-2 rounded-md border p-3"
                                    >
                                        <Select
                                            aria-label={t(
                                                "promotions.reward_type",
                                                "نوع المكافأة",
                                            )}
                                            value={reward.type}
                                            onChange={(event) => {
                                                const next = [
                                                    ...form.data.rewards,
                                                ];
                                                next[index] = {
                                                    ...reward,
                                                    type: event.target.value,
                                                };
                                                form.setData("rewards", next);
                                            }}
                                        >
                                            {/*
                                             * Types the CHOSEN storefronts cannot deliver are still
                                             * OFFERED, and disabled only when no chosen storefront can
                                             * take them: an admin who cannot find "percentage discount"
                                             * will ask whether it exists; one who sees it greyed out
                                             * with the storefronts named has their answer.
                                             */}
                                            {reward_types.map((type) => (
                                                <option
                                                    key={type.value}
                                                    value={type.value}
                                                    disabled={
                                                        blockedStorefronts(type)
                                                            .length > 0 &&
                                                        liveStorefronts(type)
                                                            .length === 0
                                                    }
                                                >
                                                    {type.label}
                                                    {blockedStorefronts(type)
                                                        .length > 0
                                                        ? t(
                                                              "promotions.not_live_on",
                                                              " — لا يعمل على: :names",
                                                              {
                                                                  names: blockedStorefronts(
                                                                      type,
                                                                  )
                                                                      .map(
                                                                          (s) =>
                                                                              s.name,
                                                                      )
                                                                      .join(
                                                                          t(
                                                                              "common.list_separator",
                                                                              "، ",
                                                                          ),
                                                                      ),
                                                              },
                                                          )
                                                        : ""}
                                                </option>
                                            ))}
                                        </Select>

                                        {(() => {
                                            const option = reward_types.find(
                                                (candidate) =>
                                                    candidate.value ===
                                                    reward.type,
                                            );
                                            const blocked = option
                                                ? blockedStorefronts(option)
                                                : [];

                                            return blocked.length > 0 ? (
                                                <p className="text-xs text-destructive">
                                                    {t(
                                                        "promotions.reward_blocked_on",
                                                        "هذه المكافأة تغيّر المبلغ المستحق ولا تعمل على: :names. استبعد هذه المتاجر من القاعدة، أو فعّل عرض الخصومات في إعداداتها.",
                                                        {
                                                            names: blocked
                                                                .map(
                                                                    (s) =>
                                                                        s.name,
                                                                )
                                                                .join(
                                                                    t(
                                                                        "common.list_separator",
                                                                        "، ",
                                                                    ),
                                                                ),
                                                        },
                                                    )}
                                                </p>
                                            ) : null;
                                        })()}

                                        {isMoneyType(reward.type) ? (
                                            /*
                                             * A money reward has no gift and no quantity — only a
                                             * value, and `free_shipping` has not even got that: it
                                             * waives whatever the cart's shipping happens to be.
                                             */
                                            reward.type === "free_shipping" ? (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        "promotions.free_shipping_hint",
                                                        "يُلغي تكلفة الشحن مهما كانت، فلا يحتاج مبلغًا.",
                                                    )}
                                                </p>
                                            ) : (
                                                <div className="space-y-1">
                                                    <Label>
                                                        {reward.type ===
                                                        "percent_discount"
                                                            ? t(
                                                                  "promotions.percent_amount",
                                                                  "النسبة (%)",
                                                              )
                                                            : t(
                                                                  "promotions.fixed_amount",
                                                                  "المبلغ (جنيه)",
                                                              )}
                                                    </Label>
                                                    <Input
                                                        type="number"
                                                        step="0.01"
                                                        min="0"
                                                        max={
                                                            reward.type ===
                                                            "percent_discount"
                                                                ? "100"
                                                                : undefined
                                                        }
                                                        value={
                                                            reward.amount ?? ""
                                                        }
                                                        onChange={(event) => {
                                                            const next = [
                                                                ...form.data
                                                                    .rewards,
                                                            ];
                                                            next[index] = {
                                                                ...reward,
                                                                amount:
                                                                    event.target
                                                                        .value ===
                                                                    ""
                                                                        ? null
                                                                        : event
                                                                              .target
                                                                              .value,
                                                            };
                                                            form.setData(
                                                                "rewards",
                                                                next,
                                                            );
                                                        }}
                                                    />
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            "promotions.discount_clamp_hint",
                                                            "الخصم لا يتجاوز قيمة السلة: عرض أكبر من الطلب يجعله مجانيًا، ولا يتحول إلى مبلغ مُعاد.",
                                                        )}
                                                    </p>
                                                </div>
                                            )
                                        ) : reward.product ? (
                                            <div className="flex items-center justify-between rounded bg-muted p-2 text-sm">
                                                <span>
                                                    {reward.product.title}
                                                    <span
                                                        className="block text-xs text-muted-foreground"
                                                        dir="ltr"
                                                    >
                                                        express{" "}
                                                        {
                                                            reward.product
                                                                .stock_express
                                                        }{" "}
                                                        / market{" "}
                                                        {
                                                            reward.product
                                                                .stock_market
                                                        }
                                                    </span>
                                                </span>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        const next = [
                                                            ...form.data
                                                                .rewards,
                                                        ];
                                                        next[index] = {
                                                            ...reward,
                                                            product_id: null,
                                                            product: null,
                                                        };
                                                        form.setData(
                                                            "rewards",
                                                            next,
                                                        );
                                                    }}
                                                >
                                                    {t(
                                                        "promotions.change_product",
                                                        "تغيير",
                                                    )}
                                                </Button>
                                            </div>
                                        ) : (
                                            <ProductSearch
                                                storefrontId={storefrontId}
                                                label={t(
                                                    "promotions.gift",
                                                    "الهدية",
                                                )}
                                                onPick={(hit) => {
                                                    const next = [
                                                        ...form.data.rewards,
                                                    ];
                                                    next[index] = {
                                                        ...reward,
                                                        product_id: hit.id,
                                                        product: {
                                                            id: hit.id,
                                                            title: hit.title,
                                                            wa_code:
                                                                hit.wa_code,
                                                            stock_express:
                                                                hit.stock_express,
                                                            stock_market:
                                                                hit.stock_market,
                                                        },
                                                    };
                                                    form.setData(
                                                        "rewards",
                                                        next,
                                                    );
                                                }}
                                            />
                                        )}

                                        {/* A discount has no quantity; showing the box would invite
                                            an operator to set one that nothing reads. */}
                                        <div
                                            className="space-y-1"
                                            hidden={isMoneyType(reward.type)}
                                        >
                                            <Label>
                                                {t(
                                                    "promotions.reward_quantity",
                                                    "الكمية (حتى :max)",
                                                    {
                                                        max: max_reward_quantity,
                                                    },
                                                )}
                                            </Label>
                                            <Input
                                                type="number"
                                                value={String(reward.quantity)}
                                                onChange={(event) => {
                                                    const next = [
                                                        ...form.data.rewards,
                                                    ];
                                                    next[index] = {
                                                        ...reward,
                                                        quantity: Number(
                                                            event.target.value,
                                                        ),
                                                    };
                                                    form.setData(
                                                        "rewards",
                                                        next,
                                                    );
                                                }}
                                            />
                                        </div>
                                    </div>
                                ))}
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        form.setData("rewards", [
                                            ...form.data.rewards,
                                            emptyReward(),
                                        ])
                                    }
                                >
                                    {t("promotions.add_reward", "إضافة مكافأة")}
                                </Button>
                                {form.errors.rewards ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.rewards}
                                    </p>
                                ) : null}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* ── M1u: the coupon code, the items it is about, the limits ─────────────── */}
                <CouponFields
                    data={form.data}
                    errors={form.errors as Partial<Record<string, string>>}
                    setField={<K extends keyof CouponData>(key: K, value: CouponData[K]) =>
                        form.setData(key, value as never)
                    }
                    options={scope_options}
                    storefronts={form.data.storefronts}
                    redemptions={rule?.redemptions}
                    productLabels={productLabels}
                    onProductLabel={(id, title) => setProductLabels((labels) => ({ ...labels, [String(id)]: title }))}
                    productPicker={(onPick) => (
                        <ProductSearch
                            storefrontId={storefrontId}
                            label={t("promotions.exclude_products", "أو منتجات بعينها لا يُخصم منها")}
                            onPick={(hit) => onPick(hit.id, hit.title)}
                        />
                    )}
                />
                </details>

                {/* ── THE SAMPLE CART: both outcomes, before saving ────────────────────────── */}
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t(
                                "promotions.sample_cart_title",
                                "جرّب العرض على سلة حقيقية",
                            )}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <p className="text-sm text-muted-foreground">
                            {t(
                                "promotions.sample_cart_intro",
                                "العرض قرار مخزون قبل أن يكون قرار سعر.",
                            )}
                        </p>

                        <ProductSearch
                            storefrontId={storefrontId}
                            label={t(
                                "promotions.add_to_sample_cart",
                                "أضف منتجًا إلى السلة التجريبية",
                            )}
                            onPick={(hit) =>
                                setSample((lines) => [
                                    ...lines,
                                    { product: hit, quantity: 1 },
                                ])
                            }
                        />

                        {sample.length > 0 ? (
                            <ul className="divide-y rounded-md border">
                                {sample.map((line, index) => (
                                    <li
                                        key={`${line.product.id}-${index}`}
                                        className="flex items-center gap-3 p-2"
                                    >
                                        <span className="flex-1 text-sm">
                                            {line.product.title}
                                        </span>
                                        <Input
                                            type="number"
                                            min={1}
                                            max={99}
                                            className="w-20"
                                            aria-label={t("promotions.test_quantity", "الكمية")}
                                            value={String(line.quantity)}
                                            onChange={(event) =>
                                                setSample((lines) =>
                                                    lines.map((l, i) =>
                                                        i === index
                                                            ? { ...l, quantity: testQuantity(event.target.value) }
                                                            : l,
                                                    ),
                                                )
                                            }
                                        />
                                        <span
                                            className="text-xs text-muted-foreground"
                                            dir="ltr"
                                        >
                                            {line.product.price} EGP
                                        </span>
                                        {(() => {
                                            const off = preview?.line_discounts?.find((d) => d.index === index)?.amount ?? 0;
                                            return off > 0 ? (
                                                <span className="text-xs text-success" dir="ltr">−{off} EGP</span>
                                            ) : null;
                                        })()}
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setSample((lines) =>
                                                    lines.filter(
                                                        (_, i) => i !== index,
                                                    ),
                                                )
                                            }
                                        >
                                            {t("common.remove", "إزالة")}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : null}

                        <div className="flex flex-wrap items-end gap-3">
                            <div className="space-y-1">
                                <Label>
                                    {t(
                                        "promotions.payment_method",
                                        "طريقة الدفع",
                                    )}
                                </Label>
                                <Select
                                    value={method}
                                    onChange={(event) =>
                                        setMethod(event.target.value)
                                    }
                                >
                                    <option value="cash">
                                        {t(
                                            "promotions.method_cash",
                                            "الدفع عند الاستلام",
                                        )}
                                    </option>
                                    <option value="paymob">
                                        {t("promotions.method_card", "بطاقة")}
                                    </option>
                                    <option value="whatsapp">
                                        {t(
                                            "promotions.method_whatsapp",
                                            "واتساب",
                                        )}
                                    </option>
                                </Select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="preview-phone">
                                    {t("promotions.preview_phone", "رقم هاتف (لعرض أول طلب)")}
                                </Label>
                                <Input id="preview-phone" dir="ltr" inputMode="tel" className="w-44" value={phone} onChange={(event) => setPhone(event.target.value)} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="preview-account">
                                    {t("promotions.test_account", "أو بريد حساب العميل (اختياري)")}
                                </Label>
                                <Input id="preview-account" dir="ltr" type="email" className="w-56" value={account} onChange={(event) => setAccount(event.target.value)} />
                            </div>
                            <Button
                                type="button"
                                onClick={() => void runPreview()}
                                disabled={previewing || (sample.length === 0 && skus.trim() === "")}
                            >
                                {previewing
                                    ? t("promotions.trying", "جاري التجربة…")
                                    : t("promotions.try", "جرّب")}
                            </Button>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="preview-skus">
                                {t("promotions.test_skus", "أو الصق أكواد SKU، كودًا في كل سطر (مثل ‎AR11015 x2‎)")}
                            </Label>
                            <textarea
                                id="preview-skus"
                                dir="ltr"
                                rows={3}
                                className="w-full max-w-md rounded-md border bg-background px-3 py-2 text-sm"
                                value={skus}
                                onChange={(event) => setSkus(event.target.value)}
                            />
                        </div>

                        {answer !== null && !answer.ok ? (
                            <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm" role="alert">
                                <p className="font-medium">{t("promotions.test_refused", "لا يمكن تجربة العرض بعد:")}</p>
                                <ul className="list-disc ps-5">
                                    {Object.values(answer.errors).flat().map((message: string, index) => (
                                        <li key={index}>{message}</li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}

                        {answer !== null && (answer.unknown_skus ?? []).length > 0 ? (
                            <div className="rounded-md border p-3 text-sm" role="status">
                                <p className="font-medium">{t("promotions.test_unknown_skus", "هذه الأكواد لم تدخل السلة التجريبية:")}</p>
                                <ul className="list-disc ps-5">
                                    {(answer.unknown_skus ?? []).map((u, index) => (
                                        <li key={index}>
                                            <Ltr>{u.sku}</Ltr>{" — "}
                                            {u.reason === "not_on_shop"
                                                ? t("promotions.test_sku_not_on_shop", "المنتج غير معروض في هذا المتجر")
                                                : u.reason === "too_many"
                                                  ? t("promotions.test_sku_too_many", "أكثر من 50 سطرًا؛ جرّب على دفعات")
                                                  : t("promotions.test_sku_not_found", "لا يوجد منتج بهذا الكود")}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}

                        {preview !== null ? (
                            <div className="rounded-md border bg-muted/30 p-3 text-sm" role="status">
                                <p className="font-medium">
                                    {preview.winner === "other_rule"
                                        ? t("promotions.test_other_wins", "عرض آخر يفوز على هذه السلة، فلا يُطبَّق هذا العرض.")
                                        : preview.applies
                                          ? t("promotions.test_applies", "ينطبق: يدفع العميل :total ج.م بدل :before ج.م (خصم :discount ج.م).", {
                                                total: preview.customer.total,
                                                before: preview.customer.total_before,
                                                discount: preview.customer.discount,
                                            })
                                          : t("promotions.test_not_applies", "لا ينطبق على هذه السلة: يدفع العميل :total ج.م.", { total: preview.customer.total })}
                                </p>
                                {preview.coupon && !preview.applies ? (
                                    <p>
                                        {t("promotions.test_why", "السبب كما يقرؤه العميل:")}{" "}
                                        {locale === "en" ? <Ltr>{preview.coupon.messages.en}</Ltr> : <bdi dir="rtl">{preview.coupon.messages.ar}</bdi>}
                                    </p>
                                ) : null}
                                {(preview.sku_lines ?? []).length > 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        {t("promotions.test_sku_lines", "من الأكواد الملصقة:")}{" "}
                                        {(preview.sku_lines ?? []).map((l) => `${l.title} × ${l.quantity}`).join(t("common.list_separator", "، "))}
                                    </p>
                                ) : null}
                                {preview.account && !preview.account.found ? (
                                    <p className="text-xs text-muted-foreground">
                                        {t("promotions.test_account_unknown", "لا يوجد حساب بهذا البريد؛ جُرّبت السلة كعميل زائر بهذا البريد.")}
                                    </p>
                                ) : null}
                            </div>
                        ) : null}

                        {preview !== null && preview.coupon ? (
                            <div className="rounded-md border bg-muted/30 p-3 text-sm" role="status">
                                <p className="text-xs text-muted-foreground">{t("promotions.preview_coupon", "ما يقرؤه العميل عن الكود:")}</p>
                                <p lang="ar"><bdi dir="rtl">{preview.coupon.messages.ar}</bdi></p>
                                <p lang="en"><Ltr>{preview.coupon.messages.en}</Ltr></p>
                            </div>
                        ) : null}

                        {preview !== null ? (
                            <div className="grid gap-4 sm:grid-cols-2">
                                {/* HALF ONE: what the customer pays. */}
                                <div className="space-y-2 rounded-md border p-3">
                                    <h3 className="text-sm font-semibold">
                                        {t(
                                            "promotions.customer_pays",
                                            "ما يدفعه العميل",
                                        )}
                                    </h3>
                                    <dl className="space-y-1 text-sm">
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    "promotions.subtotal",
                                                    "المجموع",
                                                )}
                                            </dt>
                                            <dd>
                                                <Ltr>
                                                    {preview.customer.subtotal}{" "}
                                                    EGP
                                                </Ltr>
                                            </dd>
                                        </div>
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    "promotions.shipping",
                                                    "الشحن",
                                                )}
                                            </dt>
                                            <dd>
                                                <Ltr>
                                                    {preview.customer.shipping}{" "}
                                                    EGP
                                                </Ltr>
                                            </dd>
                                        </div>
                                        {preview.customer.discount > 0 ? (
                                            <div className="flex justify-between text-success">
                                                <dt>
                                                    {preview.customer
                                                        .free_shipping
                                                        ? t(
                                                              "promotions.discount_shipping",
                                                              "خصم (شحن مجاني)",
                                                          )
                                                        : t(
                                                              "promotions.discount",
                                                              "الخصم",
                                                          )}
                                                </dt>
                                                <dd>
                                                    <Ltr>
                                                        −
                                                        {
                                                            preview.customer
                                                                .discount
                                                        }{" "}
                                                        EGP
                                                    </Ltr>
                                                </dd>
                                            </div>
                                        ) : null}
                                        <div className="flex justify-between font-semibold">
                                            <dt>
                                                {t("common.total", "الإجمالي")}
                                            </dt>
                                            <dd>
                                                <Ltr>
                                                    {preview.customer.total} EGP
                                                </Ltr>
                                            </dd>
                                        </div>
                                    </dl>
                                    {preview.customer.total_unchanged ? (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                "promotions.total_unchanged",
                                                "الإجمالي لا يتغيّر بالعرض: الهدية مجانية، ولذلك لا يفشل الدفع.",
                                            )}
                                        </p>
                                    ) : (
                                        /*
                                         * The sentence an admin needs before they trust a discount:
                                         * the shop charges the lower number, and the storefront has
                                         * to be one that SHOWS it — otherwise the customer is
                                         * quoted one figure and billed another.
                                         */
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                "promotions.total_reduced",
                                                "العميل يُحاسب على :total بدلًا من :before. لا يظهر هذا الخصم إلا على متجر تعرض واجهته العروض.",
                                                {
                                                    total: preview.customer
                                                        .total,
                                                    before: preview.customer
                                                        .total_before,
                                                },
                                            )}
                                        </p>
                                    )}
                                </div>

                                {/* HALF TWO: what leaves the shop. The half usually omitted. */}
                                <div className="space-y-2 rounded-md border p-3">
                                    <h3 className="text-sm font-semibold">
                                        {t(
                                            "promotions.stock_leaving",
                                            "ما يخرج من المخزون",
                                        )}
                                    </h3>
                                    {preview.applies &&
                                    preview.stock.length > 0 ? (
                                        <ul className="space-y-2 text-sm">
                                            {preview.stock.map((row, index) => (
                                                <li
                                                    key={index}
                                                    className="space-y-0.5"
                                                >
                                                    <div>
                                                        {row.title} ×{" "}
                                                        {row.quantity}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        <Ltr>
                                                            {bucketLabel(t, row.bucket)}:{" "}
                                                            {row.stock_before} →{" "}
                                                            {row.stock_after}{" "}
                                                            {t(
                                                                "promotions.per_order",
                                                                "(لكل طلب)",
                                                            )}
                                                        </Ltr>
                                                    </div>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                "promotions.does_not_apply",
                                                "لا شيء — العرض لا ينطبق على هذه السلة.",
                                            )}
                                        </p>
                                    )}

                                    {preview.winner === "other_rule" ? (
                                        <p className="text-xs text-destructive">
                                            {t(
                                                "promotions.other_rule_won",
                                                "قاعدة أخرى ذات أولوية أعلى هي التي طُبِّقت على هذه السلة، وليست القاعدة التي تحرّرها.",
                                            )}
                                        </p>
                                    ) : null}

                                    {preview.skipped.map((skip) => (
                                        <p
                                            key={skip.id}
                                            className="text-xs text-destructive"
                                        >
                                            «{skip.name}»: {skip.label}
                                        </p>
                                    ))}
                                </div>
                            </div>
                        ) : null}
                    </CardContent>
                </Card>
            </div>
        </ManageLayout>
    );
}
