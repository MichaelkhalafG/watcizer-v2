'use client'
import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import { useUIStore } from '@/src/Store/uiStore'
import { useToastStore } from '@/src/Store/toastStore'
import useCart from '@/src/Hooks/useCart'
import { refusedAddMessage } from '@/src/Store/cartStore'
import { txt, money } from '@/src/lib/cardData'
import { livePrice, liveVariantPrice } from '@/src/lib/campaign'
import { useLivePrices } from '@/src/Hooks/queries/usePromo'
import { aisleTint } from '@/src/lib/aisleTint'
import { PLACEHOLDER_IMG } from '@/src/utils/imageUrl'
import { pictureSources, SIZES } from '@/src/utils/picture'
import useGalleryKeys, { imagePosition } from '@/src/Hooks/useGalleryKeys'
import { colourCount, defaultColorId, galleryFor, swatchFor } from '@/src/lib/variantGallery'
import ProductTabs from './ProductTabs'
import ReviewStarLine from '@/src/Components/Reviews/ReviewStarLine'
import ReviewsPanel from '@/src/Components/Reviews/ReviewsPanel'
import { localizeHref } from '@/src/utils/localePath'
import BfRail from '@/src/Components/Listing/BfRail'
import StockAlertForm from './StockAlertForm'
import { useProductOffer } from '@/src/Hooks/queries/usePromo'
import { OfferNote, offerClass } from '@/src/Components/Promo/OfferStrip'
import { categoryPage, nearestCategoryPage } from '@/src/lib/categoryHref'
import { useShipping } from '@/src/Hooks/queries/useShipping'
import { warrantyText } from '@/src/lib/v2Product'
import { imageAlt } from '@/src/lib/productWords'
import { INSPECT_SHORT } from '@/src/content/inspection'
import { pickupFrom, storeNames } from '@/src/lib/pickup'
import { useSeason } from '@/src/Hooks/useSeason'
import { GiftBadge, PerfectGift, GiftWrapNotice } from '@/src/Components/Season/SeasonProduct'
import GiftOfferBadge from '@/src/Components/Gifts/GiftOfferBadge'
import WarrantyBadge from '@/src/Components/Product/WarrantyBadge'
import './BfProductPage.css'

/*
 * B5 — the Brand Fashion product page (spec v2.9 §10.3; built 2026-10-17 on v2 `products/{slug}` and
 * `products/{slug}/related` — the same data path as the listing's cards).
 *
 *  • desktop 7/5: gallery (main 1:1 on the tile + 72px thumb strip) · buy box 460 sticky at 80;
 *    phone: full-width swipe gallery with dots, buy box under, sticky bottom bar 64 with price + CTA.
 *  • buy-box order: brand → h1 → price row (old struck + sale pill with the %; "Incl. VAT") → stock pill →
 *    the picker → CTA → delivery promises → attributes → description → ratings (only when any).
 *  • the picker (§17.5, matrix rule): a variant is ONE row carrying a colour and/or a size with its own stock
 *    and price. Choose a colour → only the sizes that exist for it are enabled (a sold-out size is struck, still
 *    tappable → "notify me"); choose a size → the colours narrow the same way. Size-only rows → the size picker
 *    alone; colour-only rows → the colour picker alone; no rows → NO picker (§11.5). The price is the chosen
 *    row's; until a row is chosen the CTA is disabled with "Choose a colour and size" (or the one that applies).
 *  • attributes (§11.4) degrade: specs → the pivots (brand, family, categories, gender, colours, features) →
 *    nothing (the block is not rendered and the description moves up).
 *  • out of stock is NOT dimmed (§21): the badge is a filled ink-3 pill, the CTA a secondary "Notify me".
 *  • no price-changed notice (§19-8), no authenticity line (§19-2), no size guide link, no empty stars (§11.3).
 *  • adding a chosen VARIANT to the cart is B7's gate: today's cart (compat) refuses a product with variants
 *    and the refusal is shown as it is — recorded, not papered over.
 *
 * 2026-10-18 (the visual reset): the gallery sits on the family tint with the photo at full size (bug 7: a small
 * photo floating in a large empty box); the stock is LEGIBLE — Watchizer's two buckets with their counts ("Express ·
 * 3 in stock", "Market · 12 available", its exact words and tones) under the pill; a sold-out product shows the twin
 * StockAlertForm (Watchizer's notify-me, e-mail only) instead of a button that only toasted; `?color=&size=` from
 * the card's picker preselect the row; the type is the --bf-* scale.
 *
 * 2026-11-04 (Part 1, colour chosen by image): a colour's swatch is that row's own photo where the dashboard marked
 * one (the hex circle otherwise), choosing a colour switches the WHOLE gallery to that colour's photos (the product's
 * general photos when it has none), the picker opens on the product's own colour (core's `base_variant_id`) so it
 * never asks the shopper to choose between options that leave out what they opened, and the band/material colour
 * line of the details is hidden when the rows carry more than one colour — it describes one of them only. The
 * rules are src/lib/variantGallery.js (a twin, unit-tested).
 */

const STR = {
  en: {
    home: 'Home', inStock: 'In stock', onlyLeft: (n) => `Only ${n} left`, soldOut: 'Sold out', add: 'Add to cart', notify: 'Notify me when it’s back',
    notifySize: 'Notify me for this size', chooseBoth: 'Choose a colour and size', chooseColour: 'Choose a colour', chooseSize: 'Choose a size',
    vat: 'Incl. VAT', colour: 'Colour', size: 'Size', promises: ['Delivery within 24 hours to every governorate', INSPECT_SHORT.en, 'Free returns within 14 days — return shipping on us'], deliveryFees: (lo, hi) => `Delivery within 24 hours — EGP ${lo === hi ? lo : `${lo}–${hi}`} by governorate`,
    pickup: (stores) => `Free pickup in store — ${stores}`,
    attributes: 'Details', description: 'Description', ratings: 'Reviews', brand: 'Brand', family: 'Type', category: 'Category', gender: 'Gender', colours: 'Colours', features: 'Features', warranty: 'Warranty',
    goesWith: 'Goes with this', similar: 'Similar', seeAll: 'See all', was: 'was', added: 'Added to cart', notified: 'We’ll let you know when it’s back',
    families: { watch: 'Watch', bag: 'Bag', wallet: 'Wallet', fashion: 'Fashion', electronics: 'Electronics', perfume: 'Perfume' },
  },
  ar: {
    home: 'الرئيسية', inStock: 'متوفر', onlyLeft: (n) => `باقي ${n} فقط`, soldOut: 'نفد', add: 'أضف إلى السلة', notify: 'نبّهني عند توفره',
    notifySize: 'نبّهني لهذا المقاس', chooseBoth: 'اختر اللون والمقاس', chooseColour: 'اختر اللون', chooseSize: 'اختر المقاس',
    vat: 'شامل الضريبة', colour: 'اللون', size: 'المقاس', promises: ['توصيل خلال ٢٤ ساعة لكل المحافظات', INSPECT_SHORT.ar, 'إرجاع مجاني خلال ١٤ يوماً — شحن الإرجاع علينا'], deliveryFees: (lo, hi) => (lo === hi ? `توصيل خلال ٢٤ ساعة — ${lo} ج.م` : `توصيل خلال ٢٤ ساعة — من ${lo} إلى ${hi} ج.م حسب المحافظة`),
    pickup: (stores) => `استلام مجاني من الفرع — ${stores}`,
    attributes: 'التفاصيل', description: 'الوصف', ratings: 'التقييمات', brand: 'العلامة', family: 'الصنف', category: 'الفئة', gender: 'الجنس', colours: 'الألوان', features: 'المميزات', warranty: 'الضمان',
    goesWith: 'يناسبه', similar: 'مشابه', seeAll: 'عرض الكل', was: 'كان', added: 'أُضيف إلى السلة', notified: 'سنخبرك عند توفره',
    families: { watch: 'ساعة', bag: 'حقيبة', wallet: 'محفظة', fashion: 'أزياء', electronics: 'إلكترونيات', perfume: 'عطر' },
  },
}

const LOW_STOCK = 3

// A category's page (found by the link crawl of 2026-11-05; corrected 2026-11-14): only the first two levels have one —
// src/lib/categoryHref.js. A deeper crumb is shown as text, and "See all" goes to the nearest level that has a page.

// the page's query, as a store React reads without a hydration mismatch (above)
const noSubscription = () => () => {}
const browserQuery = () => window.location.search
const serverQuery = () => ''

export default function BfProductPage({ detail, related, pickup = null }) {
  const language = useUIStore((s) => s.language)
  const lang = language === 'ar' ? 'ar' : 'en'
  const t = STR[lang]
  // THE DELIVERY FEES FROM THE DASHBOARD (2026-11-14): the line said "EGP 100–300", typed by hand; the shop's own
  // per-governorate fees decide it now. A fee of 0 (free delivery to that governorate — the Shipping screen allows it;
  // none is 0 today) is left out of the range, so the line never reads as free shipping. Until they
  // load — and in the server HTML — the line names no amount.
  const { data: cities } = useShipping()
  const fees = (cities || []).map((c) => Number(c?.shipping_cost)).filter((n) => Number.isFinite(n) && n > 0)
  const promises = fees.length ? [t.deliveryFees(Math.min(...fees), Math.max(...fees)), ...t.promises.slice(1)] : t.promises
  const isRTL = lang === 'ar'
  const pickupInfo = useMemo(() => pickupFrom(pickup), [pickup])
  const p = detail.product
  // THE PRODUCT IS IN A LIVE HOT DEALS / FLASH SALE CAMPAIGN (item 42, 2026-11-05): the page takes that offer's theme
  // — its badge and countdown near the price, the buy buttons and accents in its colours — and gives it back the
  // second the offer ends (the Flash Sale wins when a product is in both). The layout is the same page.
  const liveOffer = useProductOffer(p?.id)
  const livePriceMap = useLivePrices()
  const variants = useMemo(() => (Array.isArray(p.variants) ? p.variants : []), [p.variants])
  // the sticky bar (phone and tablet) repeats the price and the button ONLY once the page's own button has been
  // scrolled past (above the screen), and leaves before the end of the product — it never doubles the button on
  // screen, never covers the picker before the button is reached, and never sits on the footer (it showed at all
  // times and covered the content; Michael, 2026-10-18 round 4)
  const ctaRef = useRef(null)
  const endRef = useRef(null)
  const [barOn, setBarOn] = useState(false)
  useEffect(() => {
    const cta = ctaRef.current
    const end = endRef.current
    if (!cta || !end) return undefined
    // a passive scroll check, once per frame — not an IntersectionObserver: that only fires when visibility FLIPS, so
    // a jump or a fast fling from below the button to above it (never on screen in between) left the bar off
    // (measured 2026-10-18 round 4). The header is sticky and 56 tall on phone: a button under it counts as past.
    let raf = 0
    const check = () => {
      raf = 0
      const past = cta.getBoundingClientRect().bottom <= 56
      const endSeen = end.getBoundingClientRect().top < window.innerHeight
      setBarOn(past && !endSeen)
    }
    const onScroll = () => {
      if (!raf) raf = window.requestAnimationFrame(check)
    }
    check()
    window.addEventListener('scroll', onScroll, { passive: true })
    window.addEventListener('resize', onScroll)
    return () => {
      window.removeEventListener('scroll', onScroll)
      window.removeEventListener('resize', onScroll)
      if (raf) window.cancelAnimationFrame(raf)
    }
  }, [])

  // ── the matrix: which rows exist, which colours / sizes they carry
  const colours = useMemo(() => uniq(variants.map((v) => v.color).filter(Boolean)), [variants])
  const sizes = useMemo(() => uniq(variants.map((v) => v.size).filter(Boolean)).sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0)), [variants])
  const hasColour = colours.length > 0
  const hasSize = sizes.length > 0
  // the picker OPENS on a colour (Part 1, 1.4): ?color= when a row carries it, else the product's own colour, else the
  // first colour in stock — never on nothing while the shopper is looking at one of its options
  // the card's picker hands its choice over as ?color=&size= (spec §8.6); a value no row carries is ignored. Read in the
  // BROWSER (2026-11-28, M3): this page is cached - rendered once for every visitor, without its query - so the server's
  // HTML opens on the product's own colour, and the browser's first render after hydration moves to the asked one (the
  // server's snapshot of the query is empty, the browser's is its address: no hydration mismatch). A shopper's own pick
  // wins from then on (undefined = not picked yet; a size picked off again is null).
  const search = useSyncExternalStore(noSubscription, browserQuery, serverQuery)
  const asked = new URLSearchParams(search)
  const preColor = Number(asked.get('color')) || null
  const preSize = Number(asked.get('size')) || null
  const [pickedColor, setColorId] = useState(undefined)
  const [pickedSize, setSizeId] = useState(undefined)
  const colorId = pickedColor !== undefined ? pickedColor : defaultColorId(variants, p.base_variant_id ?? null, preColor)
  const sizeId = pickedSize !== undefined ? pickedSize : preSize != null && variants.some((v) => v.size?.id === preSize) ? preSize : null
  const rowsFor = (c, s) => variants.filter((v) => (c == null || v.color?.id === c) && (s == null || v.size?.id === s))
  const chosen = variants.length ? (rowsFor(hasColour ? colorId : null, hasSize ? sizeId : null).length === 1 && (!hasColour || colorId != null) && (!hasSize || sizeId != null) ? rowsFor(hasColour ? colorId : null, hasSize ? sizeId : null)[0] : null) : null
  // a colour is "dead" when every row of it is out of stock; a size is absent for the chosen colour when no row exists
  const colourState = (c) => {
    const rows = rowsFor(c.id, hasSize ? sizeId : null)
    return { absent: rows.length === 0, dead: rows.length > 0 && rows.every((r) => !r.stock?.in_stock) }
  }
  const sizeState = (s) => {
    const rows = rowsFor(hasColour ? colorId : null, s.id)
    return { absent: rows.length === 0, out: rows.length > 0 && rows.every((r) => !r.stock?.in_stock) }
  }

  // ── price and stock follow the chosen row, else the product
  // …as they hold NOW: a campaign price follows its campaign to the second (2026-11-10)
  const price = (chosen?.price ? liveVariantPrice(chosen.price, p.price, p.id, livePriceMap) : livePrice(p.price, p.id, livePriceMap)) || {}
  const stock = chosen?.stock || p.stock || {}
  const hasSale = Boolean(price.has_sale) && Number(price.sale_amount) > 0 && Number(price.sale_amount) < Number(price.amount)
  const now = money(hasSale ? price.sale_amount : price.amount, lang, price.currency)
  const was = hasSale ? money(price.amount, lang, price.currency) : null
  // THE SEASON (2026-11-29): three added lines, each drawn by its own component and only while a season is on (the gift
  // badge at the end of the brand row, the "perfect gift" line, the gift-wrapping notice under the delivery list). The
  // price, the add-to-cart button, the photos and the delivery list do not move; with no season nothing here changes.
  const season = useSeason()
  const pct = hasSale ? price.discount_pct ?? Math.round((1 - price.sale_amount / price.amount) * 100) : null
  const expressUnits = Number(stock.express || 0)
  const marketUnits = Number(stock.market || 0)
  const units = expressUnits + marketUnits
  const inStock = Boolean(stock.in_stock)
  const low = inStock && units > 0 && units <= LOW_STOCK

  // ── CTA
  const { addItem } = useCart()
  const showToast = useToastStore((s) => s.showToast)
  const [busy, setBusy] = useState(false)
  const needs = variants.length ? (hasColour && hasSize && (colorId == null || sizeId == null) ? t.chooseBoth : hasColour && colorId == null ? t.chooseColour : hasSize && sizeId == null ? t.chooseSize : null) : null
  const onAdd = async () => {
    if (busy) return
    if (!inStock) {
      showToast?.(t.notified, 'success')
      return
    }
    setBusy(true)
    try {
      const r = await addItem({
        product_id: p.id,
        quantity: 1,
        piece_price: hasSale ? price.sale_amount : price.amount,
        type_stock: Number(stock.express) > 0 ? 'Express' : 'Market',
        name: txt(p.title, 'en'),
        ...(chosen ? { variant_id: chosen.id } : {}),
      })
      if (r && r.ok === false) showToast?.(refusedAddMessage(r, isRTL), 'error')
      else showToast?.(t.added, 'success')
    } finally {
      setBusy(false)
    }
  }

  // ── gallery — it FOLLOWS the chosen colour (Part 1, 1.2): that colour's own photos, else the product's general ones
  const allImages = useMemo(() => (Array.isArray(p.images) && p.images.length ? p.images : p.image ? [p.image] : []).filter((i) => i?.src), [p.images, p.image])
  const images = useMemo(() => galleryFor(allImages, variants, hasColour ? colorId : null), [allImages, variants, hasColour, colorId])
  // each image's recorded renditions as <source> strings, computed once per render (utils/picture.js)
  const sources = useMemo(() => new Map(images.map((img) => [img, pictureSources(img.srcset)])), [images])
  const sourcesOf = (img) => sources.get(img) ?? pictureSources(img?.srcset)
  const [slide, setSlide] = useState(0)
  const trackRef = useRef(null)
  // A programmatic move (a key, a dot, a thumb) OWNS the slide until the smooth scroll lands on it: the scroll
  // handler used to set the slide from every intermediate position, so a second key mid-scroll stepped from a
  // slide the shopper never chose (measured 2026-10-21: nine lefts from the second image landed on the fifth).
  const slideTarget = useRef(null)
  const goSlide = (i) => {
    setSlide(i)
    slideTarget.current = i
    const el = trackRef.current
    if (el) el.scrollTo({ left: el.clientWidth * i * (isRTL ? -1 : 1), behavior: 'smooth' })
  }
  // choosing a colour changes the pictures, so the gallery goes back to the first of the new set
  const chooseColour = (id) => {
    setColorId(id)
    goSlide(0)
  }
  const onScroll = () => {
    const el = trackRef.current
    if (!el || !el.clientWidth) return
    const at = Math.round(Math.abs(el.scrollLeft) / el.clientWidth)
    if (slideTarget.current !== null) {
      if (at !== slideTarget.current) return
      slideTarget.current = null
    }
    setSlide(at)
  }
  // ← → move between the images (2026-10-21): in the reading direction, wrapping, never from a field, a
  // select, the pickers (radiogroups) or an open drawer — see useGalleryKeys
  useGalleryKeys({ count: images.length, index: slide, onChange: goSlide, rtl: isRTL })
  // ── the magnifier (2026-10-22): desktop with a fine pointer only — the current slide scales 2.2× in place
  // around the cursor while it is over the frame, and leaves with it. A phone keeps its swipe and never zooms:
  // a tap raises a mouse event too, which is why the media query is read once and asked on every move.
  const [zoom, setZoom] = useState(null) // { x, y } in % of the frame while magnifying, else null
  const finePointer = useRef(false)
  useEffect(() => {
    finePointer.current = window.matchMedia('(hover: hover) and (pointer: fine) and (min-width: 1024px)').matches
  }, [])
  const onZoomMove = (e) => {
    if (!finePointer.current) return
    const r = e.currentTarget.getBoundingClientRect()
    if (!r.width || !r.height) return
    const clamp = (v) => Math.min(100, Math.max(0, v))
    setZoom({ x: clamp(((e.clientX - r.left) / r.width) * 100), y: clamp(((e.clientY - r.top) / r.height) * 100) })
  }
  const onZoomLeave = () => setZoom(null)
  // the product's tabs (2026-11-18): Description / Specifications / Reviews under the product, on every width; the star
  // line under the name and #reviews in the address open Reviews
  // the tab the page asks ProductTabs for, and how many times it asked (ProductTabs keeps the tab shown itself)
  const [tabAsk, setTabAsk] = useState({ id: null, n: 0 })
  const openReviews = (e) => {
    if (e?.preventDefault) e.preventDefault()
    setTabAsk((a) => ({ id: 'reviews', n: a.n + 1 }))
    if (window.location.hash !== '#reviews') window.history.replaceState(null, '', '#reviews')
    requestAnimationFrame(() => document.getElementById('reviews')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
  }
  useEffect(() => {
    const onHash = () => {
      if (window.location.hash === '#reviews') openReviews()
    }
    onHash()
    window.addEventListener('hashchange', onHash)
    return () => window.removeEventListener('hashchange', onHash)
  }, [])

  // ── attributes (§11.4): specs first, else the pivots, else nothing
  const specs = Array.isArray(p.specs) ? p.specs : []
  const attrs = p.attributes || {}
  const pivotRows = []
  if (p.brand?.name) pivotRows.push({ k: t.brand, v: txt(p.brand.name, lang) })
  if (p.family) pivotRows.push({ k: t.family, v: t.families[p.family] || p.family })
  if (Array.isArray(p.categories) && p.categories.length) pivotRows.push({ k: t.category, v: p.categories.map((c) => txt(c.name, lang)).join(isRTL ? '، ' : ', ') })
  if (Array.isArray(attrs.genders) && attrs.genders.length) pivotRows.push({ k: t.gender, v: attrs.genders.map((g) => txt(g.name, lang)).join(isRTL ? '، ' : ', ') })
  // the band/material colour describes ONE row when the rows carry several colours, so it is not listed then (1.5);
  // a single-colour product keeps it as it was
  const multiColour = colourCount(variants) > 1
  const allColours = [...(attrs.colors?.dial || []), ...(multiColour ? [] : [...(attrs.colors?.band || []), ...(attrs.colors?.main || [])])].filter((c, i, a) => a.findIndex((y) => y.id === c.id) === i)
  if (allColours.length) pivotRows.push({ k: t.colours, colours: allColours })
  if (Array.isArray(attrs.features) && attrs.features.length) pivotRows.push({ k: t.features, v: attrs.features.map((f) => txt(f.name, lang)).join(isRTL ? '، ' : ', ') })
  // the warranty core says the product carries (2026-11-14): its own, else a watch's brand default, else a watch's one year
  if (warrantyText(p.warranty_years, isRTL)) pivotRows.push({ k: t.warranty, v: warrantyText(p.warranty_years, isRTL, p.warranty_provider) })
  // authorized dealer for this brand on this shop (core: never on a product kept from search engines), 2026-11-14
  if (p.authorized_dealer) pivotRows.push({ k: isRTL ? 'البائع' : 'Seller', v: isRTL ? 'وكيل معتمد' : 'Authorized dealer' })
  // a spec value is a number (with a unit), a lookup ref ({id, name}), a flag or a string — never an object on screen
  const specValue = (sp) => {
    const v = sp.value
    if (v == null || v === '') return null
    // a localized text {en, ar}, or a lookup's reference {id, name} — its NAME, never its id (2026-11-14: "Material 2")
    if (typeof v === 'object') return (v.name ? txt(v.name, lang) : txt(v, lang)) || null
    if (typeof v === 'boolean') return v ? (isRTL ? 'نعم' : 'Yes') : (isRTL ? 'لا' : 'No')
    return `${v}${sp.unit ? ` ${txt(sp.unit.name, lang)}` : ''}`
  }
  const specRows = specs.map((sp) => ({ k: txt(sp.label, lang), v: specValue(sp) })).filter((r) => r.v)
  const rows = specRows.length ? [...specRows, ...pivotRows] : pivotRows

  const description = txt(p.long_description, lang) || txt(p.short_description, lang)
  // the product's approved reviews from core (2026-11-18): the only source of the star line, the tab and the markup —
  // the product's older `rating` field is no longer read
  const reviews = p.reviews ?? { count: 0, average: null, items: [] }
  const addons = related?.addons || []
  const similar = related?.similar || []
  const crumbs = Array.isArray(p.breadcrumb) ? p.breadcrumb : []

  return (
    <div className={`bf-pdp${offerClass(liveOffer)}`} dir={isRTL ? 'rtl' : 'ltr'} lang={lang} style={{ '--bf-pdp-tint': `var(--wz-${aisleTint(p.family)})` }}>
      <div className="bf-pdp__inner">
        <nav className="bf-pdp__crumb" aria-label="Breadcrumb">
          <a href={localizeHref('/', lang)}>{t.home}</a>
          {crumbs.map((c) => (
            <span key={c.id}>
              <span aria-hidden="true">/ </span>
              {categoryPage(c.path) ? <a href={localizeHref(categoryPage(c.path), lang)}>{txt(c.name, lang)}</a> : <span>{txt(c.name, lang)}</span>}
            </span>
          ))}
        </nav>
        {/* the warranty recorded in the data (D2, 2026-12-11): under the breadcrumb, above the photos */}
        <WarrantyBadge product={p} lang={lang} />

        <div className="bf-pdp__top">
          <div className="bf-gal">
            {images.length > 1 ? (
              <p className="bf-gal__sr" aria-live="polite" aria-atomic="true">{imagePosition(slide, images.length, isRTL)}</p>
            ) : null}
            <div className={`bf-gal__main${zoom ? ' is-zoomed' : ''}`} onMouseMove={onZoomMove} onMouseLeave={onZoomLeave}>
              <div className="bf-gal__track" ref={trackRef} onScroll={onScroll}>
                {(images.length ? images : [{ src: PLACEHOLDER_IMG }]).map((img, i) => (
                  <div className="bf-gal__slide" key={img.id ?? i}>
                    {/* the RECORDED renditions as a <picture> (2026-10-22), AVIF then WebP, the original the fallback */}
                    <picture className="bf-gal__picture">
                      {sourcesOf(img).avif ? <source type="image/avif" srcSet={sourcesOf(img).avif} sizes={SIZES.galleryMain} /> : null}
                      {sourcesOf(img).webp ? <source type="image/webp" srcSet={sourcesOf(img).webp} sizes={SIZES.galleryMain} /> : null}
                      <img
                        src={img.src}
                        // each photo's own alt text (2026-11-14, SEO Phase 1 item 9; productWords.js imageAlt) — it was the
                        // title on the first and "" on every other; and its size, so the space is held before it loads
                        // (the CSS still draws it at 100%)
                        alt={img.id != null ? imageAlt(p, img, i, images.length, lang) : txt(p.title, lang)}
                        {...(img.width && img.height ? { width: img.width, height: img.height } : {})}
                        loading={i === 0 ? 'eager' : 'lazy'}
                        // the first photo is the page's largest paint on both devices: fetched at high priority
                        // (2026-11-26, Core Web Vitals: LCP over 4 s in the field)
                        fetchPriority={i === 0 ? 'high' : undefined}
                        decoding="async"
                        draggable={false}
                        style={i === slide && zoom ? { transformOrigin: `${zoom.x}% ${zoom.y}%`, transform: 'scale(2.2)' } : undefined}
                      />
                    </picture>
                  </div>
                ))}
              </div>
              <GiftOfferBadge product={p} price={hasSale ? price.sale_amount : price.amount} lang={lang} />
              {!p.stock?.in_stock && !variants.length ? <span className="bf-gal__badge">{t.soldOut}</span> : null}
            </div>
            {images.length > 1 ? (
              <>
                <div className="bf-gal__dots" aria-hidden="true">
                  {images.map((img, i) => <button key={img.id ?? i} type="button" className="bf-gal__dot" aria-current={i === slide} onClick={() => goSlide(i)} tabIndex={-1} />)}
                </div>
                <div className="bf-gal__thumbs">
                  {images.map((img, i) => (
                    <button key={img.id ?? i} type="button" className="bf-gal__thumb" aria-current={i === slide} onClick={() => goSlide(i)} aria-label={`${i + 1} / ${images.length}`}>
                      <picture className="bf-gal__picture">
                        {sourcesOf(img).avif ? <source type="image/avif" srcSet={sourcesOf(img).avif} sizes={SIZES.thumbLarge} /> : null}
                        {sourcesOf(img).webp ? <source type="image/webp" srcSet={sourcesOf(img).webp} sizes={SIZES.thumbLarge} /> : null}
                        <img src={img.src} alt={img.id != null ? imageAlt(p, img, i, images.length, lang) : txt(p.title, lang)} loading="lazy" decoding="async" />
                      </picture>
                    </button>
                  ))}
                </div>
              </>
            ) : null}
          </div>

          <div className="bf-pdp__buy">
            <div className="bf-buy__brand">
              {txt(p.brand?.name, lang)}
              {season ? <GiftBadge productId={p.id} /> : null}
            </div>
            <h1 className="bf-buy__title">{txt(p.title, lang)}</h1>
            {season ? (
              // the season's line at the end of the review row (desktop): one row of the star line's own height
              <div className="ssn-starrow">
                <ReviewStarLine reviews={reviews} lang={lang} onOpen={openReviews} />
                <PerfectGift className="ssn-only-wide" />
              </div>
            ) : (
              <ReviewStarLine reviews={reviews} lang={lang} onOpen={openReviews} />
            )}
            <OfferNote offer={liveOffer} lang={lang} />
            <div className="bf-buy__price">
              <span className="bf-buy__now">{now}</span>
              {was ? <s className="bf-buy__was">{was}</s> : null}
              {pct != null ? <span className="bf-buy__pct">−{pct}%</span> : null}
            </div>
            <div className="bf-buy__vat">{t.vat}</div>

            <div className="bf-buy__stock">
              {!variants.length || chosen ? (
                inStock ? (
                  <span className={`bf-pill ${low ? 'bf-pill--alert' : 'bf-pill--ok'}`}>{low ? t.onlyLeft(units) : t.inStock}</span>
                ) : (
                  <span className="bf-pill bf-pill--out">{t.soldOut}</span>
                )
              ) : null}
              {/* how much, and which kind — Watchizer's two buckets, its words (ProductDetailClient.jsx:889–893) */}
              {(!variants.length || chosen) && inStock ? (
                <div className="bf-buy__buckets">
                  {expressUnits > 0 ? <span className="bf-bucket bf-bucket--express">{isRTL ? `إكسبريس · ${expressUnits} متاح` : `Express · ${expressUnits} in stock`}</span> : null}
                  {marketUnits > 0 ? <span className="bf-bucket bf-bucket--market">{isRTL ? `ماركت · ${marketUnits} متاح` : `Market · ${marketUnits} available`}</span> : null}
                </div>
              ) : null}
            </div>

            {hasColour ? (
              <div className="bf-opt">
                <div className="bf-opt__label">
                  {t.colour}{colorId != null ? <b>{txt(colours.find((c) => c.id === colorId)?.name, lang)}</b> : null}
                </div>
                <div className="bf-opt__colours" role="radiogroup" aria-label={t.colour}>
                  {colours.map((c) => {
                    const st = colourState(c)
                    if (st.absent) return null
                    // the swatch is the row's OWN photo where the dashboard marked one; the hex circle otherwise
                    const photo = swatchFor(allImages, variants, c.id)
                    return (
                      <button key={c.id} type="button" role="radio" aria-checked={colorId === c.id} className={`bf-opt__swatch ${photo ? 'bf-opt__swatch--photo' : ''} ${st.dead ? 'is-dead' : ''}`} style={photo ? undefined : { background: c.hex }} aria-label={`${txt(c.name, lang)}${st.dead ? ` — ${t.soldOut}` : ''}`} title={txt(c.name, lang)} onClick={() => chooseColour(colorId === c.id ? null : c.id)}>
                        {photo ? <img src={photo.src} alt={txt(c.name, lang)} loading="lazy" decoding="async" draggable={false} /> : null}
                        <span className="bf-swatch__hit" aria-hidden="true" />
                      </button>
                    )
                  })}
                </div>
              </div>
            ) : null}

            {hasSize ? (
              <div className="bf-opt">
                <div className="bf-opt__label">
                  {t.size}{sizeId != null ? <b>{txt(sizes.find((s) => s.id === sizeId)?.name, 'en')}</b> : null}
                </div>
                <div className="bf-opt__sizes" role="radiogroup" aria-label={t.size}>
                  {sizes.map((s) => {
                    const st = sizeState(s)
                    // a size is a code, not a word: the English label in both languages (AR-SIZE-TRANSLITERATED, 2026-10-18)
                    const sname = txt(s.name, 'en')
                    return (
                      <button key={s.id} type="button" role="radio" aria-checked={sizeId === s.id} className={`bf-opt__size ${st.out ? 'is-out' : ''} ${st.absent ? 'is-absent' : ''}`} aria-label={`${sname}${st.out ? ` — ${t.soldOut}` : ''}`} onClick={() => setSizeId(sizeId === s.id ? null : s.id)}>
                        {sname}
                      </button>
                    )
                  })}
                </div>
                {chosen && !chosen.stock?.in_stock ? <div className="bf-opt__hint">{t.notifySize}</div> : null}
              </div>
            ) : null}

            <div className="bf-buy__cta" id="notify" ref={ctaRef}>
              {!inStock && !needs ? (
                // sold out: Watchizer's notify-me form (e-mail only, §18), not a button that only toasted
                <StockAlertForm productId={p.id} isRTL={isRTL} />
              ) : (
                <button type="button" className="bf-cta" disabled={Boolean(needs) || busy} onClick={onAdd}>
                  {needs ? needs : t.add}
                </button>
              )}
            </div>
            {/* phones: the season's line sits BELOW the add-to-cart button, so the price and the button keep their places */}
            {season ? <PerfectGift className="ssn-only-phone" /> : null}

            <ul className="bf-buy__promises">
              {promises.map((line) => <li key={line}>{line}</li>)}
              {/* pick up in store (click & collect, 2026-11-14): only while the shop offers it — the page's server read */}
              {pickupInfo.enabled ? <li>{t.pickup(storeNames(pickupInfo, isRTL))}</li> : null}
            </ul>
            {season ? <GiftWrapNotice format={(amount) => money(amount, lang, price.currency)} /> : null}
          </div>
        </div>

        {(() => {
          const total = Number(reviews.count || 0)
          const tabs = [
            ...(description ? [{ id: 'desc', label: t.description, panel: <div className="bf-desc__text">{description}</div> }] : []),
            ...(rows.length
              ? [{
                  id: 'specs',
                  label: isRTL ? 'المواصفات' : 'Specifications',
                  panel: (
                    <dl className="bf-attrs__grid">
                      {rows.map((r, i) => (
                        <div className="bf-attrs__row" key={`${r.k}-${i}`}>
                          <dt>{r.k}</dt>
                          <dd>
                            {r.colours ? r.colours.map((c) => <span key={c.id} title={txt(c.name, lang)}><span className="bf-attrs__dot" style={{ background: c.hex }} /> {txt(c.name, lang)}</span>) : r.v}
                          </dd>
                        </div>
                      ))}
                    </dl>
                  ),
                }]
              : []),
            {
              id: 'reviews',
              label: `${t.ratings}${total > 0 ? ` (${total})` : ''}`,
              panel: <ReviewsPanel reviews={reviews} form={p.review_form} productId={p.id} lang={lang} />,
            },
          ]
          return (
            <ProductTabs
              id="reviews"
              tabs={tabs}
              active={tabAsk.id && tabs.some((x) => x.id === tabAsk.id) ? tabAsk.id : tabs[0].id}
              request={tabAsk.n}
              isRTL={isRTL}
              label={isRTL ? 'تفاصيل المنتج' : 'Product details'}
            />
          )
        })()}

        <div className="bf-pdp__rails">
          <BfRail title={t.goesWith} cards={addons} lang={lang} seeAllHref={nearestCategoryPage(addons[0]?.primary_category?.path)} />
          <BfRail title={t.similar} cards={similar} lang={lang} seeAllHref={nearestCategoryPage(p.primary_category?.path)} />
        </div>
        {/* the end of the product: once it is on screen the sticky bar leaves (it never covers the footer) */}
        <div className="bf-pdp__end" ref={endRef} aria-hidden="true" />
      </div>

      <div className={`bf-pdp__bar ${barOn ? 'is-on' : ''}`} aria-hidden={!barOn}>
        <span className="bf-buy__now">{now}</span>
        {!inStock && !needs ? (
          <a className="bf-cta bf-cta--secondary" href="#notify">{t.notify}</a>
        ) : (
          <button type="button" className="bf-cta" disabled={Boolean(needs) || busy} onClick={onAdd}>
            {needs ? needs : t.add}
          </button>
        )}
      </div>
    </div>
  )
}

function uniq(refs) {
  const seen = new Set()
  return refs.filter((r) => (seen.has(r.id) ? false : (seen.add(r.id), true)))
}
