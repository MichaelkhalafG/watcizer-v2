import { notFound, permanentRedirect, redirect } from 'next/navigation'
import { noSlug } from '@/src/utils/productUrl'
import { markGone } from '@/src/lib/goneMark'
import { reportedNotFound } from '@/src/lib/notFoundReport'
import { getServerV2Pickup, getServerV2Product, getServerV2Redirect, getServerV2Related, getServerShippingFees } from '@/src/lib/serverV2'
import { offerShippingDetails, offerReturnPolicy, offerWarranty } from '@/src/lib/shopSchema'
import { requestLang, localePath, SITE } from '@/src/lib/requestLang'
import { txt, money } from '@/src/lib/cardData'
import { groupLd, groupMeta, inGroupLd, memberOf } from '@/src/lib/productGroup'
import { brandLd } from '@/src/lib/productBrand'
import BfProductPage from '@/src/Components/Product/BfProductPage'
import { safeJsonLd } from '@/src/lib/safeJsonLd'
import { categoryPage } from '@/src/lib/categoryHref'
import { productName, productDescription, productMaterial, fitTitle } from '@/src/lib/productWords'
import { reviewsLd } from '@/src/lib/reviewsLd'

// B5 — Brand Fashion's product page (spec v2.9 §10.3), on v2 `products/{slug}` + `products/{slug}/related`
// (DIVERGED from Frontend-next 2026-10-17, V2-READ-HALF / B5). `[slug]` is v2's product slug — the one every
// Brand Fashion card links to. A slug core does not know is a 404 (this shop is not indexed yet; the legacy
// raw-title redirect of the copied page is not carried — recorded). Metadata comes from v2's own `meta`
// (the team's words win), the Product and BreadcrumbList JSON-LD from the same payload.
// CACHED (2026-11-28, Michael's M3): one copy per address (en and ar apart), held at most five minutes and dropped
// at once when core's stamp changes (cache-handler.js). Refreshed in the background from four minutes on.
export const revalidate = 240
// cached on its first visit: no product is rendered ahead at build time
export function generateStaticParams() {
  return []
}

async function load(params) {
  const { slug } = await params
  // '/product/null' (a link once built from a product with no slug, 2026-12-03): a plain 404 at once, with no read
  // of core and no report
  // '/product/null' can never be a product: GONE (410, item 14 (b) - goneMark.js), still with no read of core
  if (noSlug(slug)) {
    markGone(`/product/${slug}`)
    notFound()
  }
  const detail = await getServerV2Product(slug)   // null = core said no such product; a core failure throws (5xx, never a 404)
  if (!detail) {
    // core's redirect map (2026-12-06, the Tissot ads): an old slug, or a URL built from a title (the Meta feed linked
    // titles until this release), leads to the stored slug in one permanent redirect. A failure to ask throws (500):
    // a lookup failure is never a 404.
    let decoded = slug
    try {
      decoded = decodeURIComponent(slug)
    } catch {
      // malformed %-escape → the raw slug
    }
    const moved = await getServerV2Redirect(`/product/${decoded}`)
    // a product group whose page is off for now (2 Jan 2027: 302) leads to its product and is asked again next time
    if (moved?.to) (moved.status === 302 ? redirect : permanentRedirect)(localePath(moved.to, (await requestLang()).urlLang))
    return { slug, detail: null, related: null }
  }
  const related = await getServerV2Related(slug)
  return { slug, detail, related }
}

export async function generateMetadata({ params }) {
  const { slug, detail } = await load(params)
  if (!detail) return {}
  const { urlLang } = await requestLang()
  const p = detail.product
  if (detail.group?.page) return groupMetadata(detail.group, slug, urlLang)
  // THE TITLE AND DESCRIPTION FROM THE CATALOGUE (2026-11-14, SEO Phase 1 item 3; src/lib/productWords.js, a twin):
  // brand + model name + model number + gender + type, and a description per family within 155 characters. A
  // Copy/Style product (null) keeps the lines it had: v2's meta, else its own title and short description. The
  // baseline's "Rolex fashion piece | Brand Fashion" was v2's meta title.
  const price = p.price || {}
  const now = price.has_sale && price.sale_amount ? Number(price.sale_amount) : Number(price.amount)
  // …except a meta title a PERSON wrote in the dashboard (Michael 2026-11-14, D7: core's `meta.title_by_hand`)
  const built = (p.meta?.title_by_hand?.[urlLang] && txt(p.meta?.title, urlLang)) || productName(p, urlLang)
  const title = built || txt(p.meta?.title, urlLang) || txt(p.title, urlLang)
  const description =
    productDescription(p, urlLang, { price: { now, was: price.has_sale ? Number(price.amount) : null }, warrantyYears: p.warranty_years }) ||
    txt(p.meta?.description, urlLang) || txt(p.short_description, urlLang) || ''
  // products of a group that differ only by size are near copies: core names the one address Google keeps (2 Jan 2027)
  const path = `/product/${memberOf(detail.group, p.id)?.canonical || slug}`
  const images = (p.images || []).map((i) => i.src).filter(Boolean)
  return {
    // at most 70 characters with the shop's name (2026-11-28, Bing's long titles); the heading keeps the whole name
    title: fitTitle(title, urlLang === 'ar' ? 'براند فاشون' : 'Brand Fashion', 70),
    description,
    alternates: {
      canonical: `${SITE}${localePath(path, urlLang)}`,
      languages: { en: `${SITE}${path}`, ar: `${SITE}${localePath(path, 'ar')}`, 'x-default': `${SITE}${path}` },
    },
    openGraph: { title, description, url: `${SITE}${localePath(path, urlLang)}`, images: images.slice(0, 1).map((url) => ({ url })) },
    // kept from search engines (2026-11-14, core's SearchExposure — the dashboard's switch, else the rule): on sale,
    // never indexed; its links are still followed
    ...(p.search === 'hidden' ? { robots: { index: false, follow: true } } : {}),
    // this product's, never the layout's (2026-11-14)
    twitter: { card: 'summary_large_image', title, description, images: images.slice(0, 1) },
  }
}

// a product group's page: its own address, the team's words, else its name and what it covers
function groupMetadata(group, slug, lang) {
  const { title, description } = groupMeta(group, lang, (n) => money(n, lang))
  const path = `/product/${slug}`
  const url = `${SITE}${localePath(path, lang)}`
  const images = group.image?.src ? [group.image.src] : []
  return {
    title: fitTitle(title, lang === 'ar' ? 'براند فاشون' : 'Brand Fashion', 70),
    description,
    alternates: { canonical: url, languages: { en: `${SITE}${path}`, ar: `${SITE}${localePath(path, 'ar')}`, 'x-default': `${SITE}${path}` } },
    openGraph: { title, description, url, images: images.map((u) => ({ url: u })) },
    ...(group.search === 'hidden' ? { robots: { index: false, follow: true } } : {}),
    twitter: { card: 'summary_large_image', title, description, images },
  }
}

/** One product's structured data: its page prints it, and a group's page holds one for each of its products. */
function productLdOf(p, { lang, url, fees }) {
  const price = p.price || {}
  const inStock = Boolean(p.stock?.in_stock)
  // the colour names the Details block shows, in the page's language
  const colour = [...new Set((p.colors || []).map((c) => txt(c?.name, lang)).filter(Boolean))].join(' / ') || undefined
  return {
    '@context': 'https://schema.org/',
    '@type': 'Product',
    name: txt(p.title, lang),
    image: (p.images || []).map((i) => i.src).filter(Boolean),
    description: txt(p.meta?.description, lang) || txt(p.short_description, lang) || undefined,
    sku: p.model_number ? String(p.model_number).replace(/\s+/g, '') : undefined,   // Google: no whitespace in a sku
    mpn: p.model_number || undefined,                                                 // the manufacturer's model number
    color: colour,
    material: productMaterial(p, lang) || undefined,                               // what the spec table shows
    // a matched product (hidden or a restricted Rolex, 2026-11-14) names no brand in its structured data
    brand: brandLd(p),   // the maker; none for a matched product (hidden, restricted Rolex) or Generic - src/lib/productBrand.js
    offers: {
      '@type': 'Offer',
      url,
      priceCurrency: price.currency || 'EGP',
      price: String(price.has_sale && price.sale_amount ? price.sale_amount : price.amount ?? ''),
      availability: inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
      itemCondition: 'https://schema.org/NewCondition',
      // delivery and returns (2026-11-14, Search Console's two missing fields); the shipping only when the fees were read
      ...(offerShippingDetails(fees) ? { shippingDetails: offerShippingDetails(fees) } : {}),
      hasMerchantReturnPolicy: offerReturnPolicy(),
      ...(offerWarranty(p.warranty_years) ? { warranty: offerWarranty(p.warranty_years, p.warranty_provider) } : {}),   // the warranty core says it carries (2026-11-14)
    },
    // the approved verified reviews only (SEO Phase 5, 2026-11-14): nothing when there are none
    ...reviewsLd(p.reviews),
  }
}

export default async function ProductPage({ params }) {
  const { slug, detail, related } = await load(params)
  const { urlLang } = await requestLang()
  // a cached route (M3): the report from what the middleware handed over, never the request's headers
  if (!detail) await reportedNotFound({ lang: urlLang, path: `/product/${slug}` })
  // pick up in store (click & collect, 2026-11-14): held 30 s, never the page's failure
  const pickup = await getServerV2Pickup().then((body) => body || null, () => null)
  const p = detail.product
  const group = detail.group?.page ? detail.group : null
  const title = txt(group ? group.title : p.title, urlLang)
  const path = `/product/${slug}`
  const urlOf = (s) => `${SITE}${localePath(`/product/${s}`, urlLang)}`
  // the dashboard's delivery fees, for the offer's shipping details — never the page's failure (2026-11-14)
  const fees = await getServerShippingFees().catch(() => null)
  const ld = (one, at) => productLdOf(one, { lang: urlLang, url: urlOf(at), fees })
  const productLd = group
    ? groupLd({ group, lang: urlLang, url: urlOf(slug), name: title, description: groupMeta(group, urlLang, (n) => money(n, urlLang)).description, images: group.image?.src ? [group.image.src] : [], ldOf: (one) => ld(one, one.slug) })
    : p.search === 'hidden' ? null : { ...ld(p, slug), ...(detail.group ? inGroupLd({ group: detail.group, id: p.id, lang: urlLang, url: urlOf(detail.group.slug) }) : {}) }
  // Only the levels that have a page, at their address in this page's language (2026-11-14: every sub-category crumb
  // named /category/{a}/{b} — a 404 — and the Arabic page named its English addresses).
  const crumbs = (Array.isArray(p.breadcrumb) ? p.breadcrumb : []).filter((c) => categoryPage(c.path))
  const breadcrumbLd = {
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: [
      { '@type': 'ListItem', position: 1, name: urlLang === 'ar' ? 'الرئيسية' : 'Home', item: urlLang === 'ar' ? `${SITE}/ar` : SITE },
      ...crumbs.map((c, i) => ({ '@type': 'ListItem', position: i + 2, name: txt(c.name, urlLang), item: `${SITE}${localePath(categoryPage(c.path), urlLang)}` })),
      { '@type': 'ListItem', position: crumbs.length + 2, name: title, item: `${SITE}${localePath(path, urlLang)}` },
    ],
  }
  return (
    <>
      {/* og:type as a PROPERTY (2026-11-14): Next's typed openGraph refuses 'product'; React hoists this into <head> */}
      <meta property="og:type" content="product" />
      {/* none for a product kept from search engines (2026-11-14, core's SearchExposure) */}
      {productLd ? <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: safeJsonLd(productLd) }} /> : null}
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: safeJsonLd(breadcrumbLd) }} />
      <BfProductPage detail={group ? { group } : detail} related={related} pickup={pickup} />
      {/* the reviews and the form to write one are BfProductPage's Reviews tab since 2026-11-18 (in the server HTML there) */}
    </>
  )
}
