'use client'
import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import Link from '@/src/Components/LocaleLink'
import {
  FiCalendar,
  FiCheck,
  FiChevronDown,
  FiCreditCard,
  FiLock,
  FiMapPin,
  FiPhone,
  FiRefreshCw,
  FiShield,
  FiSmartphone,
  FiUser,
} from 'react-icons/fi'
import { usePaymentMethods } from '../../Hooks/queries/usePaymentMethods'
import { useQueryClient } from '@tanstack/react-query'
import usePickup from '../../Hooks/queries/usePickup'
import PickupTrap from '../../Components/Checkout/PickupTrap'
import CheckoutWait from '../../Components/Checkout/CheckoutWait'
import { flushSync } from 'react-dom'
import { checkoutView } from '../../lib/cartRead'
import { openPickupForm, pickupFormFields } from '../../lib/pickupForm'
import { metaIdFields } from '../../lib/metaIds'
import PickupChoice from '../../Components/Checkout/PickupChoice'
import { inLang, readyWindowFor } from '../../lib/pickup'
import { useUIStore } from '../../Store/uiStore'
import { useAuthStore } from '../../Store/authStore'
import { useShippingStore } from '../../Store/shippingStore'
import { useShippingPrices } from '../../Hooks/useShippingPrices'
import http from '../../Context/api'
import useCart from '../../Hooks/useCart'
import { cartStore } from '../../Store/cartStore'
import useFreeShipping from '../../Hooks/useFreeShipping'
import usePromotion from '../../Hooks/usePromotion'
import CouponBox from '../../Components/Cart/CouponBox'
import { discountLabel, orderCoupon, payable, promotionOf, rewardTitle, setCouponFulfilment, setCouponPhone, setStoredCoupon, storedCoupon } from '../../lib/coupon'
import { freeShippingOf, shippingCharged } from '../../lib/freeShipping'
import { handleImgError, PLACEHOLDER_IMG } from '../../utils/imageUrl'
import { STOREFRONT_CODE } from '../../lib/env'
import { v2CheckoutContact } from '../../lib/v2Cart'
import TrustSignals from '../../Components/Merchandising/TrustSignals'
import { trustSignals } from '../../config/trust.config'
import { PAYMOB_ENABLED } from '../../lib/env'
import { trackInitiateCheckout, savePendingPurchase } from '../../scripts/pixels'
import useCartAddons, { cartSignature } from '../../Hooks/useCartAddons'
import { AddonLines } from '../../Components/Cart/CartAddons'
import { GiftLine } from '../../Components/Gifts/CartGift'
import { giftOffer } from '../../lib/giftOffer'
import { cartAddons, payableWithAddons } from '../../lib/cartAddons'
import { ttclidField } from '../../lib/ttclid'
import { useOrderConfirmStore } from '../../Store/orderConfirmStore'
import PaymentBadges, { MethodBadge, usePaymentBadgeOf } from '../../Components/Promo/PaymentBadges'
import './Checkout.css'
import { INSPECT_LONG } from '../../content/inspection'

// Paymob availability comes from lib/env (NEXT_PUBLIC_PAYMOB_ENABLED), the Next
// replacement for Vite's import.meta.env.VITE_PAYMOB_ENABLED.

const isValidEgPhone = (v) => /^01\d{9}$/.test(String(v || '').trim())

// ── Online payment methods (batch 1, 2026-09-26) ──────────────────────────────
// The list comes from core (usePaymentMethods). Cash is always offered and is not driven by it;
// offline keys are skipped if a row for them exists. The icon and the one-line note are the
// storefront's, by method KEY — the label is the merchant's, from the dashboard.
const OFFLINE_KEYS = ['cod', 'whatsapp']
const METHOD_ICON = {
  card: FiCreditCard,
  bank_installment: FiCalendar,
  cagg: FiCalendar,
  valu: FiCalendar,
  wallet: FiSmartphone,
  apple_pay: FiSmartphone,
  store: FiMapPin,
}
const METHOD_NOTE = {
  // pay at the store (click & collect, 2026-11-14): offered on a pickup only
  store: ['Pay when you collect your order at the store', 'ادفع عند استلام طلبك من الفرع'],
  card: ['Visa / Mastercard / Meeza', 'فيزا / ماستركارد / ميزة'],
  wallet: ['Vodafone Cash, Orange, Etisalat and other mobile wallets', 'فودافون كاش وأورانج واتصالات وباقي المحافظ'],
  bank_installment: ['Split the amount on your bank credit card', 'قسّط المبلغ على بطاقة البنك الائتمانية'],
  cagg: ['Pay in instalments through a finance provider', 'قسّط المبلغ عبر إحدى شركات التمويل'],
  valu: ['Pay in instalments with valU', 'قسّط المبلغ مع valU'],
  apple_pay: ['Pay with Face ID or Touch ID', 'ادفع ببصمة الوجه أو الإصبع'],
}
const egp = (n) => Number(n).toLocaleString('en-US', { maximumFractionDigits: 2 })

/*
 * ON v2 SINCE SLICE 4 (2026-10-21). The order is POSTed to /api/v2/{code}/orders, which builds it from the
 * v2 CART — re-checked, re-priced, tagged with this storefront — and refuses a total that is not the
 * server's. compat's add_order took the LINES FROM THE BODY: the browser decided what was ordered. So the
 * tab's lines are pushed to the server first (`reconcile`, as the cart page does before it validates) and
 * the order is asked for with no lines in it. Core's refusal CODES are said in the shopper's language
 * (Brand Fashion's table), and a refused cart sends the shopper back to the cart, which names the line.
 *
 * What did NOT move: the payment list with its own cash row and the "Pay Online" fallback (the same
 * CheckoutMethods judges a cash row with no id and the card fallback on both APIs), the saved addresses,
 * the recovery prefill, the phone rule, InitiateCheckout, and the confirmation hand-over. A variant line
 * reaches the order as a variant line, which compat refused to sell at all (the wave 3.5 invariant).
 */
const FIELD_TEXT = {
  guest_email: ['Enter a valid email address', 'أدخل بريداً إلكترونياً صحيحاً'],
  guest_name: ['Enter your name', 'أدخل اسمك'],
  phone: ['Enter an Egyptian mobile number (01xxxxxxxxx)', 'أدخل رقم موبايل مصري (01xxxxxxxxx)'],
  address_line: ['Enter your street address', 'أدخل عنوانك بالتفصيل'],
  shipping_city_id: ['Choose your governorate', 'اختر المحافظة'],
  address_id: ['Choose one of your addresses', 'اختر أحد عناوينك'],
  pickup_store_id: ['Choose a store', 'اختر الفرع'],
}
// a v2 card's title is `{ en, ar }`; the line's own card is what names it now, never a compat card by id
const titleOf = (title, isRTL) =>
  (title && typeof title === 'object' ? title[isRTL ? 'ar' : 'en'] || title.en || title.ar : title) || '—'

// Why a method cannot take THIS order, in the shopper's language — or null when it can.
const limitReason = (m, total, t) => {
  if (m.min_total != null && total < m.min_total)
    return t(`For orders of EGP ${egp(m.min_total)} or more`, `للطلبات من ${egp(m.min_total)} ج.م فأكثر`)
  if (m.max_total != null && total > m.max_total)
    return t(`For orders of up to EGP ${egp(m.max_total)}`, `للطلبات حتى ${egp(m.max_total)} ج.م`)
  return null
}

// ── Order summary (memoized — re-renders only when the cart/shipping change,
//    not on every keystroke in the form) ────────────────────────────────────
const OrderSummary = memo(function OrderSummary({
  items,
  language,
  shippingCost,
  shippingName,
  shipsFree,
  subtotal,
  savings,
  addons,
  total,
  canSubmit,
  processing,
  onPlace,
  isRTL,
  pickupStore = null,
}) {
  const promotion = usePromotion()
  const t = (en, ar) => (isRTL ? ar : en)
  const currency = isRTL ? 'ج.م' : 'EGP'
  const fmt = (v) => Math.round(Number(v) || 0).toLocaleString(isRTL ? 'ar-EG' : 'en-US')

  const resolve = (item) => ({
    name: titleOf(item.product?.title, isRTL),
    image: item.product?.image?.src || PLACEHOLDER_IMG,
    label: item.variant?.label || '',
  })

  return (
    <aside className="wz-checkout-summary">
      <h2 className="wz-checkout-summary-title">{t('Order Summary', 'ملخص الطلب')}</h2>

      <div className="wz-checkout-items">
        {items.map((item) => {
          const d = resolve(item)
          return (
            <div className="wz-checkout-item" key={`${item.product_id || 'o'}-${item.offer_id || ''}-${item.id}`}>
              <img className="wz-checkout-item-img" src={d.image} alt={d.name} width="48" height="48" loading="lazy" onError={handleImgError} />
              <div className="wz-checkout-item-info">
                <p className="wz-checkout-item-name">{d.name}</p>
                <span className="wz-checkout-item-meta">
                  {d.label ? `${d.label} · ` : ''}{item.quantity} × {fmt(item.piece_price)} {currency}
                </span>
              </div>
              <span className="wz-checkout-item-price">
                {fmt(Number(item.piece_price) * item.quantity)} {currency}
              </span>
            </div>
          )
        })}
      </div>

      <div className="wz-checkout-line">
        <span>{t('Subtotal', 'المجموع الفرعي')}</span>
        <span className="v">{fmt(subtotal)} {currency}</span>
      </div>

      {pickupStore !== null ? (
        // a pickup (click & collect, 2026-11-14): no delivery, the store it waits at
        <div className="wz-checkout-line">
          <span>
            {t('Pick up in store', 'استلام من الفرع')}
            {pickupStore ? ` · ${pickupStore}` : ''}
          </span>
          <span className="v">{t('Free', 'مجاني')}</span>
        </div>
      ) : (
        <div className="wz-checkout-line">
          <span>
            {t('Shipping', 'الشحن')}
            {shippingName ? ` · ${shippingName}` : ''}
          </span>
          <span className="v">
            {shipsFree ? t('Free', 'مجاني') : shippingCost > 0 ? `${fmt(shippingCost)} ${currency}` : '—'}
          </span>
        </div>
      )}

      {/* each ticked cart add-on, its own line directly under delivery */}
      <AddonLines lines={addons} isRTL={isRTL} money={(v) => `${fmt(v)} ${currency}`} className="wz-checkout-line" valueClassName="v" />

      {savings > 0 && (
        <div className="wz-checkout-line is-save">
          <span>{t('You save', 'وفّرت')}</span>
          <span className="v">−{fmt(savings)} {currency}</span>
        </div>
      )}

      {promotion.discount > 0 ? (
        <div className="wz-checkout-line is-save">
          <span>{discountLabel(promotion.applied, isRTL)}</span>
          <span className="v">−{fmt(promotion.discount)} {currency}</span>
        </div>
      ) : null}
      <GiftLine isRTL={isRTL} className="wz-checkout-line is-save wz-checkout-gift" valueClassName="v" notes />
      {promotion.rewards.map((reward) => (
        <div className="wz-checkout-line is-save wz-checkout-gift" key={`gift-${reward.product_id}`}>
          <span>
            {t('Gift', 'هدية')}: {rewardTitle(reward, isRTL)}
            {reward.quantity > 1 ? ` × ${reward.quantity}` : ''}
          </span>
          <span className="v">{t('Free', 'مجانًا')}</span>
        </div>
      ))}

      <CouponBox isRTL={isRTL} />

      <div className="wz-checkout-divider" />

      <div className="wz-checkout-total">
        <span className="wz-checkout-total-label">{t('Total', 'الإجمالي')}</span>
        <span className="wz-checkout-total-val">
          <small>{currency}</small>
          {fmt(total)}
        </span>
      </div>

      <button
        type="button"
        className="wz-checkout-place"
        disabled={!canSubmit || processing}
        onClick={onPlace}
      >
        {processing ? (
          <>
            <span className="wz-checkout-spinner" />
            {t('PROCESSING…', 'جاري المعالجة…')}
          </>
        ) : (
          t('PLACE ORDER', 'إتمام الطلب')
        )}
      </button>

      <ul className="wz-checkout-trust">
        <li><FiLock size={14} /> {t('Secure checkout', 'دفع آمن')}</li>
        {/* 2026-10-19: was "30-day returns" — the policy is 4 days (14 to exchange a watch) */}
        <li><FiRefreshCw size={14} /> {t(trustSignals.returns.label.en, trustSignals.returns.label.ar)}</li>
        <li><FiShield size={14} /> {t('100% authentic', 'أصلي 100%')}</li>
        <li><FiPhone size={14} /> {t('WhatsApp support', 'دعم واتساب')}</li>
      </ul>
      {/* the ways to pay this shop offers (Part 7, 2026-11-05) — the same list the method picker reads */}
      <PaymentBadges className="wz-checkout-badges pm-pay--compact" bare />
    </aside>
  )
})

function Checkout({ initialPickup = null, initialFulfilment = 'delivery' }) {
  // Server data from TanStack Query; shipping selection from Zustand, the derived
  // city-price list from the shared shipping query.
  const shippingPrices = useShippingPrices()
  const shippingid = useShippingStore((s) => s.shippingid)
  const setShippingid = useShippingStore((s) => s.setShippingid)
  const setShipping = useShippingStore((s) => s.setShipping)
  const setShippingName = useShippingStore((s) => s.setShippingName)
  const language = useUIStore((s) => s.language)
  const isRTL = language === 'ar'
  const t = (en, ar) => (isRTL ? ar : en)
  const router = useRouter()
  const setOrderData = useOrderConfirmStore((s) => s.setOrderData)

  const { user, logout } = useAuthStore()
  // sessionStorage isn't available during SSR, so read it after mount. Server +
  // first client render both see `false` (no hydration mismatch); the real value
  // lands post-mount and re-runs the address fetch below.
  const [isLoggedIn, setIsLoggedIn] = useState(false)
  useEffect(() => {
    // Read auth from sessionStorage after mount (unavailable during SSR) — intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setIsLoggedIn(!!sessionStorage.getItem('token'))
  }, [])
  const isGuest = !isLoggedIn

  const { cart, clearCart, reconcile, read } = useCart()
  const items = cart?.cart_item || []

  // ── Delivery or pickup (click & collect, 2026-11-14) ─────────────────────
  // Offered only while core says this shop does it (usePickup — the server render's own read first, so nothing moves
  // when the browser's lands). Chosen here, or already from the cart's "pick up in store instead" (?fulfilment=pickup).
  const pickup = usePickup(initialPickup)
  const queryClient = useQueryClient()
  const [fulfilment, setFulfilment] = useState(initialFulfilment === 'pickup' ? 'pickup' : 'delivery')
  const isPickup = pickup.enabled && fulfilment === 'pickup'
  // the time this page opened, signed by core, for a pickup's checks (src/lib/pickupForm.js); after the first paint
  useEffect(() => {
    if (pickup.enabled) void openPickupForm()
  }, [pickup.enabled])
  const [storeId, setStoreId] = useState(null)
  // one store: nothing to choose; a store that left the list is no longer chosen
  const chosenStore = useMemo(() => {
    const id = storeId ?? (pickup.stores.length === 1 ? pickup.stores[0].id : null)
    return pickup.stores.find((st) => st.id === id) || null
  }, [pickup, storeId])
  const ready = useMemo(() => readyWindowFor(items, pickup.windows), [items, pickup])
  // the cart's preview is asked as a pickup while one is chosen (a free-delivery code is refused, not spent)
  const pickupAsked = useRef(false)
  useEffect(() => {
    setCouponFulfilment(isPickup)
    if (!isPickup && !pickupAsked.current) return
    pickupAsked.current = true
    if (storedCoupon()) cartStore.fetchCart()
  }, [isPickup])
  useEffect(() => () => setCouponFulfilment(false), [])
  // …and the page's other totals (Watchizer's header) leave out the delivery fee while a pickup is chosen
  const setPickupChosen = useShippingStore((s) => s.setPickup)
  useEffect(() => {
    setPickupChosen(isPickup)
  }, [isPickup, setPickupChosen])
  useEffect(() => () => setPickupChosen(false), [setPickupChosen])
  // Every line carries its own v2 card (`product`) and variant since slice 3 — the page used to ask compat
  // for the cards by id. A line without one (an optimistic row whose sync has not landed) shows '—'.

  // ── Form state ───────────────────────────────────────────────────────────
  const [email, setEmail] = useState(user?.email || '')
  // the abandoned-cart e-mail (2026-11-24): a guest's address is kept on their cart once it reads as one (a pause in the
  // typing first); a signed-in shopper's cart uses the account's address
  useEffect(() => {
    if (!isGuest) return undefined
    const value = email.trim()
    if (!/^\S+@\S+\.\S+$/.test(value)) return undefined
    const timer = setTimeout(() => v2CheckoutContact(value), 1200)
    return () => clearTimeout(timer)
  }, [email, isGuest])
  const [firstName, setFirstName] = useState(user?.first_name || '')
  const [lastName, setLastName] = useState(user?.last_name || '')
  // The session arrives after mount (the auth store starts logged-out so server and
  // client render alike), so fill what the shopper has not typed once it does.
  useEffect(() => {
    if (!user) return
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the session is only readable after mount
    setEmail((v) => v || user.email || '')
    setFirstName((v) => v || user.first_name || '')
    setLastName((v) => v || user.last_name || '')
  }, [user])
  const [street, setStreet] = useState('')
  const [apartment, setApartment] = useState('')
  const [phone, setPhone] = useState('')
  // A WHEEL CODE IS BOUND TO A PHONE (2026-11-07): the number typed here rides with the cart request while a code is
  // kept, so core can answer "not this number" and the coupon field can say so BEFORE the order is placed; a change
  // of number re-reads the cart. Cleared when the page is left.
  useEffect(() => {
    setCouponPhone(isValidEgPhone(phone) ? phone.trim() : '')
    if (!storedCoupon()) return undefined
    const id = setTimeout(() => {
      cartStore.fetchCart()
    }, 450)
    return () => clearTimeout(id)
  }, [phone])
  useEffect(() => () => setCouponPhone(''), [])
  const [paymentMethod, setPaymentMethod] = useState('cash')
  // The chosen row of core's list, posted as `payment_method_id`. null = cash, or the fallback
  // card option when the list could not be loaded (core then routes "card" to its card row).
  const [methodId, setMethodId] = useState(null)
  const { data: onlineList, isError: onlineListFailed, refetch: refetchMethods } = usePaymentMethods()
  // each method's uploaded picture, from the same answer as the "Ways to pay" strip (2026-11-10)
  const badgeOf = usePaymentBadgeOf()
  // Apple Pay is offered only where it can work: Safari on an Apple device with a card in the
  // wallet. Read after mount — `window` does not exist on the server render.
  const [canApplePay, setCanApplePay] = useState(false)
  useEffect(() => {
    let supported = false
    try {
      supported = Boolean(window.ApplePaySession?.canMakePayments?.())
    } catch {
      supported = false
    }
    // eslint-disable-next-line react-hooks/set-state-in-effect -- a browser capability, known only after mount
    setCanApplePay(supported)
  }, [])
  const [notes, setNotes] = useState('')

  const [addresses, setAddresses] = useState([])
  const [selectedAddressId, setSelectedAddressId] = useState(null)
  const [useNewAddress, setUseNewAddress] = useState(false)

  const [errors, setErrors] = useState({})
  const [banner, setBanner] = useState('')
  // A refused CART (a line gone or short, an empty cart): the banner also links back to the cart.
  const [bannerToCart, setBannerToCart] = useState(false)
  const [processing, setProcessing] = useState(false)
  const [placed, setPlaced] = useState(false) // display only: the order went through, its confirmation page is opening
  const submitting = useRef(false)

  // ── Load saved addresses (logged-in only) ────────────────────────────────
  useEffect(() => {
    if (!isLoggedIn) return
    let alive = true
    http
      .get('me/addresses')
      .then((res) => {
        if (!alive) return
        const list = Array.isArray(res.data) ? res.data : []
        setAddresses(list)
        if (list.length > 0) {
          setSelectedAddressId(list[0].id)
          setUseNewAddress(false)
        } else {
          setUseNewAddress(true)
        }
      })
      .catch(() => alive && setUseNewAddress(true))
    return () => {
      alive = false
    }
  }, [isLoggedIn])

  // Whether the address form (inline fields) is active.
  const useInline = isGuest || useNewAddress || (isLoggedIn && addresses.length === 0)

  // A pickup needs the phone typed (there is no address to carry it): a signed-in shopper's saved number fills it.
  useEffect(() => {
    if (!isPickup || phone || addresses.length === 0) return
    const saved = String(addresses.find((a) => a.id === selectedAddressId)?.phone_number_one || addresses[0]?.phone_number_one || '')
    // eslint-disable-next-line react-hooks/set-state-in-effect -- a one-time fill from the saved addresses
    if (isValidEgPhone(saved)) setPhone(saved)
  }, [isPickup, phone, addresses, selectedAddressId])

  // ── Governorate dropdown ─────────────────────────────────────────────────
  const onGovChange = useCallback(
    (e) => {
      const id = e.target.value
      setShippingid(id)
      const city = shippingPrices.find((c) => String(c.id) === String(id))
      if (city) {
        setShipping(String(city.Price))
        setShippingName(isRTL ? city.GovernorateAr : city.GovernorateEn)
      }
      setErrors((p) => ({ ...p, shipping_city_id: undefined }))
    },
    [shippingPrices, isRTL, setShippingid, setShipping, setShippingName],
  )

  // ── Details brought back by a recovery link (/cart/recover, 2026-10-05) ──────
  // The page hands over what the shopper typed on the order that expired unpaid — name, e-mail,
  // phone, address line, governorate — in this tab's sessionStorage, read ONCE and removed. Only
  // empty fields are filled: anything already typed or known from the account wins.
  const [prefillCity, setPrefillCity] = useState(null)
  useEffect(() => {
    let prefill = null
    try {
      prefill = JSON.parse(sessionStorage.getItem('wz_checkout_prefill') || 'null')
      sessionStorage.removeItem('wz_checkout_prefill')
    } catch {
      prefill = null
    }
    if (!prefill || typeof prefill !== 'object') return
    const [first = '', ...rest] = String(prefill.name || '').trim().split(/\s+/)
    // eslint-disable-next-line react-hooks/set-state-in-effect -- sessionStorage is only readable after mount
    setFirstName((v) => v || first)
    setLastName((v) => v || rest.join(' '))
    setEmail((v) => v || String(prefill.email || ''))
    setPhone((v) => v || String(prefill.phone || ''))
    setStreet((v) => v || String(prefill.address_line || ''))
    if (prefill.shipping_city_id) setPrefillCity(String(prefill.shipping_city_id))
  }, [])
  // The governorate needs the price list, which may arrive after mount.
  useEffect(() => {
    if (!prefillCity || !shippingPrices.length) return
    const city = shippingPrices.find((c) => String(c.id) === prefillCity)
    if (city && !shippingid) {
      setShippingid(prefillCity)
      setShipping(String(city.Price))
      setShippingName(isRTL ? city.GovernorateAr : city.GovernorateEn)
    }
    // eslint-disable-next-line react-hooks/set-state-in-effect -- one-shot hand-over
    setPrefillCity(null)
  }, [prefillCity, shippingPrices, shippingid, isRTL, setShippingid, setShipping, setShippingName])

  // ── Active shipping city (saved address city OR selected governorate) ─────
  const activeCity = useMemo(() => {
    if (!useInline && selectedAddressId) {
      const addr = addresses.find((a) => a.id === selectedAddressId)
      if (addr) return shippingPrices.find((c) => String(c.id) === String(addr.shipping_city_id)) || null
    }
    return shippingPrices.find((c) => String(c.id) === String(shippingid)) || null
  }, [useInline, selectedAddressId, addresses, shippingPrices, shippingid])

  // ── Totals (mirror the backend: items + governorate shipping cost) ────────
  const subtotal = useMemo(
    () => items.reduce((s, i) => s + Number(i.piece_price) * i.quantity, 0),
    [items],
  )
  const savings = useMemo(() => {
    let s = 0
    for (const it of items) {
      // the list price is the line's own card's (its variant's when it has one); the unit is the server's
      const p = it.product || {}
      const v = it.variant_id ? (p.variants || []).find((x) => x.id === it.variant_id) : null
      const list = Number((v?.price || p.price || {}).amount) || 0
      const unit = Number(it.piece_price) || 0
      if (list > unit + 0.01) s += (list - unit) * it.quantity
    }
    return s
  }, [items])

  /*
   * ── Analytics: InitiateCheckout ─────────────────────────────────────────
   *
   * Once per visit to this page with something in the cart. The ref is what makes it once: the
   * cart is a live store, so this component re-renders on every quantity change, and an
   * unguarded effect would report a fresh checkout each time someone adjusts a line.
   *
   * The value is the MERCHANDISE subtotal, not `total`. Two reasons, and the second is the one
   * that was briefly wrong here: shipping is not known until a governorate is picked, and it is
   * not our revenue in any case — the courier's share is not a conversion value.
   *
   * `Purchase` reports the SAME figure, for the same reason. This comment used to claim that as an
   * accomplished fact while `OrderConfirmation` was still sending `total`, so the two events
   * really did disagree by the shipping cost on every order (review 🟠 minor). The subtotal is now
   * handed to the confirmation page explicitly, below, rather than re-derived there — two places
   * subtracting shipping is two places to drift.
   */
  // what the shopper pays, as core priced the promotion in the cart answer (M1u): shown; core takes it off itself
  const promotion = usePromotion()
  const couponApplied = promotion.coupon?.status === 'applied' ? promotion.coupon.code : null
  const initiateFired = useRef(false)
  useEffect(() => {
    if (initiateFired.current) return
    if (items.length === 0 || subtotal <= 0) return
    initiateFired.current = true
    trackInitiateCheckout({
      value: payable(subtotal, promotion.discount, 0),
      coupon: couponApplied,
      contents: items.map((i) => ({
        id: i.product_id ?? i.offer_id ?? null,
        quantity: i.quantity,
        price: Number(i.piece_price),
        discount: (promotion.lines[i.id] || 0) / (i.quantity || 1),
      })),
      // TikTok's InitiateCheckout (2026-11-28): the catalogue's products and their quantities; core prices them
      lines: items.filter((i) => i.product_id != null && i.offer_id == null).map((i) => ({ product_id: i.product_id, quantity: i.quantity })),
    })
  }, [items, subtotal, promotion, couponApplied])

  // free over the storefront's threshold (core's cart answer, 2026-10-29); the governorate's price otherwise
  const freeShipping = useFreeShipping(subtotal)
  // a pickup has no delivery at all (core charges none)
  const shippingCost = !isPickup && activeCity ? shippingCharged(activeCity.Price, freeShipping) : 0
  const shippingName = isPickup ? inLang(chosenStore?.name, isRTL) : activeCity ? (isRTL ? activeCity.GovernorateAr : activeCity.GovernorateEn) : ''
  // CART ADD-ONS (2026-11-29, src/lib/cartAddons.js): the ones this cart ticked, from core's cart answer. Each is its
  // own line under delivery, inside what is paid (a method's order limits are checked on that amount, as core checks
  // them) and outside the goods: free shipping, the discount and the Purchase value do not see them.
  const addons = useCartAddons(cartSignature(items))
  const total = subtotal + shippingCost + addons.total
  const payTotal = payableWithAddons(subtotal, promotion.discount, shippingCost, addons.total)

  const onlineMethods = useMemo(
    () =>
      (onlineList || [])
        .filter((m) => !OFFLINE_KEYS.includes(m.method))
        .filter((m) => m.method !== 'apple_pay' || canApplePay)
        // pay at the store: on a pickup only (core refuses it on a delivery)
        .filter((m) => m.method !== 'store' || isPickup)
        .map((m) => ({ ...m, kind: m.method === 'store' ? 'cash' : 'card', reason: limitReason(m, total, t) })),
    [onlineList, canApplePay, total, t, isPickup],
  )
  // Cash on delivery is not a pickup's: choosing pickup moves the choice to "pay at the store" when the shop offers it
  // (nothing chosen otherwise); going back to delivery returns to cash on delivery from it.
  useEffect(() => {
    if (isPickup && paymentMethod === 'cash' && methodId == null) {
      const store = onlineMethods.find((m) => m.method === 'store' && !m.reason)
      // eslint-disable-next-line react-hooks/set-state-in-effect -- follows the shopper's delivery choice
      setPaymentMethod(store ? 'cash' : null)
      setMethodId(store ? store.id : null)
    } else if (!isPickup && paymentMethod === 'cash' && methodId != null) {
      setMethodId(null)
    } else if (!isPickup && paymentMethod === null) {
      setPaymentMethod('cash')
    } else if (isPickup && paymentMethod === null && methodId == null) {
      const store = onlineMethods.find((m) => m.method === 'store' && !m.reason)
      if (store) {
        setPaymentMethod('cash')
        setMethodId(store.id)
      }
    }
  }, [isPickup, onlineMethods, paymentMethod, methodId])
  // pay at the store (a pickup only): its own row in the list above the online ones
  const storeRow = onlineMethods.find((m) => m.method === 'store') || null
  // A chosen method the order has since outgrown (or that disappeared): nothing counts as
  // selected, so the shopper picks again instead of meeting a refusal after pressing the button.
  const chosenOnline = methodId == null ? null : onlineMethods.find((m) => m.id === methodId)
  const choiceLost = methodId != null && (!chosenOnline || Boolean(chosenOnline.reason))

  // ── Validation gate ──────────────────────────────────────────────────────
  const canSubmit = useMemo(() => {
    if (items.length === 0) return false
    if (!paymentMethod || choiceLost) return false
    if (isPickup) {
      if (!chosenStore) return false
      if (!isValidEgPhone(phone)) return false
    } else if (useInline) {
      if (!shippingid) return false
      if (!street.trim()) return false
      if (!isValidEgPhone(phone)) return false
    } else if (!selectedAddressId) {
      return false
    }
    if (isGuest) {
      if (!/^\S+@\S+\.\S+$/.test(email)) return false
      if (!firstName.trim() || !lastName.trim()) return false
    }
    return true
  }, [
    items.length,
    paymentMethod,
    choiceLost,
    isPickup,
    chosenStore,
    useInline,
    shippingid,
    street,
    phone,
    selectedAddressId,
    isGuest,
    email,
    firstName,
    lastName,
  ])

  // ── Cleanup (replaces the old localStorage.clear() bug) ──────────────────
  const cleanupAfterOrder = useCallback((keepCoupon = false) => {
    clearCart()
    // a code the order went without (it waits for another item) stays kept for a later order
    if (!keepCoupon) setStoredCoupon('')
    if (isGuest) localStorage.removeItem('wz_guest_token')
    // Language, shipping cache, banners etc. are deliberately preserved.
  }, [clearCart, isGuest])

  // ── Submit ───────────────────────────────────────────────────────────────
  const placeOrder = useCallback(async () => {
    if (submitting.current || !canSubmit) return
    submitting.current = true
    setProcessing(true)
    setBanner('')
    setErrors({})

    setBannerToCart(false)
    /*
     * v2 builds the order from the server CART, so the server must hold what this page shows: the tab's
     * lines are pushed first (quantities only; the server prices), exactly as the cart page does before it
     * validates. A line the server refuses is named by the cart page, so the shopper is sent there.
     */
    const rec = await reconcile()
    if (rec.failed || rec.refused.length || (items.length > 0 && rec.serverLines === 0)) {
      submitting.current = false
      setProcessing(false)
      setBannerToCart(true)
      setBanner(
        rec.failed
          ? t("We couldn't check your cart just now. Please try again.", 'تعذّر التحقق من سلتك الآن. حاول مرة أخرى.')
          : t('An item in your cart is no longer available in that quantity.', 'أحد منتجات سلتك لم يعد متوفراً بهذه الكمية.'),
      )
      return
    }

    // the delivery core will charge, from the cart answer the reconcile above just stored (the threshold may only
    // be known now): the total sent is the total core computes, so free shipping never meets a mismatch
    const sentShipping = !isPickup && activeCity ? shippingCharged(activeCity.Price, freeShippingOf(cartStore.getExtraSnapshot()?.totals?.shipping?.free_over, subtotal)) : 0
    // the add-ons core will charge, asked again now (a price the team changed a minute ago is the one sent)
    const sentAddons = (await cartAddons.refresh()).total
    const sentTotal = subtotal + sentShipping + sentAddons
    // the code this order carries, from the cart answer the reconcile above just stored: one waiting for another item
    // (a wallet with no watch) stays out, so the order goes through at full price and the code stays kept
    const sentCoupon = orderCoupon(storedCoupon(), promotionOf(cartStore.getExtraSnapshot()?.totals).coupon)
    const keptForLater = sentCoupon === null && storedCoupon() !== null
    const body = {
      payment_method: paymentMethod, // 'cash' | 'card' (core maps card→paymob)
      // Which online method: core checks it (this shop's, switched on, inside its limits) before
      // any order is written. Absent for cash, and for the fallback card option.
      ...(methodId != null ? { payment_method_id: methodId } : {}),
      note: notes,
      // the client's total, checked against the server's: a price or a fee that moved is a refusal, never a charge
      total: sentTotal,
      // the language of this page: an online payment brings the shopper back to it (core: ReturnTicket, 2 Jan 2027)
      language: isRTL ? 'ar' : 'en',
      // the code the cart showed (M1u): core prices it again, and refuses the order if it no longer applies
      ...(sentCoupon ? { coupon: sentCoupon } : {}),
      // Meta's browser and click ids, for core's server-side events (src/lib/metaIds.js)
      ...metaIdFields(),
      // TikTok's click id, when the visit came from a TikTok ad (core reports the CompletePayment; src/lib/ttclid.js)
      ...ttclidField(),
    }

    if (isPickup) {
      // a pickup (click & collect): the store, the phone; no address — core checks the store is this shop's and open
      body.fulfilment = 'pickup'
      body.pickup_store_id = chosenStore.id
      // when this page opened, this browser's own id, and the hidden field (src/lib/pickupForm.js)
      Object.assign(body, pickupFormFields())
      body.phone = phone.trim()
    } else if (useInline) {
      body.address_line = street.trim() + (apartment.trim() ? `, ${apartment.trim()}` : '')
      body.shipping_city_id = Number(shippingid)
      body.phone = phone.trim()
    } else {
      body.address_id = selectedAddressId
    }

    if (isGuest) {
      body.guest_name = `${firstName.trim()} ${lastName.trim()}`.trim()
      body.guest_email = email.trim()
      body.guest_phone = phone.trim()
      // the guest token travels as the X-Guest-Token header the client already sends, not in the body
    }

    try {
      const res = await http.post(`v2/${STOREFRONT_CODE}/orders`, body, { headers: { Accept: 'application/json' } })
      const data = res.status === 201 ? res.data?.data : null
      if (data?.order_number) {
        // Online payment → hand off to Paymob. The cart is already gone: core destroys it inside
        // the order transaction when `add_order` is accepted (CheckoutCompatController, before
        // this response is even sent), so by the time the shopper reaches Paymob the cart is
        // empty whatever happens next. The callback never touches the cart (corrected 2026-10-12;
        // this line used to say the callback cleared it).
        //
        // The shopper comes back to /order-confirmation?order=…&status=paid|failed|pending,
        // sent there by the payment callback (OrderConfirmation.jsx). The CLIENT cart (this
        // tab's sessionStorage) is deliberately NOT cleared here, unlike the cash path below:
        // the landing clears it by outcome — paid and pending yes, failed no, because on a
        // failure the kept cart is how the shopper retries (the Cart page rebuilds the server
        // cart from it). See CardLanding in OrderConfirmation.jsx (2026-10-12).
        //
        // NO Purchase event here, deliberately. The shopper has been sent to a payment page,
        // not paid: firing Purchase at this line would count every abandoned and every declined
        // card payment as a sale. What the Purchase needs is SAVED here instead (2026-10-22), and
        // the landing the payment callback sends the browser to fires it for a PAID order only —
        // see the card note at the top of src/scripts/pixels.js.
        if (data.redirect_url) {
          savePendingPurchase({
            orderNumber: data.order_number,
            value: payable(subtotal, promotion.discount, 0),
            shipping: sentShipping,
            coupon: couponApplied,
            // a pickup paid online (click & collect): the landing's Purchase says "in store"
            pickup: isPickup,
            contents: items.map((i) => ({ id: i.product_id ?? i.offer_id ?? null, name: titleOf(i.product?.title, false), quantity: i.quantity, price: Number(i.piece_price) })),
          })
          window.location.href = data.redirect_url
          return
        }
        // Cash → confirm locally.
        const snapshot = items.map((i) => {
          const name = titleOf(i.product?.title, isRTL)
          return {
            name,
            qty: i.quantity,
            lineTotal: Number(i.piece_price) * i.quantity,
            // Carried for the Purchase pixel event on the confirmation page.
            id: i.product_id ?? i.offer_id ?? null,
            price: Number(i.piece_price),
          }
        })
        flushSync(() => setPlaced(true)) // before the cart is cleared, or "Your cart is empty" flashes
        cleanupAfterOrder(keptForLater)
        // Next's router.push can't carry navigation state, so hand the order to
        // the confirmation page via the Zustand store (see orderConfirmStore).
        setOrderData({
          orderNumber: data.order_number,
          email: isGuest ? email.trim() : user?.email || '',
          firstName: firstName.trim(),
          lastName: lastName.trim(),
          isGuest,
          items: snapshot,
          // what core charged (the stored order total, after any promotion), else what the page showed
          total: Number(data.total ?? payTotal),
          // The MERCHANDISE value, carried separately from `total` for the Purchase pixel event:
          // it must equal what InitiateCheckout reported (after the discount), and `total` includes shipping.
          subtotal: payable(subtotal, promotion.discount, 0),
          coupon: couponApplied,
          shippingName,
          shippingPrice: sentShipping,
          // each cart add-on core charged (its name and price as the order keeps them)
          addons: Array.isArray(data.addons) ? data.addons : [],
          // the free perfumes core put on the order: named by core (30 Dec 2026), or as the cart showed the one of a core
          // of the release before
          gifts: Array.isArray(data.gifts)
            ? data.gifts.map((g) => g.title)
            : [data.gift ? giftOffer.getSnapshot().gift?.options.find((o) => o.id === data.gift.product_id)?.title : null].filter(Boolean),
          paymentMethod,
          // a pickup: the store, the code and the window core recorded (click & collect)
          ...(isPickup && data.pickup ? { pickup: data.pickup, holdHours: pickup.hold_hours } : {}),
        })
        router.push('/order-confirmation')
        return
      }
      setBanner(t('Failed to place order. Please try again.', 'فشل إتمام الطلب. حاول مرة أخرى.'))
    } catch (err) {
      const status = err.response?.status
      const b = err.response?.data || {}
      if (status === 422 && b.error === 'invalid') {
        // core names the fields it refused; each gets its own sentence under the field
        const map = {}
        for (const f of b.fields || []) {
          const k = f === 'guest_phone' ? 'phone' : f
          map[k] = [FIELD_TEXT[k] ? t(FIELD_TEXT[k][0], FIELD_TEXT[k][1]) : t('Check this field', 'راجع هذا الحقل')]
        }
        setErrors(map)
        setBanner(t('Please check the highlighted fields.', 'يرجى مراجعة الحقول المظللة.'))
      } else if (status === 422 && String(b.error || '').startsWith('pickup_')) {
        // pickup off, the store switched off, or this phone's pay-at-store limit: nothing was written
        setBanner(b.messages?.[isRTL ? 'ar' : 'en'] || t('Pick up in store is not available for this order.', 'الاستلام من الفرع غير متاح لهذا الطلب.'))
        queryClient.invalidateQueries({ queryKey: ['pickup'] })
      } else if (status === 422 && b.error === 'gift_sold_out') {
        // the perfume ran out as the order was placed: said once, nothing was written, the next press goes with the other gifts only
        await cartStore.fetchCart()
        setBannerToCart(true)
        setBanner(b.messages?.[isRTL ? 'ar' : 'en'] || t('The free perfume has just run out. Place the order again without a gift.', 'العطر الهدية نفد للتو. أكّد الطلب مرة أخرى بدون هدية.'))
      } else if (status === 422 && b.error === 'coupon') {
        // an offer waiting for another item keeps its code (the cart says what to add); any other refusal drops it
        if (b.status !== 'needs_qualifier') setStoredCoupon('')
        await cartStore.fetchCart()
        setBanner(b.messages?.[isRTL ? 'ar' : 'en'] || t('This code no longer applies. Review your order.', 'هذا الكود لم يعد ينطبق. راجع طلبك.'))
      } else if (status === 422 && b.messages) {
        // A payment-method refusal: nothing was written. Both languages come back because the
        // request's Accept-Language is the browser's, not the language this page is shown in.
        setBanner(b.messages[isRTL ? 'ar' : 'en'] || t('That payment method is not available for this order.', 'طريقة الدفع هذه غير متاحة لهذا الطلب.'))
        refetchMethods()
      } else if (status === 422 && b.error === 'total_mismatch') {
        // a price or a fee moved since the page drew it: the cart is re-read, the new total is shown
        await cartStore.fetchCart()
        setBanner(
          isRTL
            ? `تغيّر الإجمالي إلى ${egp(b.server_total)} ج.م. راجع طلبك ثم أتممه مرة أخرى.`
            : `The total changed to EGP ${egp(b.server_total)}. Check your order, then place it again.`,
        )
      } else if (status === 422 && ['cart_empty', 'line_unavailable', 'insufficient_stock', 'offer_in_cart'].includes(b.error)) {
        await cartStore.fetchCart()
        setBannerToCart(true)
        setBanner(
          b.error === 'cart_empty'
            ? t('Your cart is empty — it may have been ordered from another tab.', 'سلتك فارغة — ربما طُلبت من نافذة أخرى.')
            : b.error === 'offer_in_cart'
              ? t('This cart holds an offer that cannot be bought here.', 'تحتوي السلة على عرض لا يمكن شراؤه هنا.')
              : t('An item in your cart is no longer available in that quantity.', 'أحد منتجات سلتك لم يعد متوفراً بهذه الكمية.'),
        )
      } else if (status === 422 && b.error === 'payment_not_started') {
        setBanner(t('The payment could not be started and nothing was charged. Please try again, or choose another method.', 'تعذّر بدء الدفع ولم يُخصم شيء. حاول مرة أخرى أو اختر طريقة أخرى.'))
        refetchMethods()
      } else if (status === 429) {
        setBanner(t('Too many attempts. Please wait a minute, then try again.', 'محاولات كثيرة. انتظر دقيقة ثم حاول مرة أخرى.'))
      } else if (b.error === 'server_error' && b.ref) {
        setBanner(
          isRTL
            ? `حدث خطأ من جهتنا ولم يُسجَّل الطلب. حاول مرة أخرى، أو راسلنا بالرقم ${String(b.ref).slice(0, 8)}.`
            : `Something went wrong on our side and no order was placed. Try again, or contact us with reference ${String(b.ref).slice(0, 8)}.`,
        )
      } else {
        setBanner(t('Something went wrong. Please try again.', 'حدث خطأ ما. حاول مرة أخرى.'))
      }
    } finally {
      submitting.current = false
      setProcessing(false)
    }
  }, [
    canSubmit, items, paymentMethod, methodId, refetchMethods, notes, useInline, street,
    apartment, shippingid, phone, selectedAddressId, isGuest, firstName, lastName, email,
    isRTL, cleanupAfterOrder, router, setOrderData, shippingName, activeCity, user, t,
    subtotal, promotion, payTotal, couponApplied, reconcile, isPickup, chosenStore, pickup.hold_hours, queryClient,
  ])

  const handleSignOut = useCallback(() => {
    logout()
    router.push('/login')
  }, [logout, router])

  const err = (k) => errors[k]?.[0]

  // the phone field — the address form's, and a pickup's own (the order has no address to carry it)
  const phoneField = (
    <div className="wz-checkout-field">
      <label htmlFor="co-f1" className="wz-checkout-label">
        {t('Phone', 'رقم الهاتف')}<span className="req">*</span>
      </label>
      <div className="wz-checkout-phone">
        <span className="wz-checkout-flag">🇪🇬</span>
        <input id="co-f1"
          className={`wz-checkout-input${err('phone') || (phone && !isValidEgPhone(phone)) ? ' is-error' : ''}`}
          value={phone}
          onChange={(e) => setPhone(e.target.value.replace(/[^\d]/g, '').slice(0, 11))}
          placeholder="01XXXXXXXXX"
          inputMode="numeric"
          autoComplete="tel"
        />
      </div>
      {phone && !isValidEgPhone(phone) && (
        <span className="wz-checkout-err">
          {t('Enter a valid 11-digit number starting with 01', 'أدخل رقمًا صحيحًا من 11 رقمًا يبدأ بـ 01')}
        </span>
      )}
      {err('phone') && <span className="wz-checkout-err">{err('phone')}</span>}
    </div>
  )
  const deliveryNote = activeCity
    ? `${isRTL ? activeCity.GovernorateAr : activeCity.GovernorateEn} · ${freeShipping.free ? t('Free', 'مجاني') : `${egp(shippingCharged(activeCity.Price, freeShipping))} ${t('EGP', 'ج.م')}`}`
    : t('Delivery fee by governorate', 'رسوم التوصيل حسب المحافظة')

  // ── No lines: still loading, not loaded, or really empty (29 Dec 2026, display only) ──
  const view = checkoutView(items.length, read, placed)
  if (view === 'loading' || view === 'failed' || view === 'placed') {
    return (
      <CheckoutWait view={view} onRetry={() => cartStore.fetchCart()} isRTL={isRTL}>
        <TrustSignals variant="checkout" isRTL={isRTL} />
      </CheckoutWait>
    )
  }
  if (view === 'empty') {
    return (
      <div key="empty" className="wz-checkout is-empty" dir={isRTL ? 'rtl' : 'ltr'}>
        <div className="wz-checkout-inner" style={{ textAlign: 'center', paddingTop: 40 }}>
          <h1 className="wz-checkout-title">{t('Your cart is empty', 'سلة التسوق فارغة')}</h1>
          <p className="wz-checkout-sub">{t('Add items before checking out.', 'أضف منتجات قبل إتمام الطلب.')}</p>
          <button className="wz-checkout-place" style={{ maxWidth: 280, margin: '0 auto' }} onClick={() => router.push('/listing')}>
            {t('EXPLORE COLLECTION', 'تصفّح المجموعة')}
          </button>
        </div>
      </div>
    )
  }

  return (
    <div className="wz-checkout" dir={isRTL ? 'rtl' : 'ltr'}>
      <div className="wz-checkout-inner">
        <h1 className="wz-checkout-title">{t('Checkout', 'إتمام الطلب')}</h1>
        <p className="wz-checkout-sub">{t('Complete your order below', 'أكمل طلبك بالأسفل')}</p>

        <TrustSignals variant="checkout" isRTL={isRTL} />

        <div className="wz-checkout-grid">
          {/* ─── LEFT: form ─────────────────────────────────────────────── */}
          <div className="wz-checkout-form">
            {banner && (
              <div className="wz-checkout-banner" role="alert">
                {banner}
                {bannerToCart && (
                  <>
                    {' '}
                    <Link href="/cart" className="wz-checkout-banner-link">{t('Review your cart', 'راجع سلتك')}</Link>
                  </>
                )}
              </div>
            )}

            {/* SECTION 1 — CONTACT */}
            <section className="wz-checkout-section">
              <div className="wz-checkout-sechead">
                <span className="wz-checkout-sectitle">{t('Contact', 'معلومات التواصل')}</span>
                <span className="wz-checkout-secnum">01</span>
              </div>

              {isLoggedIn ? (
                <div className="wz-checkout-signed">
                  <span className="wz-checkout-signed-ico"><FiUser size={18} /></span>
                  <div className="wz-checkout-signed-txt">
                    {t('Signed in as', 'تم تسجيل الدخول كـ')}
                    <b>{user?.email || `${user?.first_name || ''} ${user?.last_name || ''}`}</b>
                  </div>
                  <button type="button" className="wz-checkout-linkbtn" onClick={handleSignOut}>
                    {t('Sign out', 'تسجيل الخروج')}
                  </button>
                </div>
              ) : (
                <>
                  <div className="wz-checkout-field">
                    <label htmlFor="co-f2" className="wz-checkout-label">
                      {t('Email', 'البريد الإلكتروني')}<span className="req">*</span>
                    </label>
                    <input id="co-f2"
                      type="email"
                      className={`wz-checkout-input${err('guest_email') ? ' is-error' : ''}`}
                      value={email}
                      onChange={(e) => setEmail(e.target.value)}
                      placeholder="you@example.com"
                      autoComplete="email"
                    />
                    {err('guest_email') && <span className="wz-checkout-err">{err('guest_email')}</span>}
                  </div>
                  <div className="wz-checkout-row2">
                    <div className="wz-checkout-field">
                      <label htmlFor="co-f3" className="wz-checkout-label">
                        {t('First name', 'الاسم الأول')}<span className="req">*</span>
                      </label>
                      <input id="co-f3"
                        className="wz-checkout-input"
                        value={firstName}
                        onChange={(e) => setFirstName(e.target.value)}
                        autoComplete="given-name"
                      />
                    </div>
                    <div className="wz-checkout-field">
                      <label htmlFor="co-f4" className="wz-checkout-label">
                        {t('Last name', 'الاسم الأخير')}<span className="req">*</span>
                      </label>
                      <input id="co-f4"
                        className="wz-checkout-input"
                        value={lastName}
                        onChange={(e) => setLastName(e.target.value)}
                        autoComplete="family-name"
                      />
                    </div>
                  </div>
                  <p className="wz-checkout-hint">
                    {t('Already have an account?', 'لديك حساب بالفعل؟')}{' '}
                    <Link href="/login">{t('Sign in', 'تسجيل الدخول')}</Link>
                  </p>
                </>
              )}
            </section>

            {/* SECTION 2 — SHIPPING, or delivery or pickup when the shop offers pickup (click & collect, 2026-11-14) */}
            <section className="wz-checkout-section">
              <div className="wz-checkout-sechead">
                <span className="wz-checkout-sectitle">
                  {pickup.enabled ? t('Delivery or pickup', 'التوصيل أو الاستلام') : t('Shipping', 'عنوان الشحن')}
                </span>
                <span className="wz-checkout-secnum">02</span>
              </div>

              {pickup.enabled ? (
                <PickupChoice
                  pickup={pickup}
                  isPickup={isPickup}
                  onChoose={setFulfilment}
                  storeId={chosenStore?.id ?? null}
                  onStore={(id) => {
                    setStoreId(id)
                    setErrors((p) => ({ ...p, pickup_store_id: undefined }))
                  }}
                  ready={ready}
                  deliveryNote={deliveryNote}
                  isRTL={isRTL}
                  error={err('pickup_store_id')}
                />
              ) : null}

              {isPickup ? (
                <>
                  <PickupTrap />
                  {phoneField}
                  <p className="wz-checkout-hint">
                    {t(
                      `We e-mail you when it is ready, and hold it for ${pickup.hold_hours} hours. Bring your order number and pickup code.`,
                      `نراسلك بالبريد عندما يصبح جاهزًا، ونحتفظ به لك ${Number(pickup.hold_hours).toLocaleString('ar-EG')} ساعة. أحضر رقم الطلب وكود الاستلام.`,
                    )}
                  </p>
                </>
              ) : null}

              {/* Saved addresses (logged-in) */}
              {!isPickup && isLoggedIn && addresses.length > 0 && !useNewAddress && (
                <>
                  {addresses.map((a) => (
                    <label
                      key={a.id}
                      className={`wz-checkout-saved${selectedAddressId === a.id ? ' is-active' : ''}`}
                    >
                      <input
                        type="radio"
                        name="saved-address"
                        style={{ display: 'none' }}
                        checked={selectedAddressId === a.id}
                        onChange={() => setSelectedAddressId(a.id)}
                      />
                      <span className="wz-checkout-dot" />
                      <div className="wz-checkout-saved-body">
                        {a.address_line}
                        <br />
                        <span>{a.phone_number_one}</span>
                      </div>
                    </label>
                  ))}
                  <button type="button" className="wz-checkout-linkbtn" onClick={() => setUseNewAddress(true)}>
                    + {t('Use a new address', 'استخدام عنوان جديد')}
                  </button>
                </>
              )}

              {/* Address form (guest / new address) */}
              {!isPickup && useInline && (
                <>
                  <div className="wz-checkout-field">
                    <label htmlFor="co-f5" className="wz-checkout-label">
                      {t('Governorate', 'المحافظة')}<span className="req">*</span>
                    </label>
                    <div className="wz-checkout-selwrap">
                      <select id="co-f5"
                        className={`wz-checkout-select${err('shipping_city_id') ? ' is-error' : ''}`}
                        value={shippingid || ''}
                        onChange={onGovChange}
                      >
                        <option value="" disabled>
                          {t('Select governorate', 'اختر المحافظة')}
                        </option>
                        {shippingPrices.map((c) => (
                          <option key={c.id} value={c.id}>
                            {(isRTL ? c.GovernorateAr : c.GovernorateEn)} — {Math.round(c.Price)} {t('EGP', 'ج.م')}
                          </option>
                        ))}
                      </select>
                      <FiChevronDown className="wz-checkout-selicon" size={16} />
                    </div>
                    {err('shipping_city_id') && <span className="wz-checkout-err">{err('shipping_city_id')}</span>}
                  </div>

                  <div className="wz-checkout-field">
                    <label htmlFor="co-f6" className="wz-checkout-label">
                      {t('Street address', 'العنوان بالتفصيل')}<span className="req">*</span>
                    </label>
                    <input id="co-f6"
                      className={`wz-checkout-input${err('address_line') ? ' is-error' : ''}`}
                      value={street}
                      onChange={(e) => setStreet(e.target.value)}
                      placeholder={t('Street name, building number', 'اسم الشارع، رقم المبنى')}
                      autoComplete="street-address"
                    />
                    {err('address_line') && <span className="wz-checkout-err">{err('address_line')}</span>}
                  </div>

                  <div className="wz-checkout-field">
                    <label htmlFor="co-f7" className="wz-checkout-label">{t('Apartment / Floor', 'الشقة / الدور')}</label>
                    <input id="co-f7"
                      className="wz-checkout-input"
                      value={apartment}
                      onChange={(e) => setApartment(e.target.value)}
                      placeholder={t('Apartment, floor (optional)', 'الشقة، الدور (اختياري)')}
                    />
                  </div>

                  {phoneField}

                  {isLoggedIn && addresses.length > 0 && (
                    <button type="button" className="wz-checkout-linkbtn" onClick={() => setUseNewAddress(false)}>
                      {t('Use a saved address instead', 'استخدام عنوان محفوظ بدلاً من ذلك')}
                    </button>
                  )}
                </>
              )}
            </section>

            {/* SECTION 3 — PAYMENT */}
            <section className="wz-checkout-section">
              <div className="wz-checkout-sechead">
                <span className="wz-checkout-sectitle">{t('Payment', 'طريقة الدفع')}</span>
                <span className="wz-checkout-secnum">03</span>
              </div>

              <div className="wz-checkout-pay">
                {/* A PICKUP's offline row is "pay at the store" — core's row, drawn whatever the online switch says (it takes
                    no card); cash on delivery is a delivery's own row. */}
                {isPickup ? (
                  storeRow ? (
                    <label className={`wz-checkout-payopt${methodId === storeRow.id ? ' is-active' : ''}${storeRow.reason ? ' is-disabled' : ''}`}>
                      <input
                        type="radio"
                        name="payment"
                        value={`method-${storeRow.id}`}
                        style={{ display: 'none' }}
                        disabled={Boolean(storeRow.reason)}
                        checked={methodId === storeRow.id}
                        onChange={() => {
                          if (storeRow.reason) return
                          setPaymentMethod('cash')
                          setMethodId(storeRow.id)
                        }}
                      />
                      <span className="wz-checkout-dot" />
                      <div className="wz-checkout-payopt-main">
                        <div className="wz-checkout-payopt-title">
                          {(isRTL ? storeRow.label?.ar : storeRow.label?.en) || storeRow.label?.ar}
                          {badgeOf.get('store') ? null : (
                            <span className="wz-checkout-cards">
                              <FiMapPin />
                            </span>
                          )}
                        </div>
                        <div className="wz-checkout-payopt-note">
                          {storeRow.reason || t(METHOD_NOTE.store[0], METHOD_NOTE.store[1])}
                        </div>
                      </div>
                      {badgeOf.get('store') ? <MethodBadge badge={badgeOf.get('store')} name={storeRow.label?.[isRTL ? 'ar' : 'en'] || ''} /> : null}
                    </label>
                  ) : null
                ) : (
                <label className={`wz-checkout-payopt${paymentMethod === 'cash' && methodId == null ? ' is-active' : ''}`}>
                  <input
                    type="radio"
                    name="payment"
                    value="cash"
                    style={{ display: 'none' }}
                    checked={paymentMethod === 'cash' && methodId == null}
                    onChange={() => {
                      setPaymentMethod('cash')
                      setMethodId(null)
                    }}
                  />
                  <span className="wz-checkout-dot" />
                  <div className="wz-checkout-payopt-main">
                    <div className="wz-checkout-payopt-title">{t('Cash on Delivery', 'الدفع عند الاستلام')}</div>
                    <div className="wz-checkout-payopt-note">
                      {/* inspection before payment (2026-11-14, the client): content/inspection.js, the same words everywhere */}
                      {t(INSPECT_LONG.en, INSPECT_LONG.ar)}
                    </div>
                  </div>
                  {badgeOf.get('cod') ? <MethodBadge badge={badgeOf.get('cod')} name={t('Cash on Delivery', 'الدفع عند الاستلام')} /> : null}
                </label>
                )}

                {/* Core's list once it has loaded. While it loads, if it fails, or with online payment
                    switched off for the build, the one "Pay Online" option as before — posted as
                    plain "card", which core routes to its card row. */}
                {PAYMOB_ENABLED && onlineList && !onlineListFailed ? (
                  onlineMethods.filter((m) => m.method !== 'store').map((m) => {
                    const Icon = METHOD_ICON[m.method] || FiCreditCard
                    const note = METHOD_NOTE[m.method]
                    const badge = badgeOf.get(m.method)
                    const name = isRTL ? m.label?.ar : m.label?.en || m.label?.ar
                    const active = paymentMethod === m.kind && methodId === m.id
                    return (
                      <label
                        key={m.id}
                        className={`wz-checkout-payopt${active ? ' is-active' : ''}${m.reason ? ' is-disabled' : ''}`}
                      >
                        <input
                          type="radio"
                          name="payment"
                          value={`method-${m.id}`}
                          style={{ display: 'none' }}
                          disabled={Boolean(m.reason)}
                          checked={active}
                          onChange={() => {
                            if (m.reason) return
                            setPaymentMethod(m.kind)
                            setMethodId(m.id)
                          }}
                        />
                        <span className="wz-checkout-dot" />
                        <div className="wz-checkout-payopt-main">
                          <div className="wz-checkout-payopt-title">
                            {name}
                            {/* the line icon only where no picture was uploaded */}
                            {badge ? null : (
                              <span className="wz-checkout-cards">
                                <Icon />
                              </span>
                            )}
                          </div>
                          <div className="wz-checkout-payopt-note">
                            {m.reason ||
                              (note ? t(note[0], note[1]) : t('Secure online payment', 'دفع إلكتروني آمن'))}
                          </div>
                        </div>
                        {badge ? <MethodBadge badge={badge} name={name || ''} /> : null}
                      </label>
                    )
                  })
                ) : (
  <label
                    className={`wz-checkout-payopt${paymentMethod === 'card' ? ' is-active' : ''}${
                      PAYMOB_ENABLED ? '' : ' is-disabled'
                    }`}
                  >
                    <input
                      type="radio"
                      name="payment"
                      value="card"
                      style={{ display: 'none' }}
                      disabled={!PAYMOB_ENABLED}
                      checked={paymentMethod === 'card'}
                      onChange={() => {
                      if (!PAYMOB_ENABLED) return
                      setPaymentMethod('card')
                      setMethodId(null)
                    }}
                    />
                    <span className="wz-checkout-dot" />
                    <div className="wz-checkout-payopt-main">
                      <div className="wz-checkout-payopt-title">
                        {t('Pay Online', 'دفع إلكتروني')}
                        {PAYMOB_ENABLED ? (
                          <span className="wz-checkout-cards"><FiCreditCard /></span>
                        ) : (
                          <span className="wz-checkout-soon">{t('Coming soon', 'قريباً')}</span>
                        )}
                      </div>
                      <div className="wz-checkout-payopt-note">
                        {t('Secure payment via Paymob · Visa / Mastercard', 'دفع آمن عبر Paymob · فيزا / ماستركارد')}
                      </div>
                    </div>
                  </label>
                )}
              </div>
            </section>

            {/* SECTION 4 — NOTES */}
            <section className="wz-checkout-section">
              <div className="wz-checkout-sechead">
                <span className="wz-checkout-sectitle">{t('Order notes', 'ملاحظات على الطلب')}</span>
                <span className="wz-checkout-secnum">04</span>
              </div>
              <textarea
                className="wz-checkout-textarea"
                value={notes}
                maxLength={500}
                onChange={(e) => setNotes(e.target.value)}
                placeholder={t('Anything we should know? (optional)', 'أي ملاحظات إضافية؟ (اختياري)')}
              />
            </section>
          </div>

          {/* ─── RIGHT: summary ─────────────────────────────────────────── */}
          <OrderSummary
            items={items}
            language={language}
            isRTL={isRTL}
            subtotal={subtotal}
            addons={addons.lines}
            savings={savings}
            shippingCost={shippingCost}
            shipsFree={Boolean(activeCity) && freeShipping.free}
            shippingName={shippingName}
            total={payTotal}
            canSubmit={canSubmit}
            processing={processing}
            onPlace={placeOrder}
            pickupStore={isPickup ? inLang(chosenStore?.name, isRTL) : null}
          />
        </div>
      </div>
    </div>
  )
}

export default Checkout
