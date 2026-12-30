'use client'
import { memo, startTransition, useEffect, useMemo, useState, useCallback, useRef } from 'react'
import Link from '@/src/Components/LocaleLink'
import Image from 'next/image'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import { FiShare2 } from 'react-icons/fi'
import ImageZoom from '../UI/ImageZoom'
import Disclosure from '../UI/Disclosure'
import DOMPurify from 'dompurify'
import { useTables } from '../../Hooks/queries/useTables'
import { useCards, useCardsOf, useRelated, useV2Related } from '../../Hooks/queries/useListing'
import { useOffers } from '../../Hooks/queries/useOffers'
import { useUIStore } from '../../Store/uiStore'
import { useAuthStore } from '../../Store/authStore'
import { useToastStore } from '../../Store/toastStore'
import useCart, { getItemKey } from '../../Hooks/useCart'
import { refusedAddMessage } from '../../Store/cartStore'
import ProductSlider from './ProductSlider'
import TrustSignals from '../Merchandising/TrustSignals'
import { pickupFrom } from '../../lib/pickup'
import BackToTop from '../BackToTop/BackToTop'
import { specRowsIn, warrantyText } from '../../lib/v2Product'
import { DEALER_LABEL } from '../../lib/dealers'
import { imageAlt } from '../../lib/productWords'
import { defaultColorId, galleryFor, swatchFor } from '../../lib/variantGallery'
import useGalleryKeys, { imagePosition } from '../../Hooks/useGalleryKeys'
import { trackViewContent } from '../../scripts/pixels'
import { finishBackground } from '../../utils/finish'
import { getImageUrl, PLACEHOLDER_IMG } from '../../utils/imageUrl'
import { pictureSources, hasRenditions, SIZES } from '../../utils/picture'
import { toSlug } from '../../utils/slugs'
import { buildListingParams } from '../../utils/listingParams'
import { brandPageOf } from '../../lib/menuLinks'
import http from '../../Context/api'
import StockAlertForm from './StockAlertForm'
import { useLivePrices, useProductOffer } from '../../Hooks/queries/usePromo'
import { liveFields, liveVariantPrice, rowPrice } from '../../lib/campaign'
import { OfferNote, offerClass } from '../Promo/OfferStrip'
import ProductTabs from './ProductTabs'
import ReviewStarLine from '../Reviews/ReviewStarLine'
import ReviewsPanel from '../Reviews/ReviewsPanel'
import { useSeason } from '../../Hooks/useSeason'
import { GiftBadge, PerfectGift, GiftWrapNotice } from '../Season/SeasonProduct'
import GiftOfferBadge from '../Gifts/GiftOfferBadge'
import WarrantyBadge from './WarrantyBadge'
import './ProductDetail.css'

// Lightweight star rating (no MUI). Read-only by default; pass onSelect to make
// it an interactive picker for the review form.
function Stars({ value = 0, size = 14, onSelect }) {
  const rounded = Math.round(value)
  return (
    <span className="wz-pd-starset" style={{ fontSize: size }}>
      {[1, 2, 3, 4, 5].map((n) => (
        <span
          key={n}
          className={`wz-pd-star${n <= rounded ? ' is-on' : ''}${onSelect ? ' is-click' : ''}`}
          onClick={onSelect ? () => onSelect(n) : undefined}
          role={onSelect ? 'button' : undefined}
          aria-label={onSelect ? `${n} stars` : undefined}
        >
          ★
        </span>
      ))}
    </span>
  )
}

// Recursively flatten an attribute value (string/number/array/object) to a
// display string. Hoisted to module scope so its self-reference is a stable
// module binding (not a hook-local that the react-hooks/immutability rule flags).
function safeStr(val) {
  if (!val) return ''
  if (typeof val === 'string') return val
  if (typeof val === 'number') return String(val)
  if (Array.isArray(val)) return val.map((v) => safeStr(v)).filter(Boolean).join(', ')
  return val.name_en || val.name || val.color_name || val.material_name || val.brand_name || ''
}

// Colour arrays reach the PDP in more than one shape depending on the source:
//   • catalog transform (transformProduct.js) → { color_id, color_value, color_name_en, color_name_ar }
//   • ProductResource `dial_color`/`band_color` → { id, color_value, color_name_en, color_name_ar }
//   • ProductResource `dial_colors`/`band_colors` → { id, name_en, name_ar }   (NO color_value!)
// The PDP promotes the catalog card to the full ProductResource record, whose
// `dial_colors` omits color_value — so the swatches lost their background and the
// spec rows went blank once the full record arrived. Normalise to one shape and
// prefer whichever source actually carries a color_value (the swatch fill).
function normalizeColorList(arr) {
  return (arr || []).map((c) => ({
    id: c.id ?? c.color_id ?? null,
    color_value: c.color_value ?? null,
    color_name_en: c.color_name_en ?? c.name_en ?? c.name ?? '',
    color_name_ar: c.color_name_ar ?? c.name_ar ?? '',
  }))
}
function resolveColorList(...sources) {
  const lists = sources.map(normalizeColorList)
  return lists.find((l) => l.some((c) => c.color_value)) || lists.find((l) => l.length) || []
}

// Unified product / offer detail page. Mode is derived from the path:
//   /product/:slug  /products/:id  → product mode
//   /offer/:slug                   → offer mode
// Products resolve from the context catalog (every product is loaded there),
// with an API by-name fallback for legacy raw-title URLs. Offers resolve from
// the context `offers` array (no single-offer endpoint exists), and a loading
// grace period waits for context so a refresh never flashes a false 404.
// Client island for the product/offer detail routes. `param` (slug or id) and
// `isOffer` are passed by the server page (which resolves the route + owns the
// SEO metadata / JSON-LD / canonical redirect — none of that lives here anymore).
// One colour role as the product's FINISH (2026-09-27): a single swatch — split into equal parts
// for a two-tone finish, primary first — and its name, "Gold & Silver". Not a button: a finish is
// what the product is, not an option to pick.
function FinishRow({ label, colors, isRTL }) {
  const background = finishBackground(colors.map((c) => c.color_value || '#f0f0f0'))
  const names = colors
    .map((c) => (isRTL ? c.color_name_ar || c.color_name_en : c.color_name_en || c.color_name_ar))
    .filter(Boolean)
  const name = names.join(isRTL ? ' و' : ' & ')
  return (
    <div className="wz-pd-colors">
      <span className="wz-pd-colors-label">{label}</span>
      <span className="wz-pd-finish">
        <span className="wz-pd-swatch is-finish" style={{ background }} role="img" aria-label={name} />
        {name && <span className="wz-pd-finish-name">{name}</span>}
      </span>
    </div>
  )
}

// `productPayload`: this page's ONE product as core's `catalog/product` cards (C-1 stage 4), resolved
// on the server — the page used to load the whole catalogue and search it. null when core found no
// product for the URL (the by-name fallback below still runs).
//
// `v2Specs` (2026-10-23): core's own spec rows, `{key, label:{en,ar}, value, unit}`, when the server read the
// product from v2. Their presence is also what says the server already has the FULL record, so the browser
// does not fetch it again — v2's detail payload is the superset of what `products/{id}` returned. Absent on
// the two OFFER routes, which are still on compat and behave exactly as before.
// `searchClass` (2026-11-14, core's SearchExposure): `hidden` / `restricted` / null — a matched product's page carries no
// authenticity badge or wording; every other product keeps them. `pickup` (click & collect, 2026-11-14): the page's
// server read of the shop's pickup offer.
function ProductDetailClient({ param, isOffer = false, productPayload = null, v2Specs = null, v2Product = null, searchClass = null, pickup = null }) {
  const router = useRouter()

  // Server data from the shared TanStack Query cache.
  const { data: tablesData } = useTables()
  const tables = useMemo(() => tablesData ?? {}, [tablesData])
  const { data: offers = [] } = useOffers()
  const language = useUIStore((s) => s.language)
  // This page's product, in the shopper's language (the server sent its raw card).
  const pageCards = useCardsOf(productPayload, language)
  const isRTL = language === 'ar'
  const { userId } = useAuthStore()
  const showToast = useToastStore((s) => s.showToast)
  const { cart, addItem, updateQuantity } = useCart()

  // ── Resolvers ───────────────────────────────────────────────────────────
  const getName = useCallback((it, lang) => {
    if (!it) return ''
    if (it.offer_name_en || it.offer_name_ar)
      return lang === 'ar'
        ? it.offer_name_ar || it.offer_name_en
        : it.offer_name_en || it.offer_name_ar
    if (it.translations?.length) {
      const t =
        it.translations.find((x) => x.locale === lang) ||
        it.translations.find((x) => x.locale === 'en')
      if (t?.product_title) return t.product_title
    }
    return lang === 'ar'
      ? it.product_title_ar || it.name_ar || it.product_title || it.name || it.name_en || ''
      : it.name_en || it.name || it.product_title || it.product_title_ar || it.name_ar || ''
  }, [])

  const getBrand = useCallback((it, lang) => {
    if (!it) return ''
    if (it.brand?.translations?.length) {
      const t =
        it.brand.translations.find((x) => x.locale === lang) ||
        it.brand.translations.find((x) => x.locale === 'en')
      if (t?.brand_name) return t.brand_name
    }
    if (typeof it.brand === 'string') return it.brand
    return it.brand?.brand_name || it.brand?.name_en || it.brand_name || ''
  }, [])

  // ── Data loading ────────────────────────────────────────────────────────
  // Resolved by core on the server (`catalog/product`, the storefront's own slug rule) — no catalogue.
  const contextProduct = isOffer ? null : pageCards[0] || null

  const [apiProduct, setApiProduct] = useState(null)
  const [fetchState, setFetchState] = useState('idle') // idle | loading | done | notfound | error

  // Full product record (specs, gallery images, colour names, descriptions) lives
  // in ProductResource — NOT in the lightweight catalog card. Fetch it by id when the
  // catalog resolved the product (fast path), else by english name for legacy raw-title
  // URLs / a catalog miss. Both endpoints return { product: ProductResource, related }.
  // The catalog card (contextProduct) still drives the instant SSR/above-the-fold view;
  // this promotes to the full record once it arrives.
  useEffect(() => {
    if (isOffer || !param) return
    // v2 route: the server handed down the whole record, so there is nothing to ask for. This is the
    // second of the product page's two upstream reads, and it is simply gone (2026-10-23).
    if (v2Specs) return
    // The server already asked core for this URL's product; when it found none, the by-name call is
    // the legacy raw-title fallback and runs straight away (it used to wait for the catalogue).
    const byId = contextProduct?.id ?? (/^\d+$/.test(param) ? param : null)
    let alive = true
    // Fetch-status sync for an external API call — intentional effect setState.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setFetchState('loading')
    const req = byId
      ? http.get(`products/${byId}`)
      : http.get(`products/by-name/${encodeURIComponent(decodeURIComponent(param))}`)
    req
      .then(({ data }) => {
        if (!alive) return
        setApiProduct(data.product)
        setFetchState('done')
      })
      .catch((err) => {
        if (!alive) return
        setFetchState(err.response?.status === 404 ? 'notfound' : 'error')
      })
    return () => {
      alive = false
    }
  }, [isOffer, param, contextProduct, v2Specs])

  const offer = useMemo(() => {
    if (!isOffer || !param) return null
    const all = offers || []
    if (!all.length) return null
    if (/^\d+$/.test(param)) return all.find((o) => o.id === Number(param)) || null
    return (
      all.find((o) => toSlug(o.offer_name_en || '') === param) ||
      all.find((o) => toSlug(o.offer_name_ar || '') === param) ||
      null
    )
  }, [isOffer, param, offers])

  // An offer's linked product, by id (C-1 stage 4) — it used to be found in the whole catalogue.
  const { data: offerCardsPayload } = useCards(isOffer && offer ? [offer.main_product_id] : [])
  const offerCards = useCardsOf(offerCardsPayload, language)
  const offerProduct = isOffer && offer ? offerCards[0] || null : null

  // Prefer the full API record, but ONLY when it matches the currently-resolved
  // product — otherwise (mid-navigation, before the new record arrives) the catalog
  // card carries the view, so there's no stale-product flash. A catalog miss (legacy
  // raw-title URL) still resolves via the by-name apiProduct.
  const product = isOffer
    ? null
    : apiProduct &&
        (apiProduct.id === contextProduct?.id || String(apiProduct.id) === String(param))
      ? apiProduct
      : contextProduct || apiProduct
  const item = isOffer ? offer : product
  // THE PRODUCT IS IN A LIVE HOT DEALS / FLASH SALE CAMPAIGN (item 42, 2026-11-05): the page takes that offer's theme
  // — its badge and countdown near the price, the buy buttons and accents in its colours — and gives it back the
  // second the offer ends (the Flash Sale wins when a product is in both). The layout is the same page.
  const liveOffer = useProductOffer(isOffer ? null : product?.id)
  const livePriceMap = useLivePrices()

  // Loading grace: wait for context before declaring a 404 (fixes refresh bug).
  const [grace, setGrace] = useState(false)
  useEffect(() => {
    // Reset the 404 grace window whenever the route changes — intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setGrace(false)
    const t = setTimeout(() => setGrace(true), 4000)
    return () => clearTimeout(t)
  }, [param, isOffer])

  const isLoading = !item && fetchState !== 'notfound' && fetchState !== 'error' && !grace
  const notFound = !item && (fetchState === 'notfound' || fetchState === 'error' || grace)

  /*
   * ── THE VARIANT PICKER (Addition B, 2026-10-23) ──────────────────────────────────────────────
   *
   * v2's product detail carries `variants[]`: one row per sellable combination, each with its own colour,
   * size, price and stock. A product sells EITHER as itself or through these rows, never both.
   *
   * Everything below is inert when there are none, which is the case for 981 of Watchizer's 1,014 visible
   * products (measured 2026-10-23) - `variantRows` is empty, no picker is drawn, and every derived value
   * falls through to the product's own. It is also inert on the two OFFER routes, which have no variants to
   * choose and are still on compat.
   *
   * The AXES are derived from the rows rather than declared, so a product with colours only, sizes only, or
   * both is the same code path and not three.
   */
  const variantRows = useMemo(
    () => (!isOffer && Array.isArray(v2Product?.variants) ? v2Product.variants : []),
    [isOffer, v2Product],
  )
  /*
   * The colour the picker OPENS on (Part 1, 1.4, 2026-11-04): the product's own colour - core names its row as
   * `base_variant_id` - else the first colour with a row in stock. The brown wallet's page used to read "Not
   * chosen" over a row offering only red: the brown the shopper had opened was not an option at all. The rule
   * and its fallbacks are src/lib/variantGallery.js (a twin, unit-tested).
   */
  const defaultVariantColour = useMemo(
    () => defaultColorId(variantRows, v2Product?.base_variant_id ?? null),
    [variantRows, v2Product],
  )
  const [variantColorId, setVariantColorId] = useState(defaultVariantColour)
  const [variantSizeId, setVariantSizeId] = useState(null)
  // a different product means a different set of rows: never carry a selection across
  useEffect(() => {
    // Resetting the picker when the URL changes is the whole purpose of this effect.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setVariantColorId(defaultVariantColour)
    setVariantSizeId(null)
  }, [param, defaultVariantColour])

  /** A v2 `{en, ar}` name in the shopper's language — the picker's labels come straight from core. */
  const getLocalized = useCallback(
    (name) => (name ? (isRTL ? (name.ar ?? name.en ?? '') : (name.en ?? name.ar ?? '')) : ''),
    [isRTL],
  )

  const variantColours = useMemo(() => {
    const seen = new Map()
    for (const v of variantRows) if (v?.color?.id != null && !seen.has(v.color.id)) seen.set(v.color.id, v.color)
    return [...seen.values()]
  }, [variantRows])
  const variantSizes = useMemo(() => {
    const seen = new Map()
    for (const v of variantRows) if (v?.size?.id != null && !seen.has(v.size.id)) seen.set(v.size.id, v.size)
    // the dashboard's own order (S, M, L - not alphabetical, which would read L, M, S)
    return [...seen.values()].sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0))
  }, [variantRows])
  const hasColourAxis = variantColours.length > 0
  const hasSizeAxis = variantSizes.length > 0

  /** The rows matching a (colour, size) selection; null on an axis means "any". */
  const variantsMatching = useCallback(
    (colourId, sizeId) =>
      variantRows.filter(
        (v) =>
          (colourId == null || v?.color?.id === colourId) && (sizeId == null || v?.size?.id === sizeId),
      ),
    [variantRows],
  )

  /*
   * A chip is OFFERABLE when some row with that value, consistent with the OTHER axis's current choice, is
   * in stock. So picking Black greys out the sizes Black has sold out of, rather than greying nothing and
   * failing at the button. A sold-out value is still drawn - struck through - because hiding it tells the
   * shopper the size does not exist when it does.
   */
  const colourOfferable = useCallback(
    (colourId) => variantsMatching(colourId, hasSizeAxis ? variantSizeId : null).some((v) => v?.stock?.in_stock),
    [variantsMatching, hasSizeAxis, variantSizeId],
  )
  const sizeOfferable = useCallback(
    (sizeId) => variantsMatching(hasColourAxis ? variantColorId : null, sizeId).some((v) => v?.stock?.in_stock),
    [variantsMatching, hasColourAxis, variantColorId],
  )

  /** The ONE row the shopper has settled on, or null while an axis is still open. */
  const chosenVariant = useMemo(() => {
    if (!variantRows.length) return null
    if (hasColourAxis && variantColorId == null) return null
    if (hasSizeAxis && variantSizeId == null) return null
    const rows = variantsMatching(hasColourAxis ? variantColorId : null, hasSizeAxis ? variantSizeId : null)
    return rows.length === 1 ? rows[0] : null
  }, [variantRows, hasColourAxis, hasSizeAxis, variantColorId, variantSizeId, variantsMatching])

  /** What the shopper still has to do, in their language - printed under the picker, not in a toast. */
  const variantNeeds = useMemo(() => {
    if (!variantRows.length || chosenVariant) return null
    const both = hasColourAxis && hasSizeAxis
    if (both && variantColorId == null && variantSizeId == null) return isRTL ? 'اختر اللون والمقاس' : 'Choose a colour and a size'
    if (hasColourAxis && variantColorId == null) return isRTL ? 'اختر اللون' : 'Choose a colour'
    if (hasSizeAxis && variantSizeId == null) return isRTL ? 'اختر المقاس' : 'Choose a size'
    return isRTL ? 'هذا الاختيار غير متاح' : 'That combination is not available'
  }, [variantRows, chosenVariant, hasColourAxis, hasSizeAxis, variantColorId, variantSizeId, isRTL])

  // ── Derived display data ────────────────────────────────────────────────
  const name = getName(item, language)
  const brandLabel = isOffer ? '' : getBrand(product, language)

  /*
   * The chosen variant's price and stock REPLACE the product's (Addition B). A variant carries its own
   * amount and its own two stock buckets, so once a combination is settled the page must be quoting that
   * row and not the product's headline - otherwise the shopper is shown one price and charged another.
   * Before anything is chosen the product's own figures stand, which is what the card linked to.
   */
  // …and both as they hold NOW: a campaign price follows its campaign to the second (2026-11-10)
  const liveItem = isOffer ? item : liveFields(item, livePriceMap)
  const variantPrice = chosenVariant && !isOffer ? liveVariantPrice(chosenVariant.price, rowPrice(item), item?.id, livePriceMap) : chosenVariant?.price
  const price = Number(chosenVariant ? (variantPrice?.amount ?? 0) : liveItem?.selling_price || 0)
  const salePrice = Number(
    chosenVariant
      ? variantPrice?.has_sale
        ? (variantPrice?.sale_amount ?? 0)
        : 0
      : liveItem?.sale_price_after_discount || 0,
  )
  const hasSale = salePrice > 0 && salePrice < price
  const finalPrice = hasSale ? salePrice : price
  const discount = hasSale ? Math.round((1 - salePrice / price) * 100) : 0
  const fmt = useCallback(
    (v) => Math.round(Number(v) || 0).toLocaleString(isRTL ? 'ar-EG' : 'en-US'),
    [isRTL],
  )
  const currency = isRTL ? 'ج.م' : 'EGP'
  // THE SEASON (2026-11-29): three added lines, each drawn by its own component and only while a season is on (the gift
  // badge on the gallery, the "perfect gift" line, the gift-wrapping notice). The price, the add-to-cart button, the
  // photos and the trust list are not touched and do not move; with no season this page's markup is what it was.
  const season = useSeason()
  const seasonPrice = (amount) => `${fmt(amount)} ${currency}`

  const expressStock = Number(chosenVariant ? (chosenVariant.stock?.express ?? 0) : product?.stock || 0)
  const marketStock = Number(chosenVariant ? (chosenVariant.stock?.market ?? 0) : product?.market_stock || 0)
  const offerStock = Number(offer?.stock || 0)
  /*
   * A product that sells through variants is only addable once ONE row is settled: the add button stays
   * disabled while an axis is open, and `variantNeeds` says which. Without this the button would be live
   * while the page still showed the product's headline stock, and the add would be refused by core.
   */
  const inStock = isOffer
    ? offerStock > 0
    : variantRows.length && !chosenVariant
      ? false
      : expressStock > 0 || marketStock > 0
  const maxStock = isOffer ? offerStock : expressStock > 0 ? expressStock : marketStock

  const ratingValue = isOffer
    ? Number(offer?.average_rate || 0)
    : Number(product?.rating || product?.average_rating || 0)

  // Prefer the source that carries color_value (see resolveColorList) so the
  // full ProductResource record doesn't drop the swatches.
  const dialColors = resolveColorList(product?.dial_color, product?.dial_colors)
  const bandColors = resolveColorList(product?.band_color, product?.band_colors)
  // A role's colours are the product's FINISH, not a choice (2026-09-27): a two-tone strap is
  // Gold AND Silver on the same watch, so there is nothing for the shopper to pick. The cart line
  // records the whole finish — its hexes in order, primary first, joined by '/' — which is what
  // the order e-mail and the dashboard read back as "Gold + Silver".
  const finishOf = (colors) => {
    const hexes = (colors || []).map((c) => c.color_value).filter(Boolean)
    return hexes.length ? hexes.join('/') : null
  }
  const selectedDial = finishOf(dialColors)
  const selectedBand = finishOf(bandColors)

  // ── Images ──────────────────────────────────────────────────────────────
  // Catalog MAIN image (same source the product cards use — resolved from the
  // 'Product' folder, which is populated in seed data). The gallery images live
  // under a different folder that can be missing, so this is the reliable
  // fallback for every broken gallery entry (and the whole gallery if empty).
  const catalogImg = useMemo(
    () => getImageUrl((isOffer ? offerProduct : product)?.image, 'Product'),
    [isOffer, offerProduct, product],
  )

  const images = useMemo(() => {
    const list = []
    const push = (v) => {
      const u = getImageUrl(typeof v === 'string' ? v : v?.image)
      if (u) list.push(u)
    }
    if (item?.images?.length) item.images.forEach(push)
    if (item?.image) push(item.image)
    if (isOffer && offerProduct?.image) push(offerProduct.image)
    /*
     * The gallery FOLLOWS the chosen colour (Part 1, 1.2): that colour's own photos - v2's `images[]` carry
     * `variant_id`, its rows `image_ids` - or the product's general photos when the colour owns none. The urls
     * are v2's own `src`, which is what the list above holds for a v2 page, so the two agree by construction.
     */
    const chosenGallery =
      !isOffer && hasColourAxis && variantColorId != null
        ? galleryFor(v2Product?.images, variantRows, variantColorId).map((i) => getImageUrl(i.src)).filter(Boolean)
        : []
    const uniq = [...new Set((chosenGallery.length ? chosenGallery : list).filter(Boolean))]
    // Empty gallery → show the reliable catalog image, then the placeholder.
    return uniq.length ? uniq : [catalogImg || PLACEHOLDER_IMG]
  }, [item, offerProduct, isOffer, catalogImg, hasColourAxis, variantColorId, v2Product, variantRows])

  // EACH photo's alt text (2026-11-14, SEO Phase 1 item 9; productWords.js imageAlt): the team's, else the name and
  // what the photo shows, else its colour, else "photo 2 of 5" — found by the photo's address, which is v2's own
  // `src` on a v2 page. A page without v2's record (the compat ladder, an offer) keeps the old words.
  const altOf = useMemo(() => {
    const list = !isOffer && Array.isArray(v2Product?.images) ? v2Product.images : []
    const byUrl = new Map()
    list.forEach((im, i) => {
      const url = getImageUrl(im?.src)
      if (url && !byUrl.has(url)) byUrl.set(url, imageAlt(v2Product, im, i, list.length, isRTL ? 'ar' : 'en'))
    })
    return (url, i) => byUrl.get(url) || (i ? `${name} - image ${i + 1}` : name)
  }, [isOffer, v2Product, isRTL, name])

  // The RECORDED renditions of a gallery url (2026-10-22): the transform keys each gallery row's `srcset` by
  // its url and carries the cover's as `image_srcset`. A url with none gets no <picture> — the plain image,
  // as before. Nothing here derives a URL from a filename.
  const srcsetOf = useCallback(
    (url) => {
      const own = item?.images_srcset?.[url]
      if (hasRenditions(own)) return own
      if (url && url === getImageUrl(item?.image, 'Product') && hasRenditions(item?.image_srcset)) return item.image_srcset
      if (isOffer && url && url === catalogImg && hasRenditions(offerProduct?.image_srcset)) return offerProduct.image_srcset
      return null
    },
    [item, isOffer, offerProduct, catalogImg],
  )
  /** A <picture> for a gallery url, or null when it records no renditions. */
  const picture = (url, sizes, imgProps) => {
    const s = pictureSources(srcsetOf(url))
    if (!s.avif && !s.webp) return null
    return (
      <picture className="wz-pd-picture">
        {s.avif ? <source type="image/avif" srcSet={s.avif} sizes={sizes} /> : null}
        {s.webp ? <source type="image/webp" srcSet={s.webp} sizes={sizes} /> : null}
        <img src={url} alt="" {...imgProps} />
      </picture>
    )
  }

  // Graceful image fallback for the gallery (main image + thumbnails). A broken
  // gallery URL first swaps to the catalog image, then to the inline placeholder.
  //
  // It used to loop FOREVER (measured 2026-10-01: 4 gallery URLs requested ~1,310 times each within
  // 12 s of opening a product whose images fail). Two reasons: next/image renders a `srcset` of
  // optimised URLs and the browser loads from srcset, not src, so swapping `src` alone re-requested
  // the SAME failing URL and fired onError again; and `img.onerror = null` never detached React's
  // handler (React listens by delegation, not through the property). Now: srcset/sizes are dropped
  // before every swap, and once on the placeholder any further error is ignored.
  const handleGalleryImgError = useCallback(
    (e) => {
      const img = e.currentTarget
      if (img.dataset.fbStage === 'placeholder') return
      img.removeAttribute('srcset')
      img.removeAttribute('sizes')
      // inside a <picture>, the <source>s would win over the swapped src: take them out first
      if (img.parentElement?.tagName === 'PICTURE') {
        img.parentElement.querySelectorAll('source').forEach((s) => s.remove())
      }
      if (img.dataset.fbStage !== 'catalog' && catalogImg && img.src !== catalogImg) {
        img.dataset.fbStage = 'catalog'
        img.src = catalogImg
        return
      }
      img.dataset.fbStage = 'placeholder'
      img.src = PLACEHOLDER_IMG // a data URI: cannot fail
    },
    [catalogImg],
  )

  const [activeImg, setActiveImg] = useState(0)
  // Reset gallery to the first image on route change, and when the chosen colour swaps the pictures — intentional.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => setActiveImg(0), [param, isOffer, variantColorId])
  // Horizontal-swipe gallery on mouse/touch. (Zoom itself is handled in-place by
  // the custom ImageZoom component below — hover on desktop, touch-drag on mobile.)
  const touchX = useRef(null)

  const onTouchStart = (e) => {
    touchX.current = e.touches[0].clientX
  }
  const onTouchEnd = (e) => {
    if (touchX.current == null) return
    const dx = e.changedTouches[0].clientX - touchX.current
    if (Math.abs(dx) > 40) {
      const n = images.length
      setActiveImg((i) => (dx < 0 ? (i + 1) % n : (i - 1 + n) % n))
    }
    touchX.current = null
  }

  // ── Mobile gallery (< md): native scroll-snap carousel, no zoom ──────────
  // The dot indicator is driven by an IntersectionObserver watching the slides.
  // The desktop zoom gallery is untouched; both render and CSS shows one.
  const carouselRef = useRef(null)
  const slideRefs = useRef([])
  // a programmatic move (a key, a dot) owns the index until its slide is in view: the observer used to set the
  // index from every slide the smooth scroll passed through, so a second key mid-scroll stepped from one of them
  const slideTarget = useRef(null)
  useEffect(() => {
    const root = carouselRef.current
    if (!root) return
    const slides = slideRefs.current.filter(Boolean)
    if (slides.length < 2) return
    const obs = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting && entry.intersectionRatio >= 0.5) {
            const idx = Number(entry.target.dataset.idx)
            if (Number.isNaN(idx)) return
            if (slideTarget.current !== null) {
              if (idx !== slideTarget.current) return
              slideTarget.current = null
            }
            setActiveImg(idx)
          }
        })
      },
      { root, threshold: [0.5, 0.75] },
    )
    slides.forEach((s) => obs.observe(s))
    return () => obs.disconnect()
  }, [images.length])
  const scrollToSlide = useCallback((i) => {
    const root = carouselRef.current
    if (!root || !root.clientWidth) return
    slideTarget.current = i
    // in RTL a scroll-snap track's offsets run negative (Brand Fashion's gallery already scrolls this way)
    root.scrollTo({ left: i * root.clientWidth * (isRTL ? -1 : 1), behavior: 'smooth' })
  }, [isRTL])
  // ← → move between the images (2026-10-21): in the reading direction, wrapping as the swipe does, never
  // from a field, a select, the stepper, the pickers or an open drawer — see useGalleryKeys.
  const goToImage = useCallback(
    (i) => {
      setActiveImg(i)
      scrollToSlide(i)
    },
    [scrollToSlide],
  )
  useGalleryKeys({ count: images.length, index: activeImg, onChange: goToImage, rtl: isRTL })

  // ── Cart ────────────────────────────────────────────────────────────────
  const [quantity, setQuantity] = useState(1)
  // Reset quantity to 1 on route change — intentional.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => setQuantity(1), [param, isOffer])
  const changeQty = (d) => setQuantity((q) => Math.max(1, Math.min(q + d, maxStock || 1)))

  const [isAdding, setIsAdding] = useState(false)
  // THE TAP PAINTS FIRST (2026-11-28, Watchizer's phone INP: Add to cart took 112-208 ms on a 4x-throttled phone): the
  // busy state is a transition and the cart write waits one frame, so the browser paints the pressed button before the
  // page re-renders for the new line. A ref, not the state, refuses a second tap meanwhile.
  const addingRef = useRef(false)
  const handleAdd = useCallback(async () => {
    if (addingRef.current || !inStock) return
    addingRef.current = true
    startTransition(() => setIsAdding(true))
    await new Promise((resolve) => (typeof requestAnimationFrame === 'function' ? requestAnimationFrame(() => setTimeout(resolve, 0)) : setTimeout(resolve, 0)))
    try {
      let result
      if (isOffer) {
        const key = `offer_${offer.id}`
        const existing = cart?.cart_item?.find((i) => getItemKey(i) === key)
        if (existing) result = await updateQuantity(key, existing.quantity + quantity)
        else
          result = await addItem({
            offer_id: offer.id,
            quantity,
            piece_price: finalPrice,
            type_stock: 'Express',
            name: getName(item, 'en'), // analytics only
          })
      } else {
        /*
         * The key now carries the VARIANT (slice 3, 2026-10-21), so this is an ordinary lookup again.
         *
         * Addition B had to refuse to merge whenever a variant was chosen, because the key was the product
         * alone and a second size would have found the first line and incremented it — the wrong size,
         * silently. That workaround is gone: two sizes are two keys and two lines, here and on the server,
         * and re-adding the SAME size correctly finds its line and adds to it.
         */
        const key = getItemKey({ product_id: product.id, variant_id: chosenVariant?.id ?? null })
        const existing = cart?.cart_item?.find((i) => getItemKey(i) === key)
        if (existing) result = await updateQuantity(key, existing.quantity + quantity)
        else
          result = await addItem({
            product_id: product.id,
            ...(chosenVariant ? { variant_id: chosenVariant.id } : {}),
            quantity,
            piece_price: finalPrice,
            type_stock: expressStock > 0 ? 'Express' : 'Market',
            color_band: selectedBand || null,
            color_dial: selectedDial || null,
            name: getName(item, 'en'), // analytics only
          })
      }
      // The server's answer wins (2026-09-28): a refused add was rolled back by the cart store.
      if (result && result.ok === false) {
        showToast(refusedAddMessage(result, isRTL), 'error')
      } else {
        showToast(isRTL ? 'تمت الإضافة إلى السلة!' : 'Added to cart!', 'success')
      }
    } finally {
      addingRef.current = false
      setIsAdding(false)
    }
  }, [
    inStock,
    isOffer,
    chosenVariant,
    offer,
    product,
    item, // getName(item) for the AddToCart pixel event
    getName,
    cart,
    quantity,
    finalPrice,
    expressStock,
    selectedBand,
    selectedDial,
    updateQuantity,
    addItem,
    showToast,
    isRTL,
  ])

  // (SEO title/meta now live in the route's generateMetadata — server-rendered.)

  // ── Analytics: ViewContent (fires once per resolved product/offer) ────────
  const viewedId = isOffer ? offer?.id : product?.id
  // the catalogue's id (core's content_id, 2026-11-12): the old site's id for an old Brand Fashion product, so the pixel,
  // the Conversions API and the feeds agree; Watchizer's is the product id, as before
  const viewedContentId = isOffer ? viewedId : ((v2Product && v2Product.id === product?.id ? v2Product.content_id : null) ?? product?.content_id ?? viewedId)
  useEffect(() => {
    if (viewedId == null) return
    // productId: the catalogue's id, a product only (TikTok's ViewContent, 2026-11-28; Watchizer only, pixels.js)
    trackViewContent({ id: viewedContentId, name: getName(item, 'en'), value: finalPrice, productId: isOffer ? null : product?.id })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [viewedId])

  // ── Brand breadcrumb link ───────────────────────────────────────────────
  const brandHref = useMemo(() => {
    if (isOffer) return '/offers'
    if (!product?.brand_id) return null
    // the brand's own page, never the filtered listing (2026-11-14)
    return brandPageOf(product.brand_id, tables) || `/listing?${buildListingParams({ brands: [product.brand_id] }, {}, tables).toString()}`
  }, [isOffer, product, tables])

  const brandLogo = useMemo(() => {
    if (isOffer || !product?.brand_id) return null
    const b = (tables?.brands || []).find((x) => x.id === product.brand_id)
    return b ? getImageUrl(b.image, 'Brand') : null
  }, [isOffer, product, tables])

  // ── Specifications (built from the watch — the offer's main product in offer mode) ──
  const specSource = isOffer ? offerProduct : product
  // Fashion vs watch. category_type is the top-level "Watches"/"Fashion" label:
  // ProductResource exposes it (EN) as category_type / category_type_name. Fashion
  // items reuse the band_* columns for their single colour/material, so we relabel
  // the colour + drop watch-only spec rows for them.
  const isFashion = useMemo(() => {
    const ct = safeStr(specSource?.category_type || specSource?.category_type_name)
    return /fashion/i.test(ct)
  }, [specSource])

  const specs = useMemo(() => {
    /*
     * v2 route (2026-10-23): core built these rows, labelled them in both languages and attached the units,
     * so there is nothing to assemble here. They are localized at RENDER, not on the server, because the
     * shopper can switch language without a refetch.
     *
     * The compat branch below stays exactly as it was, and is what the two offer routes still run.
     */
    if (v2Specs && !isOffer) return specRowsIn(v2Specs, isRTL ? 'ar' : 'en', v2Product)
    const it = specSource
    if (!it) return []
    const rows = []
    // Locale-aware value picker: the full record ships an `_ar` sibling for FK
    // names; the catalog transform instead ships one already-localized value.
    // Prefer the `_ar` sibling in Arabic, else fall back to the base key.
    const pick = (key) => (isRTL ? (it[key + '_ar'] ?? it[key]) : it[key])
    const add = (en, ar, val) => {
      const v = safeStr(val)
      if (v && !['null', 'undefined', 'N/A'].includes(v))
        rows.push({ label: isRTL ? ar : en, value: v })
    }
    const sized = (val, unit) =>
      val || val === 0 ? `${val} ${safeStr(unit) || ''}`.trim() : ''
    const boolLabel = (v) => {
      if (v === null || v === undefined || v === '') return ''
      const yes = v === 1 || v === '1' || v === true
      return yes ? (isRTL ? 'نعم' : 'Yes') : isRTL ? 'لا' : 'No'
    }
    const colorNames = (arr) =>
      (arr || [])
        .map((c) => (isRTL ? c.color_name_ar || c.name_ar : c.color_name_en || c.name_en))
        .filter(Boolean)
        .join(isRTL ? '، ' : ', ')
    // Locale-aware name for a related model. The full record ships nested objects
    // ({name_en, name_ar}); the catalog transform ships one already-localized
    // string. Objects → pick the current locale (never blindly name_en, which is
    // what safeStr did — that showed English brand/type/grade/gender in Arabic).
    const locName = (v) =>
      v && typeof v === 'object' ? (isRTL ? v.name_ar || v.name_en : v.name_en || v.name_ar) : v
    // Join a list of related models (or a single one) as localized names, with an
    // optional pre-joined string fallback (the resource's *_string aliases).
    const listNames = (v, fallbackStr) =>
      Array.isArray(v)
        ? v.map(locName).filter(Boolean).join(isRTL ? '، ' : ', ')
        : locName(v) || fallbackStr || ''

    // ── Shared (watch + fashion) ──
    add('Brand', 'الماركة', locName(it.brand))
    add('Category', 'الفئة', pick('category_type'))
    add('Type', 'النوع', locName(it.sub_type))
    add('Gender', 'الجنس', listNames(it.gender, it.gender_string))
    add('Grade', 'التصنيف', locName(it.grade) || it.grade_string)
    add('Model Name', 'اسم الموديل', pick('model_name'))
    add('Model Number', 'رقم الموديل', it.model_number)
    // Features render for both watch + fashion. Prefer `features` (objects carry
    // name_en/name_ar); the catalog ships localized strings under the same key.
    add('Features', 'المميزات', listNames(it.features || it.feature, it.feature_string))

    if (isFashion) {
      // Fashion: single colour + material, no watch jargon.
      add('Color', 'اللون', colorNames(it.band_colors || it.band_color))
      add('Material', 'الخامة', pick('band_material'))
      add('Closure', 'الإغلاق', pick('band_closure'))
      add('Country', 'بلد المنشأ', pick('country'))
      add('Stone', 'الحجر', pick('stone'))
      add('Warranty', 'الضمان', warrantyText(it.warranty_years, isRTL, it.warranty_provider))
    if (it.authorized_dealer) add('Seller', 'البائع', isRTL ? DEALER_LABEL.ar : DEALER_LABEL.en)
      // Structured extra specs (bag/wallet/perfume/electronics + dimensions) →
      // readable rows. Known keys get friendly bilingual labels; anything else
      // falls back to a humanized key.
      const EXTRA_LABELS = {
        width_cm:         { en: 'Width', ar: 'العرض', unit: 'cm' },
        height_cm:        { en: 'Height', ar: 'الارتفاع', unit: 'cm' },
        depth_cm:         { en: 'Depth', ar: 'العمق', unit: 'cm' },
        strap_length_cm:  { en: 'Strap Length', ar: 'طول الحزام', unit: 'cm' },
        bag_strap_type:   { en: 'Strap Type', ar: 'نوع الحزام' },
        bag_compartments: { en: 'Compartments', ar: 'الأقسام' },
        laptop_compartment: { en: 'Laptop Compartment', ar: 'جيب لابتوب' },
        waterproof:       { en: 'Waterproof', ar: 'مقاوم للماء' },
        wallet_card_slots:{ en: 'Card Slots', ar: 'جيوب البطاقات' },
        rfid_protection:  { en: 'RFID Protection', ar: 'حماية RFID' },
        coin_pocket:      { en: 'Coin Pocket', ar: 'جيب نقود' },
        perfume_volume:   { en: 'Volume', ar: 'الحجم', unit: 'ml' },
        perfume_type:     { en: 'Type', ar: 'النوع' },
        perfume_scent:    { en: 'Scent', ar: 'الرائحة' },
        elec_battery_capacity: { en: 'Battery', ar: 'البطارية', unit: 'mAh' },
        elec_connectivity:{ en: 'Connectivity', ar: 'الاتصال' },
      }
      const extra = it.extra_attributes
      if (extra && typeof extra === 'object') {
        Object.entries(extra).forEach(([k, v]) => {
          const map = EXTRA_LABELS[k]
          const en = map ? map.en : k.replace(/_/g, ' ').replace(/\b\w/g, (m) => m.toUpperCase())
          const ar = map ? map.ar : en
          const val = typeof v === 'boolean' ? boolLabel(v) : map?.unit ? `${v} ${map.unit}` : v
          add(en, ar, val)
        })
      }
      return rows
    }

    // ── Watch specs ──
    add('Case Material', 'خامة العلبة', pick('dial_case_material') || pick('case_material'))
    add('Dial Color', 'لون الميناء', colorNames(it.dial_colors || it.dial_color))
    add('Band Material', 'خامة السوار', pick('band_material'))
    add('Band Color', 'لون السوار', colorNames(it.band_colors || it.band_color))
    add('Movement', 'الحركة', pick('watch_movement'))
    add('Display Type', 'نوع العرض', pick('dial_display_type'))
    add('Shape', 'الشكل', pick('case_shape'))
    add('Closure Type', 'نوع القفل', pick('band_closure'))
    add('Case Size', 'حجم العلبة', sized(it.case_size, it.case_size_type))
    add('Case Thickness', 'سماكة العلبة', sized(it.case_thickness, it.case_thickness_size_type))
    add('Band Width', 'عرض السوار', sized(it.band_width, it.band_width_size_type))
    add('Band Length', 'طول السوار', sized(it.band_length, it.band_size_type))
    add('Watch Height', 'ارتفاع الساعة', sized(it.watch_height, it.watch_height_size_type))
    add('Watch Width', 'عرض الساعة', sized(it.watch_width, it.watch_width_size_type))
    add('Watch Length', 'طول الساعة', sized(it.watch_length, it.watch_length_size_type))
    add('Water Resistance', 'مقاومة المياه', sized(it.water_resistance, it.water_resistance_size_type))
    add('Glass Material', 'مادة الزجاج', pick('dial_glass_material') || pick('glass_material'))
    add('Interchangeable Dial', 'ميناء قابل للتبديل', boolLabel(it.interchangeable_dial))
    add('Interchangeable Strap', 'سوار قابل للتبديل', boolLabel(it.interchangeable_strap))
    add('Watch Box', 'علبة الساعة', boolLabel(it.watch_box))
    add('Warranty', 'الضمان', warrantyText(it.warranty_years, isRTL, it.warranty_provider))
    if (it.authorized_dealer) add('Seller', 'البائع', isRTL ? DEALER_LABEL.ar : DEALER_LABEL.en)
    add('Country', 'بلد المنشأ', pick('country'))
    add('Stone', 'الحجر', pick('stone'))
    return rows
  }, [specSource, isFashion, isRTL, v2Specs, v2Product, isOffer])

  // ── Description ──
  const description = useMemo(() => {
    const it = isOffer ? offer : product
    if (!it) return ''
    if (isOffer)
      return (
        (isRTL ? it.long_description_ar : it.long_description_en) || it.long_description_en || ''
      )
    if (it.translations?.length) {
      const t =
        it.translations.find((x) => x.locale === language) ||
        it.translations.find((x) => x.locale === 'en')
      if (t?.long_description) return t.long_description
      if (t?.short_description) return t.short_description
    }
    return it.long_description || it.short_description || it.description || ''
  }, [product, offer, isOffer, language, isRTL])

  // DOMPurify needs a DOM, so it can't run during SSR. Sanitize on the client
  // after mount — server + first client render both emit an empty content div
  // (no hydration mismatch); the sanitized HTML fills in post-hydration. (The
  // SEO-critical description already ships in the server meta + JSON-LD.)
  const [descHtml, setDescHtml] = useState('')
  useEffect(() => {
    // Client-only DOMPurify sanitize after mount (no SSR DOM) — intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setDescHtml(description ? DOMPurify.sanitize(description) : '')
  }, [description])

  // ── Ratings / reviews (graceful — empty list if the endpoint errors) ──
  const [ratings, setRatings] = useState([])
  const [newReview, setNewReview] = useState({ value: 0, comment: '' })
  const fetchRatings = useCallback(() => {
    // the older logged-in ratings serve the OFFER page only since 2026-11-18: a product page shows its reviews from core
    // (v2Product.reviews, the Reviews tab); the product_ratings rows stay in the database, untouched
    if (!isOffer) return
    const itemId = offer?.id
    if (!itemId) return
    const endpoint = isOffer ? '/all_offer_rating' : '/all_product_rating'
    const key = isOffer ? 'offer_id' : 'product_id'
    http
      .get(endpoint)
      .then((res) => setRatings((res.data || []).filter((r) => r[key] === itemId)))
      .catch(() => setRatings([]))
  }, [isOffer, offer?.id])
  useEffect(() => {
    fetchRatings()
  }, [fetchRatings])

  // ── The product's tabs and its reviews (2026-11-18) ──
  // Description / Specifications / Reviews under the product's info; the star line under the name opens Reviews.
  // `#reviews` in the address opens it too (on load and when the hash changes). Products only — an offer page keeps its
  // own sections and its older ratings.
  const v2Reviews = isOffer ? null : v2Product?.reviews ?? { count: 0, average: null, items: [] }
  // the tab the page asks ProductTabs for, and how many times it asked (ProductTabs keeps the tab shown itself)
  const [tabAsk, setTabAsk] = useState({ id: null, n: 0 })
  const openReviews = useCallback((e) => {
    if (e?.preventDefault) e.preventDefault()
    setTabAsk((a) => ({ id: 'reviews', n: a.n + 1 }))
    if (typeof window !== 'undefined') {
      if (window.location.hash !== '#reviews') window.history.replaceState(null, '', '#reviews')
      requestAnimationFrame(() => document.getElementById('reviews')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
    }
  }, [])
  useEffect(() => {
    if (isOffer) return undefined
    const onHash = () => {
      if (window.location.hash === '#reviews') openReviews()
    }
    onHash()
    window.addEventListener('hashchange', onHash)
    return () => window.removeEventListener('hashchange', onHash)
  }, [isOffer, openReviews])

  const avgRating = ratings.length
    ? ratings.reduce((a, r) => a + Number(r.rating || 0), 0) / ratings.length
    : ratingValue
  const reviewCount = ratings.length

  const handleSubmitReview = useCallback(async () => {
    if (!userId) {
      showToast(isRTL ? 'يجب تسجيل الدخول أولاً' : 'Please login first', 'warning')
      router.push('/login')
      return
    }
    const comment = DOMPurify.sanitize(newReview.comment || '')
    if (!newReview.value || !comment.trim()) {
      showToast(isRTL ? 'يرجى إدخال تقييم وتعليق' : 'Please enter a rating and comment', 'warning')
      return
    }
    try {
      // Core's rating write (B1, 2026-10-01) takes the customer from the token; one rating per
      // product, a second one replaces the first. Offers are retired (backlog A2: `/offer/…` 404s),
      // so there is no offer rating to send.
      if (isOffer) return
      await http.post('/add_product_rating', null, {
        params: { product_id: product.id, rating: newReview.value, comment },
      })
      setNewReview({ value: 0, comment: '' })
      fetchRatings()
      showToast(isRTL ? 'تم إرسال التقييم!' : 'Review submitted!', 'success')
    } catch {
      showToast(isRTL ? 'تعذّر إرسال التقييم' : 'Could not submit review', 'error')
    }
  }, [userId, newReview, setNewReview, isOffer, product, fetchRatings, showToast, isRTL, router])

  // ── Related products: scored on the SERVER since C-1 stage 4 (core's CompatRelated — the same
  //    rule, parity-tested; it used to run here over the whole catalogue). For an offer, against its
  //    linked product. Asked for only when the section scrolls near. ──
  const [showRelated, setShowRelated] = useState(false)
  const relatedBaseId = (isOffer ? offerProduct : product)?.id
  // What is already in the cart is never suggested (developer, 2026-09-29).
  const inCart = (cart?.cart_item || []).map((i) => i.product_id).filter(Boolean)
  // Two rails (developer's decision, 2026-09-29): add-ons first — suggestions that ADD to the order —
  // then alternatives for a shopper still choosing.
  //
  // v2 route (2026-10-23): ONE call for both rails instead of one per kind. Same scoring — v2's
  // RelatedController runs the very same CompatRelated rules — and `exclude` is honoured there, so what is in
  // the cart is still never suggested. The compat pair below stays for the two OFFER routes, which have no v2
  // product to ask about; only one of the two paths is ever enabled.
  const onV2 = !!v2Specs && !isOffer
  const { data: v2Rails, isError: v2RailsFailed } = useV2Related(
    { slug: param, exclude: inCart },
    { enabled: showRelated && onV2 },
  )
  const { data: addOnsPayload } = useRelated(
    { product: relatedBaseId, kind: 'addons', exclude: inCart },
    { enabled: showRelated && !onV2 },
  )
  const addOns = useCardsOf(onV2 ? v2Rails?.addons : addOnsPayload, language)
  const { data: relatedPayload, isError: relatedFailed } = useRelated(
    { product: relatedBaseId, kind: 'similar', exclude: inCart },
    { enabled: showRelated && !onV2 },
  )
  const related = useCardsOf(onV2 ? v2Rails?.similar : relatedPayload, language)
  // The band keeps its room until the rails have answered (W3, 29 Dec 2026): empty, it let the footer into view and
  // then pushed it out again (CLS 0.72 on a computer).
  const railsWaiting = onV2 ? !v2Rails && !v2RailsFailed : !relatedPayload && !relatedFailed
  // A CALLBACK ref: the observer is attached whenever the band mounts (the cart's suggestions showed
  // that an effect keyed on something else can miss the element once data stops arriving with the page).
  const relatedObserver = useRef(null)
  const relatedRef = useCallback((el) => {
    relatedObserver.current?.disconnect()
    relatedObserver.current = null
    if (!el) return
    const obs = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setShowRelated(true)
          obs.disconnect()
        }
      },
      { rootMargin: '600px' },
    )
    obs.observe(el)
    relatedObserver.current = obs
  }, [])

  // ── Mobile sticky buy bar ──
  const [showSticky, setShowSticky] = useState(false)
  const cartBtnRef = useRef(null)
  useEffect(() => {
    const el = cartBtnRef.current
    if (!el) return
    const obs = new IntersectionObserver(([entry]) => setShowSticky(!entry.isIntersecting), {
      threshold: 0,
    })
    obs.observe(el)
    return () => obs.disconnect()
  }, [item?.id])

  // ── The sections under the product (2026-10-22) ──
  // Description and Reviews open and close on every viewport, each from its own heading button
  // (Disclosure), and start CLOSED: a shopper who wants the text opens it, and the page under the
  // product stays short. Independent, not exclusive — opening one no longer closes another. The
  // specification table keeps its place: open under a plain heading on desktop, the phone's own
  // closed section (both render, CSS shows one — the gallery's pattern, no hydration flip).
  const [openSections, setOpenSections] = useState({})
  const toggleSection = useCallback(
    (id) => setOpenSections((cur) => ({ ...cur, [id]: !cur[id] })),
    [],
  )
  const specsOpen = !!openSections.specs
  const descOpen = !!openSections.desc
  const reviewsOpen = !!openSections.reviews
  const specGrid = (
    <div className="wz-pd-spec-grid">
      {specs.map((row, i) => (
        <div className="wz-pd-spec-item" key={i}>
          <span className="wz-pd-spec-label">{row.label}</span>
          <span className="wz-pd-spec-value">{row.value}</span>
        </div>
      ))}
    </div>
  )

  // ── Share ──
  const handleShare = useCallback(async () => {
    const url = window.location.href
    const title = getName(isOffer ? offer : product, language)
    if (navigator.share) {
      try {
        await navigator.share({ title, url })
      } catch {
        /* user cancelled */
      }
    } else {
      try {
        await navigator.clipboard.writeText(url)
        showToast(isRTL ? 'تم نسخ الرابط!' : 'Link copied!', 'success')
      } catch {
        /* clipboard blocked */
      }
    }
  }, [isOffer, offer, product, language, getName, showToast, isRTL])

  // ── Render: the product fetch failed (a network error, not a 404) and nothing is on screen →
  //    inline error + retry, shown immediately instead of a skeleton that decays into a wrong
  //    "not found". (It keyed on the whole catalogue failing until C-1 stage 4.) ──
  if (fetchState === 'error' && !item) {
    return (
      <div className="wz-pd">
        <div className="wz-pd-notfound" role="alert">
          <h2>{isRTL ? 'تعذّر تحميل المنتج' : "Couldn't load this product"}</h2>
          <p>
            {isRTL
              ? 'تحقّق من اتصالك وحاول مرة أخرى.'
              : 'Check your connection and try again.'}
          </p>
          <button className="wz-pd-notfound-btn" onClick={() => window.location.reload()}>
            {isRTL ? 'إعادة المحاولة' : 'Retry'}
          </button>
        </div>
      </div>
    )
  }

  // ── Render: loading ───────────────────────────────────────────────────
  if (isLoading) {
    return (
      <div className="wz-pd">
        <div className="wz-pd-inner">
          <div className="wz-pd-skel-bc" />
          <div className="wz-pd-grid">
            <div className="wz-pd-skel-gallery">
              <div className="wz-pd-skel-main" />
              <div className="wz-pd-skel-thumbs">
                {Array.from({ length: 4 }).map((_, i) => (
                  <div className="wz-pd-skel-thumb" key={i} />
                ))}
              </div>
            </div>
            <div className="wz-pd-skel-info">
              <div className="wz-pd-skel-line w40" />
              <div className="wz-pd-skel-line w80" />
              <div className="wz-pd-skel-line w60" />
              <div className="wz-pd-skel-line w30" />
              <div className="wz-pd-skel-block" />
              <div className="wz-pd-skel-btn" />
            </div>
          </div>
        </div>
      </div>
    )
  }

  // ── Render: 404 ─────────────────────────────────────────────────────────
  if (notFound) {
    return (
      <div className="wz-pd">
        <div className="wz-pd-notfound">
          <h2>
            {isRTL
              ? isOffer
                ? 'العرض غير موجود'
                : 'المنتج غير موجود'
              : isOffer
                ? 'Offer not found'
                : 'Product not found'}
          </h2>
          <p>
            {isRTL
              ? 'العنصر الذي تبحث عنه غير متوفر.'
              : "The item you're looking for doesn't exist."}
          </p>
          <button className="wz-pd-notfound-btn" onClick={() => router.push('/listing')}>
            {isRTL ? 'تصفح كل المنتجات' : 'Browse all products'}
          </button>
        </div>
      </div>
    )
  }

  // ── Render: detail ──────────────────────────────────────────────────────
  const cartLabel = !inStock
    ? isRTL
      ? 'غير متوفر'
      : 'Out of Stock'
    : isAdding
      ? isRTL
        ? 'جارٍ الإضافة…'
        : 'Adding…'
      : // "Add to Cart" for Market stock too (developer, 2026-09-29): the label was "Pre-Order", but the
        // order is the same either way, and Market's longer delivery is explained in the e-mail sent
        // after ordering — not weighed by the shopper before buying.
        isRTL
        ? 'أضف إلى السلة'
        : 'Add to Cart'

  const stockTone = isOffer
    ? offerStock > 0
      ? 'express'
      : 'out'
    : expressStock > 0
      ? 'express'
      : marketStock > 0
        ? 'market'
        : 'out'

  const stockLabel = isOffer
    ? offerStock > 0
      ? isRTL
        ? `متوفر · ${offerStock}`
        : `In stock · ${offerStock}`
      : isRTL
        ? 'غير متوفر'
        : 'Out of stock'
    : expressStock > 0
      ? isRTL
        ? `إكسبريس · ${expressStock} متاح`
        : `Express · ${expressStock} in stock`
      : marketStock > 0
        ? isRTL
          ? `ماركت · ${marketStock} متاح`
          : `Market · ${marketStock} in stock`
        : isRTL
          ? 'غير متوفر'
          : 'Out of stock'

  // `lowStock` lived here to drive a second "Only N left" beside the stock dot. TrustSignals is
  // given `stockLeft` below and decides for itself, so there is one owner of that sentence now.

  return (
    <div className={`wz-pd${offerClass(liveOffer)}`} dir={isRTL ? 'rtl' : 'ltr'}>
      <div className="wz-pd-inner">
        {/* Breadcrumb */}
        <nav className="wz-pd-bc" aria-label="Breadcrumb">
          <Link href="/" className="wz-pd-bc-link">
            {isRTL ? 'الرئيسية' : 'Home'}
          </Link>
          <span className="wz-pd-bc-sep">/</span>
          {isOffer ? (
            <Link href="/offers" className="wz-pd-bc-link">
              {isRTL ? 'العروض' : 'Offers'}
            </Link>
          ) : brandLabel && brandHref ? (
            <Link href={brandHref} className="wz-pd-bc-link">
              {brandLabel}
            </Link>
          ) : (
            <Link href="/listing" className="wz-pd-bc-link">
              {isRTL ? 'كل المنتجات' : 'All Products'}
            </Link>
          )}
          <span className="wz-pd-bc-sep">/</span>
          <span className="wz-pd-bc-current">{name}</span>
        </nav>

        {/* Mobile-only summary: brand + name + price, fills the space above the
            image so the first viewport is informative (hidden on desktop). */}
        <div className="wz-pd-mobile-summary" dir={isRTL ? 'rtl' : 'ltr'}>
          {brandLabel && <p className="wz-pd-ms-brand">{brandLabel}</p>}
          <h1 className="wz-pd-ms-name">{name}</h1>
          {v2Reviews ? <ReviewStarLine reviews={v2Reviews} lang={isRTL ? 'ar' : 'en'} onOpen={openReviews} /> : null}
          <div className="wz-pd-ms-price">
            <span className={hasSale ? 'wz-pd-ms-sale' : 'wz-pd-ms-regular'}>
              {fmt(finalPrice)} {currency}
            </span>
            {hasSale && (
              <>
                <span className="wz-pd-ms-orig">
                  {fmt(price)} {currency}
                </span>
                <span className="wz-pd-ms-discount">−{discount}%</span>
              </>
            )}
          </div>
        </div>

        <div className="wz-pd-grid">
          {/* ── Gallery ── */}
          <div className="wz-pd-gallery">
            {/* the warranty recorded in the data (D2, 2026-12-11): under the breadcrumb, above the photos */}
            {!isOffer ? <WarrantyBadge product={v2Product} lang={isRTL ? 'ar' : 'en'} /> : null}
            {season && !isOffer ? <GiftBadge productId={product?.id} /> : null}
            {/* what a screen reader hears when the image changes — by key, thumbnail or swipe */}
            {images.length > 1 && (
              <p className="wz-pd-sr" aria-live="polite" aria-atomic="true">
                {imagePosition(activeImg, images.length, isRTL)}
              </p>
            )}
            {/* DESKTOP (md+): in-place hover/zoom + thumbnails — unchanged. */}
            <div className="wz-pd-gallery-desktop">
              <div
                className="wz-pd-main"
                onTouchStart={onTouchStart}
                onTouchEnd={onTouchEnd}
              >
                {/* key forces a clean remount when the selected image changes so
                    the hover-zoom always targets the current main image. */}
                <ImageZoom
                  key={images[activeImg]}
                  src={images[activeImg]}
                  alt={altOf(images[activeImg], activeImg)}
                  width={600}
                  height={600}
                  zoomScale={2.5}
                  className="wz-pd-main-img-zoom"
                  onError={handleGalleryImgError}
                  sources={pictureSources(srcsetOf(images[activeImg]))}
                  sizes={SIZES.galleryMain}
                />
                {hasSale && <span className="wz-pd-discount">−{discount}%</span>}
                <GiftOfferBadge product={v2Product} price={finalPrice} lang={isRTL ? 'ar' : 'en'} />
              </div>

              {images.length > 1 && (
                <div className="wz-pd-thumbs">
                  {images.map((img, i) => (
                    <button
                      key={img + i}
                      className={`wz-pd-thumb${i === activeImg ? ' is-active' : ''}`}
                      onClick={() => setActiveImg(i)}
                      aria-label={`Image ${i + 1}`}
                    >
                      {picture(img, SIZES.thumb, { alt: altOf(img, i), width: 48, height: 48, loading: 'lazy', decoding: 'async', onError: handleGalleryImgError }) ?? (
                        <Image
                          src={img}
                          alt={altOf(img, i)}
                          width={48}
                          height={48}
                          quality={70}
                          onError={handleGalleryImgError}
                        />
                      )}
                    </button>
                  ))}
                </div>
              )}
            </div>

            {/* MOBILE (< md): native scroll-snap carousel, no zoom/lightbox. The first slide is the phone's largest paint:
                fetched at high priority (2026-11-26, Core Web Vitals), the others lazily. */}
            <div className="wz-pd-gallery-mobile">
              <div className="wz-pd-carousel" ref={carouselRef}>
                {images.map((img, i) => (
                  <div
                    className="wz-pd-slide"
                    key={img + i}
                    data-idx={i}
                    ref={(el) => {
                      slideRefs.current[i] = el
                    }}
                  >
                    {picture(img, SIZES.galleryMain, { alt: altOf(img, i), width: 600, height: 600, loading: i === 0 ? 'eager' : 'lazy', fetchPriority: i === 0 ? 'high' : undefined, decoding: 'async', className: 'wz-pd-slide-img', onError: handleGalleryImgError }) ?? (
                      <Image
                        src={img}
                        alt={altOf(img, i)}
                        width={600}
                        height={600}
                        quality={80}
                        className="wz-pd-slide-img"
                        onError={handleGalleryImgError}
                      />
                    )}
                    {hasSale && i === 0 && <span className="wz-pd-discount">−{discount}%</span>}
                    {i === 0 ? <GiftOfferBadge product={v2Product} price={finalPrice} lang={isRTL ? 'ar' : 'en'} /> : null}
                  </div>
                ))}
              </div>
              {images.length > 1 && (
                <div className="wz-pd-dots">
                  {images.map((_, i) => (
                    <span
                      key={i}
                      className={`wz-pd-dot${i === activeImg ? ' is-active' : ''}`}
                      onClick={() => scrollToSlide(i)}
                    />
                  ))}
                </div>
              )}
            </div>
            {/* desktop: under the gallery card (the phone's copy follows the trust list) */}
            {season && !isOffer ? <GiftWrapNotice format={seasonPrice} className="ssn-only-wide" /> : null}
          </div>

          {/* ── Info ── */}
          <div className="wz-pd-info">
            {brandLabel &&
              (brandHref ? (
                <Link href={brandHref} className="wz-pd-brand wz-pd-hide-mobile">
                  {brandLogo && (
                    <Image
                      src={brandLogo}
                      alt=""
                      className="wz-pd-brand-logo"
                      width={28}
                      height={28}
                      quality={80}
                    />
                  )}
                  <span>{brandLabel}</span>
                </Link>
              ) : (
                <span className="wz-pd-brand wz-pd-hide-mobile">
                  <span>{brandLabel}</span>
                </span>
              ))}
            <h2 className="wz-pd-name wz-pd-hide-mobile">{name}</h2>
            {season ? (
              // the season's line at the end of the review row: one row of the star line's own height, so nothing below moves
              <div className="ssn-starrow wz-pd-hide-mobile">
                {v2Reviews ? <ReviewStarLine reviews={v2Reviews} lang={isRTL ? 'ar' : 'en'} onOpen={openReviews} /> : <span />}
                <PerfectGift />
              </div>
            ) : v2Reviews ? (
              <ReviewStarLine reviews={v2Reviews} lang={isRTL ? 'ar' : 'en'} onOpen={openReviews} className="wz-pd-hide-mobile" />
            ) : null}

            {isOffer && avgRating > 0 && (
              <div className="wz-pd-rating" aria-label={`${avgRating.toFixed(1)} / 5`}>
                <span
                  className="wz-pd-stars"
                  style={{ '--rating': Math.max(0, Math.min(5, avgRating)) }}
                >
                  ★★★★★
                </span>
                <span className="wz-pd-rating-num">
                  {avgRating.toFixed(1)}
                  {reviewCount > 0 ? ` · ${reviewCount} ${isRTL ? 'تقييم' : 'reviews'}` : ''}
                </span>
              </div>
            )}

            <div className="wz-pd-divider wz-pd-hide-mobile" />

            <OfferNote offer={liveOffer} lang={isRTL ? 'ar' : 'en'} />

            {/* Price */}
            <div className="wz-pd-prices wz-pd-hide-mobile">
              <span className={`wz-pd-price${hasSale ? ' wz-pd-price--sale' : ''}`}>
                {fmt(finalPrice)} {currency}
              </span>
              {hasSale && (
                <span className="wz-pd-price-orig">
                  {fmt(price)} {currency}
                </span>
              )}
              {hasSale && <span className="wz-pd-save">−{discount}%</span>}
            </div>

            {/* Stock */}
            {/* The low-stock warning is NOT repeated here. `TrustSignals` prints it once, lower
                down, beside the returns and payment facts where a shopper is actually deciding;
                saying it twice on one page reads as pressure rather than information. */}
            <div className={`wz-pd-stock wz-pd-stock--${stockTone}`}>
              <span className="wz-pd-stock-dot" />
              <span className="wz-pd-stock-text">{stockLabel}</span>
            </div>

            {/* Colors (products only). Fashion items reuse band_color as their single
                product colour — hide the watch-only "Dial Color" and relabel the band
                swatch as plain "Color" so bags/belts don't show watch terminology. */}
            {!isOffer && !isFashion && dialColors.length > 0 && (
              <FinishRow
                label={isRTL ? 'لون الميناء' : 'Dial Color'}
                colors={dialColors}
                isRTL={isRTL}
              />
            )}
            {!isOffer && bandColors.length > 0 && (
              <FinishRow
                label={
                  isFashion ? (isRTL ? 'اللون' : 'Color') : isRTL ? 'لون السوار' : 'Band Color'
                }
                colors={bandColors}
                isRTL={isRTL}
              />
            )}

            {/*
              ── THE PICKER (Addition B, 2026-10-23) ──────────────────────────────────────────────
              Designed for THIS page, not copied from Brand Fashion's (which is circular hex swatches and
              rounded pills). It borrows the page's own two habits instead: the spec table's label/value
              pair, and the quantity stepper's hairline 6px control. So each axis reads as a spec row whose
              value you can change - the label on one side, the current choice on the other - over a row of
              hairline chips. The chosen chip takes the add button's ink fill, so "selected" and "what the
              button will act on" are one visual statement rather than two.

              A colour chip carries its swatch AND its name: a watch buyer picks "Navy", and a word is also
              what a screen reader and a translation can carry, where a bare circle is not. A sold-out value
              is struck through rather than hidden, because hiding it says the size does not exist.
            */}
            {variantRows.length > 0 && (
              <div className="wz-pd-opts">
                {hasColourAxis && (
                  <div className="wz-pd-opt">
                    <div className="wz-pd-opt-head">
                      <span className="wz-pd-opt-label">{isRTL ? 'اللون' : 'Colour'}</span>
                      <span className="wz-pd-opt-value">
                        {variantColorId == null
                          ? isRTL
                            ? 'لم يتم الاختيار'
                            : 'Not chosen'
                          : getLocalized(variantColours.find((c) => c.id === variantColorId)?.name)}
                      </span>
                    </div>
                    <div className="wz-pd-opt-row" role="radiogroup" aria-label={isRTL ? 'اللون' : 'Colour'}>
                      {variantColours.map((c) => {
                        const sold = !colourOfferable(c.id)
                        const on = variantColorId === c.id
                        // the chip carries the row's OWN photo where the dashboard marked one (Part 1), the hex otherwise
                        const photo = swatchFor(v2Product?.images, variantRows, c.id)
                        return (
                          <button
                            key={c.id}
                            type="button"
                            role="radio"
                            aria-checked={on}
                            aria-disabled={sold || undefined}
                            className={`wz-pd-chip${photo ? ' wz-pd-chip--photo' : ''}${on ? ' is-on' : ''}${sold ? ' is-sold' : ''}`}
                            onClick={() => {
                              if (sold) return
                              setVariantColorId(on ? null : c.id)
                            }}
                          >
                            {photo ? (
                              <img className="wz-pd-chip-photo" src={photo.src} alt="" loading="lazy" decoding="async" draggable={false} />
                            ) : (
                              <span className="wz-pd-chip-swatch" style={{ background: c.hex || 'transparent' }} />
                            )}
                            <span className="wz-pd-chip-text">{getLocalized(c.name)}</span>
                            {sold && (
                              <span className="wz-pd-sr">{isRTL ? 'غير متاح' : 'Sold out'}</span>
                            )}
                          </button>
                        )
                      })}
                    </div>
                  </div>
                )}
                {hasSizeAxis && (
                  <div className="wz-pd-opt">
                    <div className="wz-pd-opt-head">
                      <span className="wz-pd-opt-label">{isRTL ? 'المقاس' : 'Size'}</span>
                      <span className="wz-pd-opt-value">
                        {variantSizeId == null
                          ? isRTL
                            ? 'لم يتم الاختيار'
                            : 'Not chosen'
                          : getLocalized(variantSizes.find((s) => s.id === variantSizeId)?.name)}
                      </span>
                    </div>
                    <div className="wz-pd-opt-row" role="radiogroup" aria-label={isRTL ? 'المقاس' : 'Size'}>
                      {variantSizes.map((s) => {
                        const sold = !sizeOfferable(s.id)
                        const on = variantSizeId === s.id
                        return (
                          <button
                            key={s.id}
                            type="button"
                            role="radio"
                            aria-checked={on}
                            aria-disabled={sold || undefined}
                            className={`wz-pd-chip wz-pd-chip--text${on ? ' is-on' : ''}${sold ? ' is-sold' : ''}`}
                            onClick={() => {
                              if (sold) return
                              setVariantSizeId(on ? null : s.id)
                            }}
                          >
                            <span className="wz-pd-chip-text">{getLocalized(s.name)}</span>
                            {sold && (
                              <span className="wz-pd-sr">{isRTL ? 'غير متاح' : 'Sold out'}</span>
                            )}
                          </button>
                        )
                      })}
                    </div>
                  </div>
                )}
                {variantNeeds && <p className="wz-pd-opt-need">{variantNeeds}</p>}
              </div>
            )}

            {/* Quantity + actions */}
            <div className="wz-pd-actions">
              <div className="wz-pd-qty">
                <button
                  onClick={() => changeQty(-1)}
                  disabled={quantity <= 1}
                  aria-label={isRTL ? 'تقليل الكمية' : 'Decrease quantity'}
                >
                  −
                </button>
                <span>{quantity}</span>
                <button
                  onClick={() => changeQty(1)}
                  disabled={quantity >= (maxStock || 1)}
                  aria-label={isRTL ? 'زيادة الكمية' : 'Increase quantity'}
                >
                  +
                </button>
              </div>

              <button
                ref={cartBtnRef}
                className={`wz-pd-add${isAdding ? ' is-added' : ''}`}
                onClick={handleAdd}
                disabled={!inStock || isAdding}
                aria-busy={isAdding}
              >
                {cartLabel}
              </button>

              <button
                className="wz-pd-share"
                onClick={handleShare}
                aria-label={isRTL ? 'مشاركة' : 'Share'}
                title={isRTL ? 'مشاركة' : 'Share'}
              >
                <FiShare2 />
              </button>
            </div>
            {/* phones: the season's line sits BELOW the add-to-cart button, so the price and the button keep their places */}
            {season ? <PerfectGift className="ssn-only-phone" /> : null}

            {/* Out of stock: the page still shows everything, and here the shopper can ask to be
                e-mailed when it's back — one tap when signed in (2026-10-01). */}
            {!inStock && !isOffer && product?.id ? <StockAlertForm productId={product.id} isRTL={isRTL} /> : null}

            {/* Short description */}
            {(item?.short_description ||
              item?.short_description_en ||
              item?.short_description_ar) && (
              <p className="wz-pd-short">
                {safeStr(
                  isOffer
                    ? isRTL
                      ? item.short_description_ar
                      : item.short_description_en
                    : item.short_description,
                )}
              </p>
            )}

            {/* Trust badges + live social proof / low-stock urgency */}
            <TrustSignals
              variant="pdp"
              // a product's rating is the star line under its name (2026-11-18): not repeated here
              rating={isOffer ? avgRating : 0}
              reviewCount={isOffer ? reviewCount : 0}
              stockLeft={inStock ? maxStock : null}
              isRTL={isRTL}
              isFashion={isFashion}
              authenticity={!(searchClass ?? v2Product?.search)}
              // pick up in store (click & collect): the page's server read, so the row is in the first paint
              pickup={isOffer ? null : pickupFrom(pickup)}
            />
            {season && !isOffer ? <GiftWrapNotice format={seasonPrice} className="ssn-only-phone" /> : null}
          </div>
        </div>

        {/* ── The product's tabs (2026-11-18): Description / Specifications / Reviews, on every width. Every
            panel is in the HTML (the hidden ones carry `hidden`); #reviews and the star line open Reviews. */}
        {!isOffer && (() => {
          const lang = isRTL ? 'ar' : 'en'
          const reviewTotal = Number(v2Reviews?.count || 0)
          const tabs = [
            ...(description
              ? [{ id: 'desc', label: isRTL ? 'الوصف' : 'Description', panel: <div className="wz-pd-desc-content" dangerouslySetInnerHTML={{ __html: descHtml }} /> }]
              : []),
            ...(specs.length > 0 ? [{ id: 'specs', label: isRTL ? 'المواصفات' : 'Specifications', panel: specGrid }] : []),
            {
              id: 'reviews',
              label: `${isRTL ? 'التقييمات' : 'Reviews'}${reviewTotal > 0 ? ` (${reviewTotal})` : ''}`,
              panel: <ReviewsPanel reviews={v2Reviews} form={v2Product?.review_form} productId={v2Product?.id ?? product?.id} lang={lang} />,
            },
          ]
          return (
            <ProductTabs
              id="reviews"
              tabs={tabs}
              active={tabAsk.id && tabs.some((t) => t.id === tabAsk.id) ? tabAsk.id : tabs[0].id}
              request={tabAsk.n}
              isRTL={isRTL}
              label={isRTL ? 'تفاصيل المنتج' : 'Product details'}
            />
          )
        })()}

        {/* ── OFFER PAGES keep their sections and older ratings (2026-11-18) ── */}
        {isOffer && (<>
        {/* ── Specifications ── open under a plain heading on desktop; the phone's own closed
            section. Both render (SSR-safe, no hydration flip); ProductDetail.css shows one.
            The TABLE is in the HTML once (2026-11-14, SEO Phase 1 item 7: every product page served
            it twice): the phone's section starts closed, so its rows are drawn when it is opened —
            nothing is on screen before that, so nothing moves. */}
        {specs.length > 0 && (
          <>
            <section className="wz-pd-section wz-pd-specs wz-pd-specs--desktop" aria-labelledby="wz-pd-specs-title">
              <h2 className="wz-pd-section-title" id="wz-pd-specs-title">
                {isRTL ? 'المواصفات' : 'Specifications'}
              </h2>
              <div className="wz-pd-section-body">{specGrid}</div>
            </section>
            <Disclosure
              id="wz-pd-specs"
              as="h2"
              className="wz-pd-section wz-pd-specs wz-pd-specs--phone"
              headClassName="wz-pd-section-head"
              label={isRTL ? 'المواصفات' : 'Specifications'}
              open={specsOpen}
              onToggle={() => toggleSection('specs')}
            >
              {specsOpen ? specGrid : null}
            </Disclosure>
          </>
        )}

        {/* ── Description ── closed until opened, the text served regardless; the full inner
            width in two columns on desktop (ProductDetail.css) */}
        {description && (
          <Disclosure
            id="wz-pd-desc"
            as="h2"
            className="wz-pd-section wz-pd-desc"
            headClassName="wz-pd-section-head"
            label={isRTL ? 'الوصف' : 'Description'}
            open={descOpen}
            onToggle={() => toggleSection('desc')}
          >
            <div className="wz-pd-desc-content" dangerouslySetInnerHTML={{ __html: descHtml }} />
          </Disclosure>
        )}

        {/* ── Ratings & reviews ── closed until opened */}
        <Disclosure
          id="wz-pd-reviews"
          as="h2"
          className="wz-pd-section wz-pd-ratings"
          headClassName="wz-pd-section-head"
          label={`${isRTL ? 'التقييمات' : 'Reviews'}${reviewCount > 0 ? ` (${reviewCount})` : ''}`}
          open={reviewsOpen}
          onToggle={() => toggleSection('reviews')}
        >
          <div className="wz-pd-acc-inner">
          <div className="wz-pd-ratings-summary">
            <div className="wz-pd-ratings-avg">{(avgRating || 0).toFixed(1)}</div>
            <div className="wz-pd-ratings-meta">
              <Stars value={avgRating} size={18} />
              <p className="wz-pd-ratings-count">
                {reviewCount > 0
                  ? `${reviewCount} ${isRTL ? 'تقييم' : reviewCount === 1 ? 'review' : 'reviews'}`
                  : isRTL
                    ? 'لا توجد تقييمات بعد'
                    : 'No reviews yet'}
              </p>
            </div>
          </div>

          {ratings.length > 0 && (
            <div className="wz-pd-reviews">
              {ratings.map((r) => (
                <div className="wz-pd-review" key={r.id}>
                  <div className="wz-pd-review-head">
                    <Stars value={Number(r.rating)} size={13} />
                    <span className="wz-pd-review-name">
                      {r.user_name || r.first_name || (isRTL ? 'عميل' : 'Customer')}
                    </span>
                    {r.created_at && (
                      <span className="wz-pd-review-date">
                        {new Date(r.created_at).toLocaleDateString(isRTL ? 'ar-EG' : 'en-US')}
                      </span>
                    )}
                  </div>
                  {r.comment && <p className="wz-pd-review-text">{r.comment}</p>}
                </div>
              ))}
            </div>
          )}

          {userId ? (
            <div className="wz-pd-review-form">
              <h3>{isRTL ? 'أضف تقييمك' : 'Write a review'}</h3>
              <Stars
                value={newReview.value}
                size={26}
                onSelect={(v) => setNewReview((p) => ({ ...p, value: v }))}
              />
              <textarea
                className="wz-pd-review-input"
                rows={3}
                placeholder={isRTL ? 'اكتب تعليقك...' : 'Write your comment...'}
                value={newReview.comment}
                onChange={(e) => setNewReview((p) => ({ ...p, comment: e.target.value }))}
              />
              <button className="wz-pd-review-submit" onClick={handleSubmitReview}>
                {isRTL ? 'إرسال التقييم' : 'Submit Review'}
              </button>
            </div>
          ) : (
            <p className="wz-pd-review-login">
              {isRTL ? 'سجّل الدخول لكتابة تقييم' : 'Login to write a review'}
            </p>
          )}
          </div>
        </Disclosure>
        </>)}
      </div>

      {/* ── Related (full-width band) ── */}
      <div className={`wz-pd-related-band${railsWaiting ? ' is-waiting' : ''}`} ref={relatedRef}>
        {showRelated && (addOns.length > 0 || related.length > 0) && (
          <div className="wz-pd-related-inner">
            {/* Add-ons first: other kinds of product that go with this one (developer, 2026-09-29). */}
            {addOns.length > 0 && (
              <ProductSlider
                gradeproducts={addOns}
                text={{
                  title: { en: 'Pairs Well With', ar: 'يتناسب مع' },
                  description: { en: '', ar: '' },
                }}
              />
            )}
            {/* Then alternatives of the same kind, for a shopper still choosing. */}
            {related.length > 0 && (
              <ProductSlider
                gradeproducts={related}
                text={{
                  title: { en: 'Similar Styles', ar: 'تصاميم مشابهة' },
                  description: { en: '', ar: '' },
                }}
              />
            )}
          </div>
        )}
      </div>

      {/* ── Mobile sticky buy bar ── */}
      <div className={`wz-pd-sticky${showSticky ? ' is-visible' : ''}`}>
        <div className="wz-pd-sticky-price">
          <span className={`wz-pd-sticky-amount${hasSale ? ' wz-pd-sticky-amount--sale' : ''}`}>
            {fmt(finalPrice)} {currency}
          </span>
          {hasSale && (
            <span className="wz-pd-sticky-orig">
              {fmt(price)} {currency}
            </span>
          )}
        </div>
        <button
          className="wz-pd-sticky-add"
          onClick={handleAdd}
          disabled={!inStock || isAdding}
          aria-busy={isAdding}
        >
          {cartLabel}
        </button>
      </div>

      <BackToTop />
    </div>
  )
}

export default memo(ProductDetailClient)
