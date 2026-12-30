'use client'
import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import Link from '@/src/Components/LocaleLink'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import {
  FiX,
  FiMinus,
  FiPlus,
  FiShoppingBag,
  FiLock,
  FiRefreshCw,
  FiCheck,
  FiChevronDown,
} from 'react-icons/fi'
import { useCards, useCardsOf, useRelated } from '../../Hooks/queries/useListing'
import { useOffers } from '../../Hooks/queries/useOffers'
import { trackViewCart } from '../../scripts/pixels'
import { useUIStore } from '../../Store/uiStore'
import { useAuthStore } from '../../Store/authStore'
import { useShippingStore } from '../../Store/shippingStore'
import { useShippingPrices } from '../../Hooks/useShippingPrices'
import useCart, { getItemKey } from '../../Hooks/useCart'
import useFreeShipping from '../../Hooks/useFreeShipping'
import usePromotion from '../../Hooks/usePromotion'
import CouponBox from '../../Components/Cart/CouponBox'
import { discountLabel, payable, rewardTitle } from '../../lib/coupon'
import { shippingCharged } from '../../lib/freeShipping'
import { cartStore } from '../../Store/cartStore'
import useCartAddons, { cartSignature } from '../../Hooks/useCartAddons'
import CartAddons, { AddonLines } from '../../Components/Cart/CartAddons'
import CartGift, { GiftLine } from '../../Components/Gifts/CartGift'
import { payableWithAddons } from '../../lib/cartAddons'
import { restoreFromLink, withoutRestore } from '../../lib/cartRestore'
import ProductSlider from '../../Components/Product/ProductSlider'
import { trustSignals } from '../../config/trust.config'
import { getImageUrl, handleImgError, PLACEHOLDER_IMG } from '../../utils/imageUrl'
import { productUrl, offerUrl } from '../../utils/productUrl'
import PaymentBadges from '../../Components/Promo/PaymentBadges'
import usePickup from '../../Hooks/queries/usePickup'
import { storeNames } from '../../lib/pickup'
import './Cart.css'
import { finishBackground } from '../../utils/finish'

/*
 * What v2 says about THIS LINE wins over what the product card says about the PRODUCT (slice 3, 2026-10-21).
 * The card's stock is the product's; the line's `available` is its own bucket's — and for a variant it is
 * that size's, which the card cannot know. A line the server has not answered for yet (an optimistic row
 * whose sync is in flight, `server` unset) still reads the card, exactly as the page always did.
 */
const OUT = new Set(['unavailable', 'variant_unavailable', 'variant_required'])

const lineState = (item, d, qty) => {
  const unit = Number(item.piece_price)
  if (item.server) {
    const available = Number(item.available ?? 0)
    const soldOut = OUT.has(item.problem)
    return {
      soldOut,
      needsChoice: item.problem === 'variant_required',
      short: !soldOut && item.problem === 'insufficient_stock',
      available,
      max: soldOut ? 0 : available > 0 ? Math.min(99, available) : 0,
      priceChanged: !soldOut && item.seen_price != null && Math.abs(Number(item.seen_price) - unit) > 0.01,
      was: item.seen_price,
    }
  }
  const soldOut = !!d.entity && d.stock <= 0
  const currentPrice = d.sale > 0 && d.sale < d.selling ? d.sale : d.selling
  return {
    soldOut,
    needsChoice: false,
    short: !!d.entity && d.stock > 0 && d.stock < qty,
    available: d.stock,
    max: d.stock > 0 ? d.stock : d.entity ? 0 : 99,
    priceChanged: !soldOut && !!d.entity && currentPrice > 0 && Math.abs(currentPrice - unit) > 0.01,
    was: null,
  }
}

// ── Cart item ──────────────────────────────────────────────────────────────
const CartItem = memo(function CartItem({
  item,
  d,
  isRTL,
  t,
  fmt,
  currency,
  onQty,
  onRemove,
  navigate,
}) {
  const key = getItemKey(item)
  const [qty, setQty] = useState(item.quantity)
  // Keep local qty in sync when the store quantity changes — intentional.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => setQty(item.quantity), [item.quantity])

  // Debounce the store/network sync; the local number updates instantly.
  useEffect(() => {
    if (qty === item.quantity) return
    const id = setTimeout(() => onQty(key, qty), 300)
    return () => clearTimeout(id)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [qty])

  const unit = Number(item.piece_price)
  const orig = d.selling
  const hasSale = orig > unit + 0.01
  const { soldOut: unavailable, needsChoice, short: lowStock, available, max, priceChanged, was } = lineState(item, d, qty)
  // the size or colour this line is — two sizes of one shirt are two lines, and this is what tells them apart
  const label = item.variant?.label || ''
  const lineTotal = unit * qty

  return (
    <div className={`wz-cart-item${unavailable ? ' is-unavailable' : ''}`}>
      <button
        className="wz-cart-item-remove"
        onClick={() => onRemove(item)}
        aria-label={t('Remove', 'حذف')}
        title={t('Remove', 'حذف')}
      >
        <FiX />
      </button>

      <button className="wz-cart-item-img" onClick={() => navigate(d.url)} aria-label={d.name}>
        <img src={d.image} alt={d.name} width="100" height="100" loading="lazy" onError={handleImgError} />
      </button>

      <div className="wz-cart-item-info">
        {d.brand && <p className="wz-cart-item-brand">{d.brand}</p>}
        <button className="wz-cart-item-name" onClick={() => navigate(d.url)}>
          {d.name}
        </button>

        <div className="wz-cart-item-variant">
          {label && <span className="wz-cart-variant-label">{label}</span>}
          {item.type_stock && (
            <span className={`wz-cart-stock wz-cart-stock--${unavailable ? 'out' : item.type_stock === 'Express' ? 'express' : 'market'}`}>
              <span className="wz-cart-stock-dot" />
              {unavailable
                ? t('Unavailable', 'غير متوفر')
                : item.type_stock === 'Express'
                  ? t('Express', 'إكسبريس')
                  : t('Market', 'ماركت')}
            </span>
          )}
          {item.color_band && (
            <span className="wz-cart-swatch" style={{ background: finishBackground(item.color_band) }} title={t('Band', 'السوار')} />
          )}
          {item.color_dial && (
            <span className="wz-cart-swatch" style={{ background: finishBackground(item.color_dial) }} title={t('Dial', 'الميناء')} />
          )}
        </div>

        {/* an unavailable line has no price on v2 (the server does not price what it cannot sell): none shown */}
        {!unavailable && (
          <div className="wz-cart-item-price">
            <span className="wz-cart-unit">
              {fmt(unit)} {currency}
            </span>
            {hasSale && (
              <span className="wz-cart-unit-orig">
                {fmt(orig)} {currency}
              </span>
            )}
          </div>
        )}

        {lowStock && (
          <p className="wz-cart-warn-text">
            {available > 0
              ? isRTL ? `باقي ${available} فقط` : `Only ${available} left`
              : t('Not enough stock for this quantity', 'الكمية المطلوبة غير متوفرة في المخزون')}
          </p>
        )}
        {priceChanged && !unavailable && (
          <p className="wz-cart-warn-text">
            {was != null
              ? isRTL ? `تم تحديث السعر — كان ${fmt(was)} ${currency}` : `Price updated — was ${fmt(was)} ${currency}`
              : t('Price updated', 'تم تحديث السعر')}
          </p>
        )}
        {needsChoice ? (
          <p className="wz-cart-warn-text">{t('Choose a size or colour on the product page', 'اختر المقاس أو اللون من صفحة المنتج')}</p>
        ) : (
          unavailable && <p className="wz-cart-warn-text">{t('This item is unavailable', 'هذا المنتج غير متوفر')}</p>
        )}

      </div>

      <div className="wz-cart-item-side">
        <div className="wz-cart-qty">
          <button onClick={() => setQty((q) => Math.max(1, q - 1))} disabled={qty <= 1 || unavailable} aria-label={t('Decrease', 'تقليل')}>
            <FiMinus />
          </button>
          <span>{qty}</span>
          <button
            onClick={() => setQty((q) => Math.min(max, q + 1))}
            disabled={unavailable || qty >= max}
            aria-label={t('Increase', 'زيادة')}
          >
            <FiPlus />
          </button>
        </div>
        <div className="wz-cart-line-total">
          {unavailable ? '—' : `${fmt(lineTotal)} ${currency}`}
        </div>
      </div>
    </div>
  )
})

// ── Page ───────────────────────────────────────────────────────────────────
function Cart({ initialPickup = null }) {
  // pick up in store (click & collect, 2026-11-14): offered under Checkout while no governorate is chosen
  const pickup = usePickup(initialPickup)
  // Server data from TanStack Query; shipping selection from Zustand + the derived
  // city-price list from the query.
  const shippingPrices = useShippingPrices()
  const shippingid = useShippingStore((s) => s.shippingid)
  const setShippingid = useShippingStore((s) => s.setShippingid)
  const setShipping = useShippingStore((s) => s.setShipping)
  const setShippingName = useShippingStore((s) => s.setShippingName)
  const { data: offers = [] } = useOffers()
  const language = useUIStore((s) => s.language)
  const isRTL = language === 'ar'
  const t = (en, ar) => (isRTL ? ar : en)
  const router = useRouter()
  // Keep the `navigate(url)` call-sites (incl. the memoized CartItem prop) intact
  // by wrapping router.push — stable identity so CartItem's memo isn't broken.
  const navigate = useCallback((to) => router.push(to), [router])
  const { userId } = useAuthStore()
  // the abandoned-cart e-mail's button (2026-11-24): its signed link brings a guest's cart back on this browser, then
  // leaves the address clean
  useEffect(() => {
    if (typeof window === 'undefined' || !new URLSearchParams(window.location.search).has('restore')) return
    const loggedIn = !!useAuthStore.getState().userId
    restoreFromLink(window.location.search, { loggedIn }).then((switched) => {
      if (switched) cartStore.fetchCart()
      window.history.replaceState(null, '', window.location.pathname + withoutRestore(window.location.search))
    })
  }, [])
  const { cart, updateQuantity, removeItem, undoRemove, validateCart, reconcile, lastRemoved, warnings } = useCart()
  // Only THIS cart's products, by id (C-1 stage 4) — the page used to embed the whole catalogue to
  // look up its own lines.
  const { data: cardsPayload, isError: cardsError } = useCards((cart?.cart_item || []).map((i) => i.product_id))
  const products = useCardsOf(cardsPayload, language)

  const [processing, setProcessing] = useState(false)
  const [warnDismissed, setWarnDismissed] = useState(false)
  // Why the last checkout tap did not proceed — shown right above the button (2026-09-28).
  // null | { kind: 'invalid', lines: [{ name, reason }] } | { kind: 'error' } | { kind: 'lost' }
  const [checkoutBlock, setCheckoutBlock] = useState(null)

  const items = cart?.cart_item || []
  const list = products || []
  const offerList = offers || []
  // Waiting only for cards that were actually asked for: a cart of offer lines alone asks for none
  // (it used to wait on the whole catalogue, which always came).
  const loading = items.some((i) => i.product_id) && cardsPayload === undefined && !cardsError

  /*
   * Validate against the live catalogue when the cart opens.
   *
   * It runs on the first render that HAS lines, not on mount: the cart hydrates from the tab's own copy
   * after mount, so a `[]` effect saw an empty list and never ran — the gate simply did not fire on a page
   * load. Harmless while compat stored this browser's own prices, because the two could not disagree. On
   * v2 the server prices the cart itself, so this read is what makes the money on screen the money core
   * will charge, and it has to happen.
   *
   * The ref keeps it to ONE read per visit, which is what the `[]` was for.
   */
  const validatedOnce = useRef(false)
  useEffect(() => {
    if (!items.length || validatedOnce.current) return
    validatedOnce.current = true
    validateCart()
  }, [items.length, validateCart])

  const resolve = useCallback(
    (item) => {
      if (item.product_id) {
        const p = list.find((x) => x.id === item.product_id)
        return {
          entity: p,
          name: p?.name || p?.product_title || '',
          brand: typeof p?.brand === 'string' ? p.brand : p?.brand_name || '',
          image: getImageUrl(p?.image) || PLACEHOLDER_IMG,
          url: p ? productUrl(p) : '/listing',
          stock: item.type_stock === 'Express' ? Number(p?.stock || 0) : Number(p?.market_stock || 0),
          selling: Number(p?.selling_price || 0),
          sale: Number(p?.sale_price_after_discount || 0),
        }
      }
      const o = offerList.find((x) => String(x.id) === String(item.offer_id))
      return {
        entity: o,
        name: o ? (isRTL ? o.offer_name_ar : o.offer_name_en) : '',
        brand: '',
        image: getImageUrl(o?.image) || PLACEHOLDER_IMG,
        url: o ? offerUrl(o) : '/offers',
        stock: Number(o?.stock || 0),
        selling: Number(o?.selling_price || 0),
        sale: Number(o?.sale_price_after_discount || 0),
      }
    },
    [list, offerList, isRTL],
  )

  const { subtotal, savings, anyUnavailable, itemCount } = useMemo(() => {
    let sub = 0
    let sav = 0
    let bad = false
    let count = 0
    for (const it of items) {
      const unit = Number(it.piece_price)
      count += it.quantity
      const d = resolve(it)
      // a line that cannot be bought as it stands is counted in the heading and left out of the money —
      // which is how the server's own subtotal counts, so the two cannot disagree
      if (lineState(it, d, it.quantity).soldOut) {
        bad = true
        continue
      }
      sub += unit * it.quantity
      if (d.selling > unit) sav += (d.selling - unit) * it.quantity
    }
    return { subtotal: sub, savings: sav, anyUnavailable: bad, itemCount: count }
  }, [items, resolve])

  // GA4 view_cart (2026-10-22): once per visit, when the lines are known and the money is on screen
  const viewCartFired = useRef(false)
  useEffect(() => {
    if (viewCartFired.current || loading || !items.length) return
    viewCartFired.current = true
    trackViewCart({
      value: subtotal,
      contents: items.map((it) => ({ id: it.product_id ?? it.offer_id ?? null, name: resolve(it).name, quantity: it.quantity, price: Number(it.piece_price) })),
    })
  }, [loading, items, subtotal, resolve])

  // ── Shipping: the selected governorate's cost — or free over the storefront's threshold (core's cart answer) ──
  const freeShipping = useFreeShipping(subtotal)
  const cities = shippingPrices || []
  const selectedCity = cities.find((c) => String(c.id) === String(shippingid)) || null
  const shippingCost = selectedCity ? shippingCharged(selectedCity.Price, freeShipping) : 0
  const citySelected = !!selectedCity
  // the promotions and the typed code, as core priced them in the cart answer (M1u) — shown, never computed here
  const promotion = usePromotion()
  // CART ADD-ONS (2026-11-29, src/lib/cartAddons.js): what the shop offers for a fixed price once per order, and what
  // this cart ticked - from core's cart answer. Added to the total AFTER the discount; never part of the goods.
  const addons = useCartAddons(cartSignature(items))
  const total = payableWithAddons(subtotal, promotion.discount, shippingCost, addons.total)
  const fmt = useCallback((v) => Math.round(Number(v) || 0).toLocaleString(isRTL ? 'ar-EG' : 'en-US'), [isRTL])
  const currency = isRTL ? 'ج.م' : 'EGP'

  const onCityChange = useCallback(
    (e) => {
      const id = e.target.value
      setShippingid(id)
      const c = cities.find((x) => String(x.id) === String(id))
      if (c) {
        setShipping(String(c.Price))
        setShippingName(isRTL ? c.GovernorateAr : c.GovernorateEn)
      }
    },
    [cities, setShippingid, setShipping, setShippingName, isRTL],
  )

  // ── Smart suggestions from the whole cart (lazy-rendered) ──
  // ADD-ONS chosen on the SERVER (C-1 stage 4, core's CompatRelated — the developer's rule of
  // 2026-09-29): other kinds of product that go with what is in the cart, never more of the same.
  // It needed the whole catalogue here. Asked for only once the section scrolls near.
  const [showSuggest, setShowSuggest] = useState(false)
  const { data: suggestPayload } = useRelated(
    { cart: items.map((i) => i.product_id) },
    { enabled: showSuggest },
  )
  const cartSuggestions = useCardsOf(suggestPayload, language)
  // A CALLBACK ref (C-1 stage 4): the observer is attached whenever the anchor element mounts. It
  // used to be attached by an effect keyed on the item count, which depends on render timing — once
  // the cards stopped arriving with the page, a browser check saw the suggestions never requested in
  // one run of five. Tied to the element itself, it cannot miss it.
  const suggestObserver = useRef(null)
  const suggestRef = useCallback((el) => {
    suggestObserver.current?.disconnect()
    suggestObserver.current = null
    if (!el) return
    const obs = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setShowSuggest(true)
          obs.disconnect()
        }
      },
      { rootMargin: '200px' },
    )
    obs.observe(el)
    suggestObserver.current = obs
  }, [])

  const hasWarnings = useMemo(
    () =>
      items.some((it) => {
        const s = lineState(it, resolve(it), it.quantity)
        return s.soldOut || s.short || s.priceChanged
      }),
    [items, resolve],
  )
  // An offer row v2 cannot price (`blocked` on the cart payload): the checkout refuses while one exists,
  // so the button says so here rather than on the tap. Production holds no offers; this is the honest case.
  const blockedOffers = (warnings || []).some((w) => w.reason === 'offer_in_cart')

  // Any change to the cart makes the last "why not" stale.
  const onRemove = useCallback(
    (item) => {
      setCheckoutBlock(null)
      removeItem(getItemKey(item))
    },
    [removeItem],
  )

  // Core's warning text, in the shopper's language. Core sends English sentences; the known ones
  // are translated, anything new is shown as sent rather than hidden.
  /*
   * v2 answers with a CODE per line, not a sentence (slice 3, 2026-10-21): `unavailable`,
   * `variant_required`, `variant_unavailable`, `insufficient_stock`, and `offer_in_cart` for a row v2
   * cannot price at all. compat's sentences are kept below because the merge path still speaks them, and
   * because a sentence that arrives unrecognised should still be shown rather than swallowed.
   */
  const reasonText = useCallback(
    (message) => {
      const msg = String(message || '')
      if (msg === 'insufficient_stock') return isRTL ? 'الكمية المطلوبة غير متوفرة في المخزون' : 'Not enough stock for this quantity'
      if (msg === 'unavailable') return isRTL ? 'لم يعد متوفراً' : 'No longer available'
      if (msg === 'variant_required') return isRTL ? 'اختر مقاساً أو لوناً' : 'Choose a size or colour'
      if (msg === 'variant_unavailable' || msg === 'variant_mismatch' || msg === 'variant_not_allowed')
        return isRTL ? 'هذا الاختيار لم يعد متاحاً' : 'That choice is no longer available'
      if (msg === 'offer_in_cart') return isRTL ? 'هذا العرض لا يمكن شراؤه هنا — احذفه للمتابعة' : 'This offer cannot be bought here — remove it to continue'
      const price = msg.match(/^Price changed to ([\d.]+)/i)
      if (price) return isRTL ? `تغيّر السعر إلى ${fmt(price[1])} ${currency}` : `Price changed to ${fmt(price[1])} ${currency}`
      const only = msg.match(/^Only (\d+) available/i)
      if (only) return isRTL ? `المتاح ${only[1]} فقط` : `Only ${only[1]} available`
      if (/no longer available/i.test(msg)) return isRTL ? 'لم يعد متوفراً' : 'No longer available'
      if (/exceeds available stock/i.test(msg))
        return isRTL ? 'الكمية المطلوبة غير متوفرة في المخزون' : 'Not enough stock for this quantity'
      return msg || (isRTL ? 'تعذّر تحديث هذا المنتج' : "This item couldn't be updated")
    },
    [isRTL, fmt, currency],
  )

  const onQty = useCallback(
    async (key, q) => {
      setCheckoutBlock(null)
      // The server's answer wins (fix 2): a refused quantity is rolled back by the store, and the
      // shopper is told why here instead of seeing a number the server never accepted.
      const r = await updateQuantity(key, q)
      if (r && r.ok === false) setCheckoutBlock({ kind: 'invalid', lines: [{ name: '', reason: reasonText(r.message) }] })
    },
    [updateQuantity, reasonText],
  )
  // A line's CURRENT price — the card's and the checkout's rule (sale only when 0 < sale < list).
  const priceOf = useCallback(
    (line) => {
      const d = resolve(line)
      if (!d.entity) return null
      const cur = d.sale > 0 && d.sale < d.selling ? d.sale : d.selling
      return cur > 0 ? cur : null
    },
    [resolve],
  )

  // The checkout step NEVER fails silently (2026-09-28). It used to scroll to the top and return
  // when core said the cart was not valid — core's reasons were never shown, the button just went
  // back to "CHECKOUT", on every tap. Now the reasons are shown next to the button, per line.
  // `dest`: where to go once the cart checks out — the checkout, or the checkout opened on pickup (a click passes an event)
  const goToCheckout = useCallback(async (dest) => {
    if (processing) return
    setProcessing(true)
    setCheckoutBlock(null)
    const shownLines = items.length
    // Fix 2 (2026-09-28): first make the SERVER cart match what the shopper sees, at today's
    // prices, and rebuild this page from the server's answer. An old drift — a line stored at an
    // old price, a quantity the server never accepted, a stray second row, an expired guest cart —
    // is healed here instead of blocking checkout.
    const rec = await reconcile(priceOf)
    if (rec.failed) {
      setProcessing(false)
      setCheckoutBlock({ kind: 'error' })
      return
    }
    // The page had lines and the server now holds none: never a pass (it used to validate an EMPTY
    // server cart as fine while the order was built from this page).
    if (shownLines > 0 && rec.serverLines === 0) {
      setProcessing(false)
      setCheckoutBlock({ kind: 'lost' })
      return
    }
    if (rec.refused.length) {
      const lines = rec.refused.map((f) => {
        const line = items.find((i) => getItemKey(i) === f.key)
        return { name: line ? resolve(line).name : '', reason: reasonText(f.message) }
      })
      setProcessing(false)
      setCheckoutBlock({ kind: 'invalid', lines })
      return
    }
    const res = await validateCart()
    if (res?.failed) {
      setProcessing(false)
      setCheckoutBlock({ kind: 'error' })
      return
    }
    // v2's totals call it `count`; compat called it `item_count`. Both read, so a stale answer cannot
    // look like an empty cart.
    const serverCount = Number(res?.totals?.count ?? res?.totals?.item_count ?? NaN)
    if (shownLines > 0 && res?.totals && serverCount === 0) {
      setProcessing(false)
      setCheckoutBlock({ kind: 'lost' })
      return
    }
    if (res && res.valid === false) {
      /*
       * No second request to name the lines any more. v2's warnings carry the server line id AND the
       * product id, and this tab's own items carry both too, so the name is found locally — where compat
       * needed `me/cart` fetched again purely to turn an id into a name.
       */
      const lines = (res.warnings || []).map((w) => {
        const line =
          items.find((i) => Number(i.id) === Number(w.line)) ||
          items.find((i) => Number(i.product_id) === Number(w.product_id)) ||
          null
        const available = Number(line?.available ?? 0)
        const reason =
          w.reason === 'insufficient_stock' && available > 0
            ? isRTL ? `المتاح ${available} فقط` : `Only ${available} available`
            : reasonText(w.reason ?? w.message)
        return { name: line ? resolve(line).name : '', reason }
      })
      setProcessing(false)
      setWarnDismissed(false)
      setCheckoutBlock({ kind: 'invalid', lines })
      return
    }
    setProcessing(false)
    // the prices on this page are now the prices the shopper has seen: "Price updated" clears
    cartStore.acknowledgePrices()
    navigate(typeof dest === 'string' ? dest : '/checkout')
  }, [processing, validateCart, navigate, resolve, reasonText, reconcile, priceOf, items, isRTL])

  // ── Empty ──
  if (!loading && items.length === 0) {
    return (
      <div className="wz-cartpage" dir={isRTL ? 'rtl' : 'ltr'}>
        <div className="wz-cart-empty">
          <FiShoppingBag className="wz-cart-empty-icon" />
          {/* the page's one H1 (2026-11-14, SEO Phase 1 item 8; the full cart has its own); styled exactly as before */}
          <h1>{t('Your cart is empty', 'سلة التسوق فارغة')}</h1>
          <p>{t('Discover luxury timepieces', 'اكتشف الساعات الفاخرة')}</p>
          <button className="wz-cart-checkout" onClick={() => navigate('/listing')}>
            {t('EXPLORE COLLECTION', 'تصفّح المجموعة')}
          </button>
          <Link href="/" className="wz-cart-continue">
            {t('Continue shopping', 'متابعة التسوق')}
          </Link>
        </div>
      </div>
    )
  }

  return (
    <div className="wz-cartpage" dir={isRTL ? 'rtl' : 'ltr'}>
      <div className="wz-cart-inner">
        {/* Warnings banner */}
        {hasWarnings && !warnDismissed && (
          <div className="wz-cart-banner">
            <span>⚠ {t('Some items in your cart need attention', 'بعض المنتجات في سلتك تحتاج انتباهك')}</span>
            <button onClick={() => setWarnDismissed(true)} aria-label={t('Dismiss', 'إغلاق')}>
              <FiX />
            </button>
          </div>
        )}

        <div className="wz-cart-grid">
          {/* Items */}
          <div className="wz-cart-main">
            <div className="wz-cart-head">
              <h1 className="wz-cart-title">{t('Your Cart', 'سلة التسوق')}</h1>
              <span className="wz-cart-count">
                ({itemCount} {itemCount === 1 ? t('item', 'منتج') : t('items', 'منتجات')})
              </span>
            </div>

            {loading ? (
              <div className="wz-cart-skel-list">
                {Array.from({ length: 2 }).map((_, i) => (
                  <div className="wz-cart-skel-item" key={i}>
                    <div className="wz-cart-skel-img" />
                    <div className="wz-cart-skel-lines">
                      <div className="wz-cart-skel-line w40" />
                      <div className="wz-cart-skel-line w70" />
                      <div className="wz-cart-skel-line w30" />
                    </div>
                  </div>
                ))}
              </div>
            ) : (
              items.map((item) => (
                <CartItem
                  key={getItemKey(item)}
                  item={item}
                  d={resolve(item)}
                  isRTL={isRTL}
                  t={t}
                  fmt={fmt}
                  currency={currency}
                  onQty={onQty}
                  onRemove={onRemove}
                  navigate={navigate}
                />
              ))
            )}

            {/* the shop's cart add-ons (gift wrapping and the like): one checkbox row each, under the items */}
            {/* the free perfume of the gift offer (29 Dec 2026): the link, or the one chosen */}
            {items.length > 0 ? <CartGift isRTL={isRTL} /> : null}
            {items.length > 0 ? <CartAddons addons={addons} isRTL={isRTL} money={(v) => `${fmt(v)} ${currency}`} /> : null}

            <Link href="/listing" className="wz-cart-continue wz-cart-continue--inline">
              ← {t('Continue Shopping', 'متابعة التسوق')}
            </Link>

            {/* The ways to pay this shop offers (Part 7, 2026-11-05) — the checkout's own list. Under the items, not
                in the summary: the summary is a sticky box with a height limit, and seven badges there pushed its
                last row into an inner scroll (measured at 1440x900). */}
            <PaymentBadges className="wz-cart-pay" bare note />
          </div>

          {/* Summary */}
          <aside className="wz-cart-summary-wrap">
            <div className="wz-cart-summary">
              <h2 className="wz-cart-summary-title">{t('Order Summary', 'ملخص الطلب')}</h2>

              {/* Ship-to governorate */}
              <div className="wz-cart-shipto">
                <label className="wz-cart-shipto-label" htmlFor="wz-ship-city">
                  {t('Ship to:', 'الشحن إلى:')}
                </label>
                <div className="wz-cart-select">
                  <select id="wz-ship-city" value={shippingid || ''} onChange={onCityChange}>
                    <option value="" disabled>
                      {t('Select governorate', 'اختر المحافظة')}
                    </option>
                    {cities.map((c) => (
                      <option key={c.id} value={c.id}>
                        {isRTL
                          ? `${c.GovernorateAr} — ${fmt(c.Price)} ج.م`
                          : `${c.GovernorateEn} — ${fmt(c.Price)} EGP`}
                      </option>
                    ))}
                  </select>
                  <FiChevronDown className="wz-cart-select-icon" />
                </div>
              </div>

              <div className="wz-cart-row">
                <span>{t('Subtotal', 'المجموع الفرعي')}</span>
                <span>{fmt(subtotal)} {currency}</span>
              </div>
              <div className="wz-cart-row">
                <span>{t('Shipping', 'الشحن')}</span>
                {freeShipping.free ? (
                  <span className="wz-cart-free">{t('Free', 'مجاني')}</span>
                ) : citySelected ? (
                  <span>{fmt(shippingCost)} {currency}</span>
                ) : (
                  <span>—</span>
                )}
              </div>
              {/* each ticked add-on, its own line directly under delivery (absent when none is ticked) */}
              <AddonLines lines={addons.lines} isRTL={isRTL} money={(v) => `${fmt(v)} ${currency}`} className="wz-cart-row" />

              {/* free shipping over the storefront's threshold (core's cart answer) */}
              {freeShipping.over != null ? (
                <p className={`wz-cart-freeship${freeShipping.free ? ' is-free' : ''}`}>
                  {freeShipping.free
                    ? t('This order ships free.', 'هذا الطلب يُشحن مجانًا.')
                    : t(`Add ${fmt(freeShipping.remaining)} ${currency} more for free shipping.`, `أضف منتجات بقيمة ${fmt(freeShipping.remaining)} ${currency} ليُشحن طلبك مجانًا.`)}
                </p>
              ) : null}

              {savings > 0 && (
                <div className="wz-cart-row wz-cart-savings">
                  <span>{t('You save', 'وفرت')}</span>
                  <span>
                    {fmt(savings)} {currency}
                  </span>
                </div>
              )}

              {promotion.discount > 0 ? (
                <div className="wz-cart-row wz-cart-discount">
                  <span>{discountLabel(promotion.applied, isRTL)}</span>
                  <span>−{fmt(promotion.discount)} {currency}</span>
                </div>
              ) : null}
              <GiftLine isRTL={isRTL} className="wz-cart-row wz-cart-discount wz-cart-gift" />
              {promotion.rewards.map((reward) => (
                <div className="wz-cart-row wz-cart-discount wz-cart-gift" key={`gift-${reward.product_id}`}>
                  <span>
                    {t('Gift', 'هدية')}: {rewardTitle(reward, isRTL)}
                    {reward.quantity > 1 ? ` × ${reward.quantity}` : ''}
                  </span>
                  <span>{t('Free', 'مجانًا')}</span>
                </div>
              ))}

              <CouponBox isRTL={isRTL} />

              <div className="wz-cart-divider" />

              <div className="wz-cart-row wz-cart-total">
                <span>{t('Total', 'الإجمالي')}</span>
                <span>{fmt(total)} {currency}</span>
              </div>

              {checkoutBlock && (
                <div className="wz-cart-block" role="alert">
                  {checkoutBlock.kind === 'error' ? (
                    <p className="wz-cart-block-title">
                      {t(
                        "We couldn't check your cart just now. Please try again.",
                        'تعذّر التحقق من سلتك الآن. حاول مرة أخرى.',
                      )}
                    </p>
                  ) : checkoutBlock.kind === 'lost' ? (
                    <p className="wz-cart-block-title">
                      {t(
                        "We couldn't save your cart just now. Please try again in a moment.",
                        'تعذّر حفظ سلتك الآن. حاول مرة أخرى بعد قليل.',
                      )}
                    </p>
                  ) : (
                    <>
                      <p className="wz-cart-block-title">
                        {t(
                          'Your cart changed since you added these items:',
                          'تغيّرت سلتك منذ أضفت هذه المنتجات:',
                        )}
                      </p>
                      <ul className="wz-cart-block-list">
                        {checkoutBlock.lines.map((l, i) => (
                          <li key={i}>
                            {l.name ? <strong>{l.name}</strong> : null}
                            {l.name ? ' — ' : ''}
                            {l.reason}
                          </li>
                        ))}
                      </ul>
                      <p className="wz-cart-block-hint">
                        {t(
                          'Your cart now shows what is available. Check it, then tap Checkout again.',
                          'سلتك الآن تعرض المتاح فقط. راجعها ثم اضغط إتمام الشراء مرة أخرى.',
                        )}
                      </p>
                    </>
                  )}
                </div>
              )}
              <button
                className="wz-cart-checkout"
                onClick={goToCheckout}
                disabled={processing || anyUnavailable || blockedOffers || !citySelected}
              >
                {processing ? (
                  <>
                    <span className="wz-cart-spinner" />
                    {t('Processing...', 'جارٍ المعالجة...')}
                  </>
                ) : (
                  t('CHECKOUT', 'إتمام الشراء')
                )}
              </button>
              {anyUnavailable && (
                <p className="wz-cart-select-hint">{t('Remove the unavailable items to continue', 'احذف المنتجات غير المتوفرة للمتابعة')}</p>
              )}
              {blockedOffers && (
                <p className="wz-cart-select-hint">{t('This cart holds an offer that cannot be bought here', 'تحتوي السلة على عرض لا يمكن شراؤه هنا')}</p>
              )}
              {!citySelected && (
                <p className="wz-cart-select-hint">{t('Please select your city', 'يرجى اختيار مدينتك')}</p>
              )}
              {/* pick up in store instead (click & collect, 2026-11-14): no governorate needed — checkout opens on pickup. Shown
                  whatever the governorate: Watchizer pre-selects the first one as soon as the list loads */}
              {pickup.enabled ? (
                <p className="wz-cart-pickup">
                  {t('Or ', 'أو ')}
                  <button type="button" onClick={() => goToCheckout('/checkout?fulfilment=pickup')} disabled={processing || anyUnavailable}>
                    {t('pick up in store for free', 'استلم من الفرع مجانًا')}
                  </button>
                  {' · '}
                  {storeNames(pickup, isRTL)}
                </p>
              ) : null}

              <ul className="wz-cart-trust">
                <li><FiLock /> {t('Secure checkout', 'دفع آمن')}</li>
                {/* 2026-10-19: was "Free returns within 30 days" — the policy is 4 days (14 to exchange a watch), not free */}
                <li><FiRefreshCw /> {t(trustSignals.returns.label.en, trustSignals.returns.label.ar)}</li>
                <li><FiCheck /> {t('100% authentic guarantee', 'أصالة مضمونة 100%')}</li>
              </ul>
            </div>
          </aside>
        </div>
      </div>

      {/* Smart suggestions (lazy, full-width band) */}
      <div ref={suggestRef} className="wz-cart-suggest-anchor">
        {showSuggest && cartSuggestions.length > 0 && (
          <section className="wz-cart-suggest">
            <div className="wz-cart-suggest-inner">
              <ProductSlider
                gradeproducts={cartSuggestions}
                text={{
                  title: { en: 'Complete the Look', ar: 'أكمل إطلالتك' },
                  description: { en: 'Based on your cart', ar: 'بناءً على سلتك' },
                }}
              />
            </div>
          </section>
        )}
      </div>

      {/* Undo toast */}
      {lastRemoved && (
        <div className="wz-cart-toast">
          <span>{t('Item removed.', 'تم حذف المنتج.')}</span>
          <button onClick={undoRemove}>{t('Undo', 'تراجع')}</button>
        </div>
      )}
    </div>
  )
}

export default memo(Cart)
