'use client'
import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import Link from '@/src/Components/LocaleLink'
import { PLACEHOLDER_IMG } from '@/src/utils/imageUrl'
import { pictureSources, optimized, optimizedSet, SIZES, CARD_MAX } from '@/src/utils/picture'
import { txt, money, cardColours, cardVariants, isNewProduct } from '@/src/lib/cardData'
import { useRenderNow } from '@/src/lib/renderClock'
import { getItemKey } from '@/src/Hooks/useCart'
import { cartStore, refusedAddMessage } from '@/src/Store/cartStore'
import { useToastStore } from '@/src/Store/toastStore'
import { useLivePrices, useProductOffer } from '@/src/Hooks/queries/usePromo'
import { livePrice } from '@/src/lib/campaign'
import OfferStrip, { offerClass } from '@/src/Components/Promo/OfferStrip'
import { GiftPickTag } from '@/src/Components/Season/SeasonProduct'
import GiftOfferBadge from '../Gifts/GiftOfferBadge'
import './BfProductCard.css'
import { productPath } from '../../utils/productUrl'

/*
 * The Brand Fashion product card — direction C "Shelf", BRAND_FASHION_UI_SPEC v2.11 §8 (B3; re-cut in the
 * visual reset of 2026-10-18 on Watchizer's face).
 *
 * Data: a v2 card row (`/v2/{storefront}/products` → `data[]`, `home`, `related`) or a v2 detail, or the
 * legacy row Watchizer's listing hands its card, mapped by `fromLegacyCard` (ProductCard.jsx). Both carry
 * id, slug, family, title{}, brand{name{}}, image{src}, hover_image{src}, price{}, stock{express, market,
 * in_stock}, the DESCRIPTIVE `colors[]` and the SELECTABLE `variants[]`.
 *
 * What is on it, in order (§8.1): photo on the aisle tint (the second photo on hover, desktop) → at most one
 * badge (sold out › new — "new" is Watchizer's 30-day rule unless the caller decides) → brand → 2-line title →
 * the descriptive colours AS TEXT ("Black, Gold" — they describe, so they never look like a choice; on a card
 * with a picker this line names the chosen or previewed colour instead) → price + struck old price + red −% →
 * the stock KIND (Express / Market, Watchizer's words) → the button. No rating until 10 (§8.3). No wishlist, no
 * stock count, no delivery promise (§8.4).
 *
 * The picker (§8.6), only on a product with variant rows, is laid OVER THE PHOTO's bottom edge (Option A,
 * 2026-10-18 afternoon) and takes no room in the card, so every card in a row is the same height: colour
 * swatches in ONE tab — the card's white body rising into the photo's corner (round 4) — a ring on the chosen one, a slash on a colour out in every size; the size row rises
 * above them when the card is engaged — hover or focus on a hover device, a swatch tap on touch (`engaged`) —
 * and shows THAT colour's sizes, a sold-out size struck; a product with sizes and no colours shows its sizes at
 * rest. On touch the first in-stock colour is chosen on arrival and a tap chooses another.
 *
 * Every link on the card is the twin LocaleLink (next/link): a client-side navigation, so coming BACK from a
 * product restores the listing's scroll position — Watchizer's card's behaviour (2026-10-18 night run: a plain
 * <a> had lost it, measured 1,500 → 0). Size labels render in ENGLISH in both languages (a size is a code, not a
 * word — "S", "36mm"; the lookup's Arabic rows are transliterations); colour names stay translated.
 *
 * Tab stops: the card link, the swatch group (one stop, arrows move inside it), each size (a link to the
 * product page with that choice), the button. A product with variants cannot be added from the card today
 * (compat refuses a variant product at the cart — B7's gate), so its button is "Choose options" and leads to
 * the product page with the chosen colour; a sold-out product's "Notify me" leads to the product page's
 * notify form. Nothing on a card claims to do what it cannot.
 */

const STR = {
  en: {
    add: 'Add to cart', notify: 'Notify me', options: 'Choose options', soldOut: 'Sold out', isNew: 'New', was: 'was', colours: 'Colours', colour: 'Colour', size: 'Size',
    qty: 'Quantity', minus: 'Remove one', plus: 'Add one', express: 'Express', market: 'Market', outSize: 'out of stock, notify me', deadColour: 'sold out', more: (n) => `+${n}`,
  },
  ar: {
    add: 'أضف إلى السلة', notify: 'نبّهني', options: 'اختر المقاس واللون', soldOut: 'نفد', isNew: 'جديد', was: 'كان', colours: 'الألوان', colour: 'اللون', size: 'المقاس',
    qty: 'الكمية', minus: 'أنقص واحدًا', plus: 'أضف واحدًا', express: 'إكسبريس', market: 'ماركت', outSize: 'نفد، نبّهني', deadColour: 'نفد', more: (n) => `+${n}`,
  },
}

// many colours: the card shows this many swatches, then "+N" to the product page (the CSS cap must match:
// `.bf-pick__dot:nth-child(n + 6)` and, on a phone, `(n + 4)`)
const DOTS_DESKTOP = 5
const DOTS_PHONE = 3
const MORE_COLOURS = { en: (n) => `${n} more colours`, ar: (n) => `ألوان أخرى: ${n}` }

const uniq = (refs) => {
  const seen = new Set()
  return refs.filter((r) => r && !seen.has(r.id) && (seen.add(r.id), true))
}

export default function BfProductCard({
  product,
  lang = 'en',
  density = 'comfortable',
  showRating = false,
  isNew,
  href,
  onAdd,
  // a listing's first row (the performance pass, 2026-11-05): its photos are the page's largest paint — not lazy,
  // and the very first asked for before everything else
  eager = false,
  first = false,
}) {
  // The stepper IS the cart line (2026-10-19): it shows the cart's quantity for this product and every tap
  // writes it. It used to be a local number — after the first add, + and − changed the card and not the cart.
  // ...but only THIS card's line (2026-11-13): useCart() subscribed every card to the whole cart, so one add re-rendered
  // every card on the page. The store hands back the same line object until that line changes.
  const pid = product?.id ?? null
  const line = useSyncExternalStore(
    cartStore.subscribe,
    () => (pid === null ? null : (cartStore.getSnapshot()?.cart_item || []).find((i) => i.product_id === pid && !i.variant_id) ?? null),
    () => null,
  )
  const { addItem, updateQuantity } = cartStore
  // in a live Hot Deals / Flash Sale campaign (item 41): the card takes that offer's look; null the second it ends
  const offer = useProductOffer(product?.id)
  const showToast = useToastStore((s) => s.showToast)
  const qty = line?.quantity ?? 0
  const [broken, setBroken] = useState(false)
  const variants = useMemo(() => cardVariants(product), [product])
  const colourRefs = useMemo(() => uniq(variants.map((v) => v.color)), [variants])
  const sizeRefs = useMemo(() => uniq(variants.map((v) => v.size)).sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0)), [variants])
  const [chosen, setChosen] = useState(() => (colourRefs.find((c) => variants.some((v) => v.color?.id === c.id && v.in_stock)) ?? colourRefs[0])?.id ?? null)
  const [preview, setPreview] = useState(null)
  // touch has no hover: a swatch tap "engages" the card and the size row rises over the photo (desktop: hover/focus, CSS)
  const [engaged, setEngaged] = useState(false)
  const groupRef = useRef(null)
  // the second photo is shown on hover only once it has LOADED (is-ready); a file complete before hydration never
  // fires onLoad, so the effect reads its state too (2026-10-22, see BfProductCard.css)
  const hoverRef = useRef(null)
  const [hoverReady, setHoverReady] = useState(false)
  useEffect(() => {
    const el = hoverRef.current
    setHoverReady(!!(el && el.complete && el.naturalWidth > 0))
  }, [product?.hover_image?.src])
  const livePriceMap = useLivePrices()
  // "New" is measured from the page's render time, not the browser's (src/lib/renderClock.jsx: a cached page is minutes old)
  const renderNow = useRenderNow()
  if (!product) return null
  const t = STR[lang] ?? STR.en
  const dir = lang === 'ar' ? 'rtl' : 'ltr'

  const title = txt(product.title, lang)
  const brand = txt(product.brand?.name, lang)
  // the price as it holds now: a campaign price follows its campaign to the second (2026-11-10)
  const price = livePrice(product.price ?? {}, product.id, livePriceMap) ?? {}
  const hasSale = Boolean(price.has_sale) && Number(price.sale_amount) > 0 && Number(price.sale_amount) < Number(price.amount)
  const now = money(hasSale ? price.sale_amount : price.amount, lang, price.currency)
  const was = hasSale ? money(price.amount, lang, price.currency) : null
  const pct = hasSale ? (price.discount_pct ?? Math.round((1 - price.sale_amount / price.amount) * 100)) : null
  const soldOut = !product.stock?.in_stock
  const fresh = typeof isNew === 'boolean' ? isNew : isNewProduct(product.created_at, renderNow)
  // one badge at a time, enforced here: sold out › new (§8.3)
  const badge = soldOut ? 'sold-out' : fresh ? 'new' : null
  // the stock KIND, Watchizer's two words and tones (ProductCard.jsx:90); the count lives on the product page (§8.4)
  const kind = soldOut ? null : Number(product.stock?.express) > 0 ? 'express' : Number(product.stock?.market) > 0 ? 'market' : null

  // the ground behind the photo is the page's white (2026-10-22, the owner's call): no family tint and no blend;
  // the card's own hairline border keeps its edge on the white page. The `tintMode` / `ground` props callers still
  // pass decide nothing now and are ignored.

  const colours = cardColours(product)
  const colourNames = colours.map((c) => txt(c.name, lang)).filter(Boolean)
  const shownNames = colourNames.slice(0, 3)
  const src = !broken && product.image?.src ? product.image.src : PLACEHOLDER_IMG
  const isPhoto = src !== PLACEHOLDER_IMG
  const hoverSrc = isPhoto && product.hover_image?.src && product.hover_image.src !== src ? product.hover_image.src : null
  // the RECORDED renditions of each photo (image.srcset, 2026-10-22): a <picture> offers exactly these, AVIF then
  // WebP, with the 1200 px original as the fallback; a photo with none is the plain <img> it was
  const coverSources = isPhoto ? pictureSources(product.image?.srcset, CARD_MAX) : { avif: null, webp: null }
  const hoverSources = hoverSrc ? pictureSources(product.hover_image?.srcset, CARD_MAX) : { avif: null, webp: null }
  // a second photo with no recorded rendition: the optimiser's copy at the card's size, as for the cover — measured
  // on a category page, the second photos alone were 1.2 MB of 1200 px files for 190 px tiles (the performance pass)
  const hoverPlain = !!hoverSrc && !hoverSources.avif && !hoverSources.webp
  const link = href ?? productPath(product.slug)

  // ── the picker (only with variant rows, §11.5 / §8.6)
  const hasPicker = variants.length > 0
  const shownColour = hasPicker ? (preview ?? chosen) : null
  const rowsFor = (cid) => variants.filter((v) => cid == null || v.color?.id === cid)
  const colourDead = (cid) => rowsFor(cid).every((v) => !v.in_stock)
  const sizesShown = sizeRefs.filter((s) => rowsFor(shownColour).some((v) => v.size?.id === s.id))
  const sizeOut = (sid) => rowsFor(shownColour).filter((v) => v.size?.id === sid).every((v) => !v.in_stock)
  const withChoice = (sid) => {
    const p = new URLSearchParams()
    if (shownColour != null) p.set('color', String(shownColour))
    if (sid != null) p.set('size', String(sid))
    const q = p.toString()
    return q ? `${link}${link.includes('?') ? '&' : '?'}${q}` : link
  }
  // arrows move through the VISIBLE swatches (the cap hides the rest; a hidden button cannot take focus)
  const onGroupKey = (e) => {
    const radios = [...(groupRef.current?.querySelectorAll('[role=radio]') ?? [])].filter((el) => el.offsetParent !== null)
    if (!radios.length) return
    const i = Math.max(0, radios.findIndex((el) => el.getAttribute('aria-checked') === 'true'))
    let next = null
    if (e.key === 'ArrowRight' || e.key === 'ArrowDown') next = (i + 1) % radios.length
    if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') next = (i - 1 + radios.length) % radios.length
    if (next == null) return
    e.preventDefault()
    const ref = colourRefs[Number(radios[next].dataset.i)]
    if (ref) setChosen(ref.id)
    radios[next].focus()
  }


  const rating = product.rating ?? {}
  const showStars = showRating && Number(rating.count) >= 10

  // A caller's onAdd wins (Watchizer's listing adapter, ProductCard.jsx); without one — the home and the product
  // page's rails — the card adds itself, on the same rule (the effective price, the refusal said in a toast).
  // It used to fall back to `true`: the rails' button showed "1" and added nothing.
  const refused = (r) => {
    if (r && r.ok === false) {
      showToast?.(refusedAddMessage(r, lang === 'ar'), 'error')
      return true
    }
    return false
  }
  const add = async (e) => {
    e.preventDefault()
    if (soldOut || hasPicker) return
    if (onAdd) {
      await onAdd(product)
      return
    }
    const r = await addItem({ product_id: product.id, quantity: 1, piece_price: hasSale ? price.sale_amount : price.amount, name: txt(product.title, 'en') })
    refused(r)
  }
  const step = async (by) => {
    if (!line) return
    refused(await updateQuantity(getItemKey(line), qty + by))
  }

  return (
    <article className={`bf-card ${density === 'compact' ? 'bf-card--compact' : ''} ${soldOut ? 'is-sold-out' : ''} ${hasPicker ? 'has-picker' : ''} ${engaged ? 'is-engaged' : ''}${offerClass(offer)}`} dir={dir} lang={lang} data-family={product.family}>
      {/* named by its own text (2026-11-17, Lighthouse label-content-name-mismatch): an aria-label that left out the colours
          and the discount failed; the words a screen reader needs and the eye does not — "was", the badge — are sr-only */}
      <Link className="bf-card__link" href={link}>
        {/* `cut_mask` (the home's blended sliders only, 2026-11-05): the mask of this photo's white studio background.
            The photo is drawn as it is; the mask lets the slider's colour show where the white was (homeZone.css). */}
        <div className={`bf-card__tile${product.cut_mask && isPhoto ? ' hl-cut' : ''}`} style={product.cut_mask && isPhoto ? { '--cut': `url("${product.cut_mask}")` } : undefined} aria-hidden="true">
          {/* in a live Hot Deals / Flash Sale campaign: the offer's strip over the foot of the photo box (item 41) */}
          <OfferStrip offer={offer} lang={lang} />
          {/* the season's "Gift pick" tag on a product the team flagged; nothing with no season */}
          <GiftPickTag productId={product.id} />
          <GiftOfferBadge product={product} price={hasSale ? price.sale_amount : price.amount} lang={lang} />
          <picture className="bf-card__picture">
            {coverSources.avif ? <source type="image/avif" srcSet={coverSources.avif} sizes={SIZES.cardDense} /> : null}
            {coverSources.webp ? <source type="image/webp" srcSet={coverSources.webp} sizes={SIZES.cardDense} /> : null}
            {/* a photo with no recorded rendition: the optimiser's copy at the card's size, never the 1200 px master */}
            <img
              className={`bf-card__img hl-cut__img ${isPhoto ? 'is-photo' : 'is-placeholder'}`}
              src={isPhoto && !coverSources.avif && !coverSources.webp ? optimized(src) : src}
              srcSet={isPhoto && !coverSources.avif && !coverSources.webp ? optimizedSet(src) : undefined}
              // the product's name, as Watchizer's cards say it (2026-11-14, SEO Phase 1 item 9: 0 of 2,219 card images on
              // the brand, category, sub-type and grade pages had any); the placeholder and the hover copy stay silent
              alt={isPhoto ? title : ''}
              loading={eager ? 'eager' : 'lazy'}
              fetchPriority={first ? 'high' : undefined}
              decoding="async"
              onError={() => setBroken(true)}
            />
          </picture>
          {hoverSrc ? (
            // the second photo, crossfaded in on hover (desktop) inside its own wrapper on the page's white (T1, round 4),
            // and only once it has loaded (is-ready): a lazy file that arrives after every cover on the page —
            // until then the hover painted an empty tile over the first photo (measured 2026-10-22)
            <span className={`bf-card__ph2${hoverReady ? ' is-ready' : ''}`}>
              <picture className="bf-card__picture">
                {hoverSources.avif ? <source type="image/avif" srcSet={hoverSources.avif} sizes={SIZES.cardDense} /> : null}
                {hoverSources.webp ? <source type="image/webp" srcSet={hoverSources.webp} sizes={SIZES.cardDense} /> : null}
                <img
                  ref={hoverRef}
                  className="bf-card__img bf-card__img--hover is-photo"
                  src={hoverPlain ? optimized(hoverSrc) : hoverSrc}
                  srcSet={hoverPlain ? optimizedSet(hoverSrc) : undefined}
                  // the second photo says so (2026-11-28, Bing: about 420 images with an empty alt); the tile is aria-hidden,
                  // so this is for search engines only
                  alt={title ? `${title}${lang === 'ar' ? '، صورة أخرى' : ', another view'}` : ''}
                  loading="lazy"
                  decoding="async"
                  onLoad={() => setHoverReady(true)}
                />
              </picture>
            </span>
          ) : null}
          {badge ? <span className={`bf-card__badge bf-card__badge--${badge}`}>{badge === 'sold-out' ? t.soldOut : t.isNew}</span> : null}
        </div>
        <div className="bf-card__body">
          {soldOut || badge === 'new' ? <span className="wz-sr-only">{soldOut ? t.soldOut : t.isNew}, </span> : null}
          <div className="bf-card__brand">{brand}</div>
          <h3 className="bf-card__title">{title}</h3>
          <div className="bf-card__colours">
            {hasPicker && colourRefs.length ? (
              txt(colourRefs.find((c) => c.id === (preview ?? chosen))?.name, lang)
            ) : shownNames.length ? (
              <>
                {shownNames.join(lang === 'ar' ? '، ' : ', ')}
                {colourNames.length > 3 ? <span className="bf-card__more"> {t.more(colourNames.length - 3)}</span> : null}
              </>
            ) : null}
          </div>
          <div className="bf-card__price">
            <span className="bf-card__now">{now}</span>
            <span className="bf-card__old">
              {was ? (
                <s className="bf-card__was">
                  <span className="wz-sr-only">{t.was} </span>
                  {was}
                </s>
              ) : null}
              {pct != null ? <span className="bf-card__pct">−{pct}%</span> : null}
            </span>
          </div>
          <div className={`bf-card__kind ${kind ? `bf-card__kind--${kind}` : ''}`}>{kind ? t[kind] : ''}</div>
          {showStars ? <div className="bf-card__rating">★ {Number(rating.avg).toFixed(1)} ({rating.count})</div> : null}
        </div>
      </Link>

      {hasPicker ? (
        <div className={`bf-pick ${colourRefs.length ? '' : 'bf-pick--sizes-only'}`} aria-label={t.options}>
          <div className="bf-pick__tab">
          {colourRefs.length ? (
            <div className="bf-pick__row">
            <div className="bf-pick__colours" role="radiogroup" aria-label={t.colour} ref={groupRef} onKeyDown={onGroupKey} onMouseLeave={() => setPreview(null)}>
              {colourRefs.map((c, idx) => {
                const dead = colourDead(c.id)
                const on = chosen === c.id
                const cname = txt(c.name, lang)
                return (
                  <button
                    key={c.id}
                    type="button"
                    role="radio"
                    aria-checked={on}
                    tabIndex={on ? 0 : -1}
                    className={`bf-pick__dot ${dead ? 'is-dead' : ''} ${preview === c.id ? 'is-preview' : ''}`}
                    style={{ background: c.hex }}
                    data-i={idx}
                    data-name={dead ? `${cname} — ${t.deadColour}` : cname}
                    aria-label={dead ? `${cname}, ${t.deadColour}` : cname}
                    onMouseEnter={() => setPreview(c.id)}
                    onFocus={() => setPreview(c.id)}
                    onBlur={() => setPreview(null)}
                    onClick={() => {
                      setChosen(c.id)
                      setEngaged(true)
                    }}
                  />
                )
              })}
            </div>
            {colourRefs.length > DOTS_DESKTOP ? (
              <Link className="bf-pick__more bf-pick__more--desktop" href={link} aria-label={(MORE_COLOURS[lang] ?? MORE_COLOURS.en)(colourRefs.length - DOTS_DESKTOP)}>
                +{colourRefs.length - DOTS_DESKTOP}
              </Link>
            ) : null}
            {colourRefs.length > DOTS_PHONE ? (
              <Link className="bf-pick__more bf-pick__more--phone" href={link} aria-label={(MORE_COLOURS[lang] ?? MORE_COLOURS.en)(colourRefs.length - DOTS_PHONE)}>
                +{colourRefs.length - DOTS_PHONE}
              </Link>
            ) : null}
            </div>
          ) : null}
          {sizesShown.length ? (
            <div className="bf-pick__sizes" aria-label={t.size} aria-live="polite">
              {sizesShown.map((s) => {
                const out = sizeOut(s.id)
                const sname = txt(s.name, 'en')
                return (
                  <Link key={s.id} className={`bf-pick__size ${out ? 'is-out' : ''}`} href={withChoice(s.id)} aria-label={out ? `${sname}, ${t.outSize}` : sname}>
                    {sname}
                  </Link>
                )
              })}
            </div>
          ) : null}
          </div>
        </div>
      ) : null}

      <div className="bf-card__cta">
        {hasPicker ? (
          <Link className="bf-card__btn bf-card__btn--secondary" href={withChoice(null)}>{t.options}</Link>
        ) : soldOut ? (
          <Link className="bf-card__btn bf-card__btn--secondary" href={`${link}#notify`}>{t.notify}</Link>
        ) : qty > 0 ? (
          <div className="bf-card__stepper" role="group" aria-label={t.qty}>
            <button type="button" className="bf-card__step" aria-label={t.minus} onClick={() => step(-1)}>−</button>
            <span className="bf-card__qty" aria-live="polite">{qty}</span>
            <button type="button" className="bf-card__step" aria-label={t.plus} onClick={() => step(1)}>+</button>
          </div>
        ) : (
          <button type="button" className="bf-card__btn" onClick={add}>{t.add}</button>
        )}
      </div>
    </article>
  )
}
