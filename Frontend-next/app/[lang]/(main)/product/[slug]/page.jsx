import { permanentRedirect, redirect, notFound } from 'next/navigation'
import { noSlug } from '@/src/utils/productUrl'
import { markGone } from '@/src/lib/goneMark'
import { reportedNotFound } from '@/src/lib/notFoundReport'
import { getServerProductCard, fetchProductByName, localizedProduct, getServerTables, getServerNav } from '@/src/lib/serverCatalog'
import { getServerV2Pickup, getServerV2Product, getServerV2Redirect, getServerShippingFees } from '@/src/lib/serverV2'
import { fromV2Product } from '@/src/lib/v2Product'
import { transformProductData } from '@/src/utils/transformProduct'
import { requestLang, localePath } from '@/src/lib/requestLang'
import { buildGroupSeo, buildProductSeo, SEO_DOMAIN } from '@/src/lib/detailSeo'
import { inGroupLd, memberOf } from '@/src/lib/productGroup'
import { toSlug, brandSlug } from '@/src/utils/slugs'
import ProductDetailClient from '@/src/Components/Product/ProductDetailClient'
import GroupProduct from '@/src/Components/Product/GroupProduct'
import { safeJsonLd } from '@/src/lib/safeJsonLd'

// ISR: server-render the PDP (with product data + JSON-LD in the HTML for SEO),
// cache, revalidate every 5 min — matching the products query staleTime.
// CACHED (2026-11-28, Michael's M3): one copy per address (en and ar apart), held at most five minutes and dropped
// at once when core's stamp changes (cache-handler.js). Refreshed in the background from four minutes on.
export const revalidate = 240
// cached on its first visit: no product is rendered ahead at build time
export function generateStaticParams() {
  return []
}

// Resolve the product ONCE per request. The getters are React-cached, so generateMetadata + the page
// body share ONE upstream fetch. Core's slug/id lookup first, then the by-name endpoint for legacy
// raw-title URLs.
//
// null (→ 404) ONLY when core answered "no such product" to BOTH lookups (2026-09-30). When core could
// not answer (a 429 from its rate limit, a 5xx, a timeout) the CoreUnavailableError propagates to the
// error boundary: a 5xx, so Google comes back later instead of dropping a real product from its index.
/**
 * The v2 read (2026-10-23): ONE product from `v2/{storefront}/products/{slug}`, adapted to the cards shape
 * every consumer here already reads. null when v2 does not know the slug — which is NOT the same as "no such
 * product", and is why the compat ladder below still exists.
 */
async function resolveFromV2(param) {
  const page = await getServerV2Product(param)
  if (!page) return null
  return adaptV2(page)
}

async function adaptV2(page) {
  const adapted = fromV2Product(page)
  if (!adapted) return null
  let tables = {}
  try {
    tables = await getServerTables()
  } catch {
    // the card still renders from its own row, as on the compat path
  }
  // the payload's gallery rows, as the client's `useCardsOf` passes them too (2026-10-21: `[]` here and an
  // adapter that set nothing left the server-rendered page, and so the first paint, with one image)
  const [product] = transformProductData(adapted.payload.products, tables, adapted.payload.ratings, adapted.payload.images, 'en')
  if (!product) return null
  // `specs` being present is also what tells ProductDetailClient the full record is already here, so the
  // browser makes no second call for it.
  return { product, ratings: [], tables, payload: adapted.payload, specs: adapted.specs, related: adapted.related, v2Product: page.product, group: page.group ?? null }
}

async function resolveProduct(param) {
  let failure = null
  /*
   * v2 FIRST, compat as the fallback ladder (2026-10-23, slice 1's second half).
   *
   * Measured before the move: v2's `products/{slug}` is SLUG-ONLY — a numeric id 404s, and there is no
   * by-name endpoint at all — while compat resolves both. Watchizer is live and indexed, with numeric-id and
   * raw-title URLs in Google, so v2 answering "no" cannot be allowed to mean 404. The ladder below is the one
   * that already existed; v2 is simply a faster, richer rung above it.
   */
  try {
    const fromV2 = await resolveFromV2(param)
    if (fromV2) return fromV2
  } catch (err) {
    // v2 could not answer: compat may still know this product, and only its "no" can prove a 404
    failure = err
  }
  try {
    // ONE product from core (`catalog/product`, the same slug rule) — C-1 stage 4. The page used to
    // load the whole catalogue here and search it.
    const card = await getServerProductCard(param)
    if (card) return { product: card.product, ratings: card.ratings, tables: card.tables, payload: card.payload }
  } catch (err) {
    // core could not answer the slug lookup: the by-name endpoint may still find it, but its "no"
    // can no longer prove the product does not exist. `failure` may already hold v2's.
    failure = failure || err
  }
  let byName
  try {
    byName = await fetchProductByName(param)
  } catch (err) {
    throw failure || err
  }
  if (!byName) {
    if (failure) throw failure
    return null
  }
  // Strict match: the by-name endpoint can return a FUZZY/near match for an
  // unknown slug (a soft-200 of the wrong product). Only accept it when the
  // requested param genuinely identifies THIS product — its numeric id, or a slug
  // that normalizes to the product's own slug (so legit legacy raw-title URLs
  // still resolve, then canonical-redirect). Otherwise treat it as not-found.
  let decoded = param
  try {
    decoded = decodeURIComponent(param)
  } catch {
    // malformed %-escape → compare the raw param
  }
  const requested = toSlug(decoded)
  const identifies =
    (/^\d+$/.test(param) && Number(param) === Number(byName.id)) ||
    requested === toSlug(byName.name || '') ||
    requested === toSlug(byName.product_title || '') ||
    requested === toSlug(byName.name_en || '')
  if (!identifies) return null
  return { product: byName, ratings: [], tables: null, payload: null }
}

/** A product's SEO from its resolved record: its page's, and on a group's page each product's own. */
const seoOf = (resolved, lang, fees = null) =>
  buildProductSeo(resolved.product, {
    ratings: resolved.ratings,
    tables: resolved.tables,
    lang,
    localized: localizedProduct(resolved, lang),
    meta: resolved.payload?.meta,
    // the catalogue's record, for the title and description built from it (2026-11-14)
    v2: resolved.v2Product ?? null,
    fees,
  })

/** A product GROUP's page (2 Jan 2027): its own title, address and structured data, with each product's inside. */
async function groupSeo(group, lang, fees = null) {
  const lds = new Map()
  for (const m of group.members) {
    const one = group.details?.[m.id] ? await adaptV2({ product: group.details[m.id] }) : null
    if (one) lds.set(m.id, seoOf(one, lang, fees))
  }
  return buildGroupSeo(group, lang, lds)
}

// An unresolved RAW TITLE (2026-10-09, 404 map): an old link to a product title that no longer exists —
// "/product/Michael Kors Women's Silver Stainless Steel Watch MK5626" — goes to its brand's page (308)
// instead of a 404, when the title STARTS with a brand that has products on this storefront (the
// longest such brand wins). Only a raw title: spaces, capitals, apostrophes or non-ASCII. A clean slug
// that resolves to nothing stays a 404 — the seeder's invented URLs (/product/longines-conquest) were
// never real pages and must not become redirects. No brand prefix → 404, as before.
async function notFoundOrBrand(param, urlLang) {
  let decoded = param
  try {
    decoded = decodeURIComponent(param)
  } catch {
    // malformed %-escape → the raw param
  }
  // core's redirect map FIRST (2026-12-06, the Tissot ads): an old slug, or a URL built from an old title, leads to
  // the stored slug in one permanent redirect. A failure to ask throws (500): a lookup failure is never a 404.
  const moved = await getServerV2Redirect(`/product/${decoded}`)
  // a product group whose page is off for now (2 Jan 2027: 302) leads to its product and is asked again next time
  if (moved?.to) (moved.status === 302 ? redirect : permanentRedirect)(localePath(moved.to, urlLang))
  if (/[\s'’A-Z]|[^\x00-\x7F]/.test(decoded)) {
    const slug = toSlug(decoded)
    const [tables, nav] = await Promise.all([getServerTables(), getServerNav()])
    const live = new Set(nav?.brand_ids || [])
    let best = ''
    for (const b of tables?.brands || []) {
      if (!live.has(b.id)) continue
      const bs = brandSlug(b)
      if (bs && bs.length > best.length && (slug === bs || slug.startsWith(`${bs}-`))) best = bs
    }
    if (best) permanentRedirect(localePath(`/brand/${best}`, urlLang))
  }
  // a cached route (M3): the report from what the middleware handed over, never the request's headers
  await reportedNotFound({ lang: urlLang, path: `/product/${param}` })
}

export async function generateMetadata({ params }) {
  const { slug } = await params
  // '/product/null' (a link once built from a product with no slug, 2026-12-03): a plain 404 at once, with no read
  // of core and no report
  // '/product/null' can never be a product: GONE (410, item 14 (b) - goneMark.js), still with no read of core
  if (noSlug(slug)) {
    markGone(`/product/${slug}`)
    notFound()
  }
  const resolved = await resolveProduct(slug)
  // notFound() HERE (in generateMetadata, before the page streams) is what sets a
  // real 404 status. The route has a loading.jsx boundary, so once the page body
  // starts streaming the status is locked at 200 — calling notFound() only in the
  // page renders the 404 UI but keeps the 200. Metadata runs first, so this 404s.
  // In the URL's language (S-AR stage 1): /ar/product/… gets the Arabic title, description and
  // JSON-LD, self-canonical, with hreflang to the English page.
  const { urlLang } = await requestLang()
  if (!resolved) await notFoundOrBrand(slug, urlLang)
  if (resolved.group?.page) return (await groupSeo(resolved.group, urlLang)).metadata
  const { metadata } = seoOf(resolved, urlLang)
  // products of a group that differ only by size are near copies: core names the one address Google keeps (2 Jan 2027)
  const kept = memberOf(resolved.group, resolved.v2Product?.id)?.canonical
  if (!kept) return metadata
  const at = (l) => `${SEO_DOMAIN}${localePath(`/product/${kept}`, l)}`
  return { ...metadata, alternates: { canonical: at(urlLang), languages: { en: at('en'), ar: at('ar'), 'x-default': at('en') } } }
}

export default async function ProductPage({ params }) {
  const { slug } = await params
  // '/product/null' can never be a product: GONE (410, item 14 (b) - goneMark.js), still with no read of core
  if (noSlug(slug)) {
    markGone(`/product/${slug}`)
    notFound()
  }
  const resolved = await resolveProduct(slug)
  const { urlLang } = await requestLang()
  if (!resolved) await notFoundOrBrand(slug, urlLang)

  const { payload, group } = resolved
  // the dashboard's delivery fees, for the offer's shipping details — never the page's failure
  const fees = await getServerShippingFees().catch(() => null)
  // pick up in store (click & collect, 2026-11-14): held 30 s, never the page's failure
  const pickup = await getServerV2Pickup().then((body) => body || null, () => null)
  if (group?.page) {
    const seo = await groupSeo(group, urlLang, fees)
    return (
      <>
        <meta property="og:type" content="product" />
        {seo.productLd ? <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: safeJsonLd(seo.productLd) }} /> : null}
        <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: safeJsonLd(seo.breadcrumbLd) }} />
        <GroupProduct group={group} pickup={pickup} />
      </>
    )
  }
  const { canonicalPath, productLd: ownLd, breadcrumbLd, exposure } = seoOf(resolved, urlLang, fees)
  const productLd = ownLd && group ? { ...ownLd, ...inGroupLd({ group, id: resolved.v2Product.id, lang: urlLang, url: `${SEO_DOMAIN}${localePath(`/product/${group.slug}`, urlLang)}` }) } : ownLd

  // Canonical redirect (replaces ProductDetail's client-side <Navigate>): any
  // non-canonical URL — numeric id, legacy raw title — 308s to /product/{slug},
  // keeping the /ar prefix on an Arabic URL.
  if (canonicalPath && canonicalPath !== `/product/${slug}`) {
    permanentRedirect(localePath(canonicalPath, urlLang))
  }

  // The (main) layout already hydrates the (light) catalog for every page, so this
  // page does NOT re-dehydrate it (that duplicated a ~9 MB copy — C-1). ProductDetailClient
  // resolves the slug from the layout-hydrated catalog, then fetches the FULL record by
  // id for specs/gallery. JSON-LD/metadata above use the server-side full catalog, so
  // SEO is unaffected.
  return (
    <>
      {/* og:type as a PROPERTY (2026-11-14): Next's typed openGraph refuses 'product' and its `other` key writes
          name="og:type", which Facebook and link previews do not read. React hoists this tag into <head>. */}
      <meta property="og:type" content="product" />
      {/* Product + BreadcrumbList structured data — in the initial HTML so
          scrapers see it without executing JS (the core SEO deliverable). */}
      {/* none for a product kept from search engines (2026-11-14, core's SearchExposure) */}
      {productLd ? (
        <script
          type="application/ld+json"
          dangerouslySetInnerHTML={{ __html: safeJsonLd(productLd) }}
        />
      ) : null}
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: safeJsonLd(breadcrumbLd) }}
      />
      {/* No catalogue here since C-1 stage 4: the page carries its ONE product (core's card). */}
      <ProductDetailClient
        param={slug}
        isOffer={false}
        productPayload={payload}
        v2Specs={resolved.specs ?? null}
        v2Product={resolved.v2Product ?? null}
        searchClass={exposure}
        pickup={pickup}
        group={group}
      />
      {/* the reviews and the form to write one are the Reviews tab of ProductDetailClient since 2026-11-18 (the list in
          the server HTML there; nothing below the related products any more) */}
    </>
  )
}
