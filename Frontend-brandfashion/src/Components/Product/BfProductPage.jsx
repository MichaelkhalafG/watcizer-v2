'use client'
import { useEffect, useMemo, useRef, useState } from 'react'
import { useUIStore } from '@/src/Store/uiStore'
import { useToastStore } from '@/src/Store/toastStore'
import useCart from '@/src/Hooks/useCart'
import { refusedAddMessage } from '@/src/Store/cartStore'
import { txt, money } from '@/src/lib/cardData'
import { livePrice } from '@/src/lib/campaign'
import { useLivePrices } from '@/src/Hooks/queries/usePromo'
import { aisleTint } from '@/src/lib/aisleTint'
import { PLACEHOLDER_IMG } from '@/src/utils/imageUrl'
import { pictureSources, SIZES } from '@/src/utils/picture'
import useGalleryKeys, { imagePosition } from '@/src/Hooks/useGalleryKeys'
import { firstPhotoOf, galleryOf, opensOn } from '@/src/lib/productGroup'
import GroupOptions, { GroupChosen } from '@/src/Components/Group/GroupOptions'
import { trackViewContent } from '@/src/scripts/pixels'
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
 *  • PRODUCT GROUPS (2 Jan 2027): a product that comes in several colours or sizes is several products, each with its own
 *    page. Where the old colour and size picker stood, GroupOptions shows the others: on a product's page each is a link
 *    to that product; on the group's own page (`detail.group.page`, the same page with the group's title and every
 *    product's photos in one gallery) choosing one changes the price, stock, specs, reviews and the photo shown.
 *  • attributes (§11.4) degrade: specs → the pivots (brand, family, categories, gender, colours, features) →
 *    nothing (the block is not rendered and the description moves up).
 *  • out of stock is NOT dimmed (§21): the badge is a filled ink-3 pill, the CTA a secondary "Notify me".
 *  • no price-changed notice (§19-8), no authenticity line (§19-2), no size guide link, no empty stars (§11.3).
 *
 * 2026-10-18 (the visual reset): the gallery sits on the family tint with the photo at full size (bug 7: a small
 * photo floating in a large empty box); the stock is LEGIBLE — Watchizer's two buckets with their counts ("Express ·
 * 3 in stock", "Market · 12 available", its exact words and tones) under the pill; a sold-out product shows the twin
 * StockAlertForm (Watchizer's notify-me, e-mail only) instead of a button that only toasted; the type is the --bf-* scale.
 */

const STR = {
  en: {
    home: 'Home', inStock: 'In stock', onlyLeft: (n) => `Only ${n} left`, soldOut: 'Sold out', add: 'Add to cart', notify: 'Notify me when it’s back',
    vat: 'Incl. VAT', promises: ['Delivery within 24 hours to every governorate', INSPECT_SHORT.en, 'Free returns within 14 days — return shipping on us'], deliveryFees: (lo, hi) => `Delivery within 24 hours — EGP ${lo === hi ? lo : `${lo}–${hi}`} by governorate`,
    pickup: (stores) => `Free pickup in store — ${stores}`,
    attributes: 'Details', description: 'Description', ratings: 'Reviews', brand: 'Brand', family: 'Type', category: 'Category', gender: 'Gender', colours: 'Colours', features: 'Features', warranty: 'Warranty',
    goesWith: 'Goes with this', similar: 'Similar', seeAll: 'See all', was: 'was', added: 'Added to cart', notified: 'We’ll let you know when it’s back',
    families: { watch: 'Watch', bag: 'Bag', wallet: 'Wallet', fashion: 'Fashion', electronics: 'Electronics', perfume: 'Perfume' },
  },
  ar: {
    home: 'الرئيسية', inStock: 'متوفر', onlyLeft: (n) => `باقي ${n} فقط`, soldOut: 'نفد', add: 'أضف إلى السلة', notify: 'نبّهني عند توفره',
    vat: 'شامل الضريبة', promises: ['توصيل خلال ٢٤ ساعة لكل المحافظات', INSPECT_SHORT.ar, 'إرجاع مجاني خلال ١٤ يوماً — شحن الإرجاع علينا'], deliveryFees: (lo, hi) => (lo === hi ? `توصيل خلال ٢٤ ساعة — ${lo} ج.م` : `توصيل خلال ٢٤ ساعة — من ${lo} إلى ${hi} ج.م حسب المحافظة`),
    pickup: (stores) => `استلام مجاني من الفرع — ${stores}`,
    attributes: 'التفاصيل', description: 'الوصف', ratings: 'التقييمات', brand: 'العلامة', family: 'الصنف', category: 'الفئة', gender: 'الجنس', colours: 'الألوان', features: 'المميزات', warranty: 'الضمان',
    goesWith: 'يناسبه', similar: 'مشابه', seeAll: 'عرض الكل', was: 'كان', added: 'أُضيف إلى السلة', notified: 'سنخبرك عند توفره',
    families: { watch: 'ساعة', bag: 'حقيبة', wallet: 'محفظة', fashion: 'أزياء', electronics: 'إلكترونيات', perfume: 'عطر' },
  },
}

const LOW_STOCK = 3

// A category's page (found by the link crawl of 2026-11-05; corrected 2026-11-14): only the first two levels have one —
// src/lib/categoryHref.js. A deeper crumb is shown as text, and "See all" goes to the nearest level that has a page.

/** A product's page, or a group's: there the product chosen is the page's own state, and everything below is that product's. */
export default function BfProductPage(props) {
  return props.detail?.group?.page ? <GroupPage {...props} /> : <ProductView {...props} />
}

function GroupPage({ detail, related, pickup }) {
  const group = detail.group
  const [picked, setPicked] = useState(null)
  const product = group.details[picked] || group.details[opensOn(group)] || detail.product
  // the events name the product on the screen: once when the page opens, again when another is chosen
  const seen = useRef(null)
  useEffect(() => {
    if (seen.current === product.id) return
    seen.current = product.id
    const price = product.price || {}
    trackViewContent({ id: product.content_id ?? product.id, name: txt(product.title, 'en'), value: Number(price.has_sale ? price.sale_amount : price.amount) || 0, productId: product.id })
  }, [product])
  return <ProductView detail={{ product, group }} related={related} pickup={pickup} onPick={setPicked} />
}

function ProductView({ detail, related, pickup = null, onPick = null }) {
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
  const group = detail.group || null
  const whole = group?.page ? group : null // the group's own page
  // THE PRODUCT IS IN A LIVE HOT DEALS / FLASH SALE CAMPAIGN (item 42, 2026-11-05): the page takes that offer's theme
  // — its badge and countdown near the price, the buy buttons and accents in its colours — and gives it back the
  // second the offer ends (the Flash Sale wins when a product is in both). The layout is the same page.
  const liveOffer = useProductOffer(p?.id)
  const livePriceMap = useLivePrices()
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

  // ── price and stock
  // …as they hold NOW: a campaign price follows its campaign to the second (2026-11-10)
  const price = livePrice(p.price, p.id, livePriceMap) || {}
  const stock = p.stock || {}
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
      })
      if (r && r.ok === false) showToast?.(refusedAddMessage(r, isRTL), 'error')
      else showToast?.(t.added, 'success')
    } finally {
      setBusy(false)
    }
  }

  // ── gallery: the product's photos; on a group's page every product's, in one row
  const images = useMemo(() => {
    if (whole) return galleryOf(whole)
    return (Array.isArray(p.images) && p.images.length ? p.images : p.image ? [p.image] : []).filter((i) => i?.src)
  }, [whole, p.images, p.image])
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
  // choosing another product of the group moves the gallery to its photos
  const choose = (id) => {
    onPick(id)
    const at = firstPhotoOf(images, whole, id)
    if (at !== slide) goSlide(at)
  }
  // a photo's words: on a group's page those of the product it shows, and its place among that product's own
  const altOf = (img, i) => (img.owner ? imageAlt(img.owner, img, img.at, img.of, lang) : img.id != null ? imageAlt(p, img, i, images.length, lang) : txt(p.title, lang))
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
  const allColours = [...(attrs.colors?.dial || []), ...(attrs.colors?.band || []), ...(attrs.colors?.main || [])].filter((c, i, a) => a.findIndex((y) => y.id === c.id) === i)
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

  const description = txt(p.long_description, lang) || (whole && txt(whole.description, lang)) || txt(p.short_description, lang)
  // the group's own words, above the chosen product's
  const intro = whole ? txt(whole.description, lang) : ''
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
                        alt={altOf(img, i)}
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
              {!p.stock?.in_stock ? <span className="bf-gal__badge">{t.soldOut}</span> : null}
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
                        <img src={img.src} alt={altOf(img, i)} loading="lazy" decoding="async" />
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
            <h1 className="bf-buy__title">{txt(whole ? whole.title : p.title, lang)}</h1>
            {whole ? <GroupChosen group={whole} selected={p.id} lang={lang} /> : null}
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
              {inStock ? (
                <span className={`bf-pill ${low ? 'bf-pill--alert' : 'bf-pill--ok'}`}>{low ? t.onlyLeft(units) : t.inStock}</span>
              ) : (
                <span className="bf-pill bf-pill--out">{t.soldOut}</span>
              )}
              {/* how much, and which kind — Watchizer's two buckets, its words (ProductDetailClient.jsx:889–893) */}
              {inStock ? (
                <div className="bf-buy__buckets">
                  {expressUnits > 0 ? <span className="bf-bucket bf-bucket--express">{isRTL ? `إكسبريس · ${expressUnits} متاح` : `Express · ${expressUnits} in stock`}</span> : null}
                  {marketUnits > 0 ? <span className="bf-bucket bf-bucket--market">{isRTL ? `ماركت · ${marketUnits} متاح` : `Market · ${marketUnits} available`}</span> : null}
                </div>
              ) : null}
            </div>

            {group ? <GroupOptions group={group} selected={p.id} onPick={whole ? choose : null} lang={lang} /> : null}

            <div className="bf-buy__cta" id="notify" ref={ctaRef}>
              {!inStock ? (
                // sold out: Watchizer's notify-me form (e-mail only, §18), not a button that only toasted
                <StockAlertForm key={p.id} productId={p.id} isRTL={isRTL} />
              ) : (
                <button type="button" className="bf-cta" disabled={busy} onClick={onAdd}>
                  {t.add}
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
            ...(description ? [{ id: 'desc', label: t.description, panel: (
              <div className="bf-desc__text">
                {intro && intro !== description ? <p>{intro}</p> : null}
                {description}
              </div>
            ) }] : []),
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
              panel: <ReviewsPanel key={p.id} reviews={reviews} form={p.review_form} productId={p.id} lang={lang} />,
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
        {!inStock ? (
          <a className="bf-cta bf-cta--secondary" href="#notify">{t.notify}</a>
        ) : (
          <button type="button" className="bf-cta" disabled={busy} onClick={onAdd}>
            {t.add}
          </button>
        )}
      </div>
    </div>
  )
}
