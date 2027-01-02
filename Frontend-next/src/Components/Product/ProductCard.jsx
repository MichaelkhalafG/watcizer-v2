'use client'
import { memo, useState } from 'react'
import Image from 'next/image'
import Link from '@/src/Components/LocaleLink'
import { useUIStore } from '../../Store/uiStore'
import { getImageUrl, PLACEHOLDER_IMG } from '../../utils/imageUrl'
import { pictureSources, hasRenditions, SIZES, CARD_MAX } from '../../utils/picture'
import { productUrl } from '../../utils/productUrl'
import { cartStore, refusedAddMessage } from '../../Store/cartStore'
import { useToastStore } from '../../Store/toastStore'
import { useLivePrices, useProductOffer } from '../../Hooks/queries/usePromo'
import { liveFields } from '../../lib/campaign'
import OfferStrip, { offerClass } from '../Promo/OfferStrip'
import { GiftPickTag } from '../Season/SeasonProduct'
import GiftOfferBadge from '../Gifts/GiftOfferBadge'
import GroupCard from './GroupCard'
import './ProductCard.css'

const NEW_WINDOW_MS = 30 * 24 * 60 * 60 * 1000

// `eager` / `first` (the performance pass, 2026-11-05): a listing's first row is on the screen when the page opens and
// its photos are the page's largest paint — they load at once instead of waiting to be found "near the screen", and
// the very first is asked for before everything else. Every other card stays lazy.
const ProductCard = ({ product, showBrand = true, showRating = true, eager = false, first = false }) => {
  const language = useUIStore((s) => s.language)
  // in a live Hot Deals / Flash Sale campaign (item 41): the card takes that offer's look; null the second it ends
  const offer = useProductOffer(product?.id)
  const livePriceMap = useLivePrices()
  const offerLang = language === 'ar' ? 'ar' : 'en'
  // the store's own add, NOT useCart(): that hook subscribes to the whole cart, so every card re-rendered on every
  // cart change (one add = every card on the page, measured 2026-11-13: the INP of an add from a card)
  const addItem = cartStore.addItem
  const showToast = useToastStore((s) => s.showToast)
  const [added, setAdded] = useState(false)
  const [pending, setPending] = useState(false)
  const isRTL = language === 'ar'

  if (!product) return null

  /* ── Localized name ── */
  const name = (() => {
    const t =
      product.translations?.find((x) => x.locale === language) ||
      product.translations?.find((x) => x.locale === 'en')
    if (t?.product_title) return t.product_title
    return isRTL
      ? product.product_title_ar || product.name_ar || product.product_title || product.name_en || ''
      : product.product_title || product.name_en || product.product_title_ar || product.name_ar || ''
  })()

  // The same name, but always English — for analytics only. ViewContent on the PDP
  // reports the English title too, and a report where one product appears under two
  // names depending on which language the shopper happened to be browsing in is a
  // report nobody can read.
  const analyticsName = (() => {
    const t = product.translations?.find((x) => x.locale === 'en')
    if (t?.product_title) return t.product_title
    return product.product_title || product.name_en || name
  })()

  /* ── Brand ── */
  const brand = (() => {
    const t =
      product.brand?.translations?.find((x) => x.locale === language) ||
      product.brand?.translations?.find((x) => x.locale === 'en')
    if (t?.brand_name) return t.brand_name
    return typeof product.brand === 'string'
      ? product.brand
      : product.brand?.brand_name || product.brand?.name_en || product.brand_name || ''
  })()

  /* ── Prices ── */
  // the price as it holds now: a campaign price follows its campaign to the second (2026-11-10)
  const live = liveFields(product, livePriceMap)
  const price = Number(live.selling_price || 0)
  const salePrice = Number(live.sale_price_after_discount || 0)
  const hasSale = salePrice > 0 && salePrice < price
  const discount = hasSale ? Math.round((1 - salePrice / price) * 100) : 0
  const currency = isRTL ? 'ج.م' : 'EGP'
  const fmt = (v) => Math.round(Number(v) || 0).toLocaleString(isRTL ? 'ar-EG' : 'en-US')

  /* ── Stock ── */
  const expressStock = Number(product.stock || 0)
  const marketStock = Number(product.market_stock || 0)
  const inStock = expressStock > 0 || marketStock > 0
  const isExpress = expressStock > 0

  /* ── Flags ── */
  // Date.now() is impure but harmless here (drives only the "New" badge); the
  // value doesn't need to be stable across renders. Hoisted onto its own line so
  // the scoped disable targets the impure call directly.
  // eslint-disable-next-line react-hooks/purity
  const nowMs = Date.now()
  const isNew = product.created_at
    ? nowMs - new Date(product.created_at).getTime() < NEW_WINDOW_MS
    : false

  /* ── Rating ── */
  const rating = Number(product.average_rating || product.ratings_avg || product.rating || 0)
  const reviews = Number(product.ratings_count || product.reviews_count || 0)

  /* ── Image ── A cover whose row RECORDS renditions (image_srcset, 2026-10-22: 93 % of covers) is a <picture>
     of those files from the asset host — AVIF, then WebP, the original as the fallback — so the Node server
     resizes nothing for it. A cover with no record keeps next/image exactly as before (auto AVIF/WebP from
     the optimiser). Falls back to the inline gray SVG placeholder when the product has no image. */
  const imgSrc = getImageUrl(product.image, 'Product') || PLACEHOLDER_IMG
  const sources = hasRenditions(product.image_srcset) ? pictureSources(product.image_srcset, CARD_MAX) : null

  /* ── Stock status descriptor ── */
  const stock = isExpress
    ? {
        tone: 'express',
        label: isRTL ? `إكسبريس · ${expressStock} متاح` : `Express · ${expressStock} in stock`,
      }
    : marketStock > 0
      ? {
          tone: 'market',
          label: isRTL ? `ماركت · ${marketStock} متاح` : `Market · ${marketStock} in stock`,
        }
      : { tone: 'out', label: isRTL ? 'غير متوفر' : 'Out of stock' }

  /* ── Handlers ── */
  const handleAdd = async (e) => {
    e.preventDefault()
    e.stopPropagation()
    if (!inStock || added || pending) return
    setPending(true)
    let result
    try {
      result = await addItem({
        product_id: product.id,
        quantity: 1,
        piece_price: hasSale ? salePrice : price,
        type_stock: isExpress ? 'Express' : 'Market',
        name: analyticsName, // analytics only — see the note beside analyticsName
      })
    } finally {
      setPending(false)
    }
    // A refused add was rolled back by the cart store (2026-09-28); do not show "added" — and say
    // why (2026-09-29): it used to return silently, so the button looked like it did nothing.
    if (result && result.ok === false) {
      showToast(refusedAddMessage(result, isRTL), 'error')
      return
    }
    setAdded(true)
    setTimeout(() => setAdded(false), 1400)
  }

  return (
    <article
      className={`wz-pc ${!inStock ? 'wz-pc--out' : ''}${offerClass(offer)}`}
      dir={isRTL ? 'rtl' : 'ltr'}
    >
      {/* Stretched-overlay anchor — makes the whole card a real crawlable,
          keyboard-focusable link WITHOUT nesting the inner <button> inside an
          <a> (invalid HTML). The interactive controls below sit at a higher
          stacking level so they receive clicks instead of the anchor. */}
      <Link
        href={productUrl(product)}
        aria-label={name}
        className="wz-pc__link"
        style={{ position: 'absolute', inset: 0, zIndex: 1 }}
      />

      {/* ── Media ── */}
      {/* `cut_mask` (the home's blended sliders only, 2026-11-05): the mask of this photo's white studio background.
          The photo is drawn as it is; the mask lets the slider's colour show where the white was (homeZone.css). */}
      <div className={`wz-pc__media${product.cut_mask ? ' hl-cut' : ''}`} style={product.cut_mask ? { '--cut': `url("${product.cut_mask}")` } : undefined}>
        {/* in a live Hot Deals / Flash Sale campaign: the offer's strip over the foot of the photo box (item 41) */}
        <OfferStrip offer={offer} lang={offerLang} />
        {/* the season's "Gift pick" tag on a product the team flagged; nothing with no season */}
        <GiftPickTag productId={product.id} />
        <GiftOfferBadge product={product} price={hasSale ? salePrice : price} lang={offerLang} />
        {sources ? (
          <picture className="wz-pc__picture">
            {sources.avif ? <source type="image/avif" srcSet={sources.avif} sizes={SIZES.card} /> : null}
            {sources.webp ? <source type="image/webp" srcSet={sources.webp} sizes={SIZES.card} /> : null}
            <img src={imgSrc} alt={name} loading={eager ? 'eager' : 'lazy'} fetchPriority={first ? 'high' : undefined} decoding="async" className="wz-pc__img hl-cut__img" />
          </picture>
        ) : (
          <Image
            src={imgSrc}
            alt={name}
            fill
            sizes="(max-width: 400px) 50vw, (max-width: 768px) 33vw, (max-width: 1200px) 25vw, 300px"
            quality={80}
            loading={eager ? 'eager' : 'lazy'}
            fetchPriority={first ? 'high' : undefined}
            className="wz-pc__img hl-cut__img"
            style={{ objectFit: 'contain' }}
          />
        )}

        {/* Badges — independent small pills, can coexist */}
        {isNew && <span className="wz-pc__badge wz-pc__badge--new">{isRTL ? 'جديد' : 'New'}</span>}
        {hasSale && (
          <span className="wz-pc__badge wz-pc__badge--sale">−{discount}%</span>
        )}

        {/* Sold out — frosted center overlay */}
        {!inStock && (
          <div className="wz-pc__soldout">
            <span>{isRTL ? 'نفذ المخزون' : 'Sold Out'}</span>
          </div>
        )}
      </div>

      {/* ── Body ── */}
      <div className="wz-pc__body">
        {showBrand && brand && <p className="wz-pc__brand">{brand}</p>}

        <h3 className="wz-pc__title" title={name}>
          {name}
        </h3>

        {showRating && rating > 0 && (
          <div className="wz-pc__rating" aria-label={`${rating.toFixed(1)} / 5`}>
            <span className="wz-pc__stars" style={{ '--rating': Math.max(0, Math.min(5, rating)) }}>
              ★★★★★
            </span>
            {reviews > 0 && <span className="wz-pc__reviews">({reviews})</span>}
          </div>
        )}

        {/* Price block — always two rows tall (placeholder when no sale) so the
            block below stays aligned across cards */}
        <div className="wz-pc__prices">
          <div className="wz-pc__price-main">
            {hasSale ? (
              <span className="wz-pc__price wz-pc__price--sale">
                {fmt(salePrice)} {currency}
              </span>
            ) : (
              <span className="wz-pc__price">
                {fmt(price)} {currency}
              </span>
            )}
          </div>
          <div className="wz-pc__price-orig-row">
            {hasSale ? (
              <span className="wz-pc__price--orig">
                {fmt(price)} {currency}
              </span>
            ) : (
              <span className="wz-pc__price-ph">&nbsp;</span>
            )}
          </div>
        </div>

        {/* Bottom block — stock + button, always pinned to the card bottom */}
        <div className="wz-pc__bottom">
          <div className={`wz-pc__stock wz-pc__stock--${stock.tone}`}>
            <span className="wz-pc__dot" />
            <span className="wz-pc__stock-text">{stock.label}</span>
          </div>

          <button
            type="button"
            className={`wz-pc__add ${added ? 'is-added' : ''}`}
            onClick={handleAdd}
            disabled={!inStock || pending}
            aria-busy={pending}
            aria-label={isRTL ? 'أضف إلى السلة' : 'Add to cart'}
            style={{ position: 'relative', zIndex: 2 }}
          >
            {!inStock
              ? isRTL
                ? 'غير متوفر'
                : 'Unavailable'
              : pending
                ? isRTL
                  ? 'جارٍ الإضافة…'
                  : 'Adding…'
                : added
                  ? isRTL
                    ? '✓ تمت الإضافة'
                    : '✓ Added'
                  : isRTL
                    ? 'أضف إلى السلة'
                    : 'Add to Cart'}
          </button>
        </div>
      </div>
    </article>
  )
}

// Custom comparison: skip re-render when the parent re-renders but this card's
// meaningful data is unchanged. product_title/brand are included so a language
// switch (which swaps the localized product object) still re-renders correctly.
const areEqual = (prev, next) => {
  const a = prev.product
  const b = next.product
  return (
    a?.id === b?.id &&
    a?.product_title === b?.product_title &&
    a?.brand === b?.brand &&
    a?.selling_price === b?.selling_price &&
    a?.sale_price_after_discount === b?.sale_price_after_discount &&
    a?.stock === b?.stock &&
    a?.market_stock === b?.market_stock &&
    prev.showBrand === next.showBrand &&
    prev.showRating === next.showRating
  )
}

// a product group's card (2 Jan 2027) stands in the same lists
const Card = (props) => (props.product?.group ? <GroupCard {...props} /> : <ProductCard {...props} />)

export default memo(Card, areEqual)