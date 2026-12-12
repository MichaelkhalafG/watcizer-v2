import { toSlug } from './slugs'

// A product's address: the slug core STORED for this shop (2026-12-06, the Tissot ads) - compat rows carry it as
// `storefront_slug`, v2 cards and pages as `slug`. A title edit must never move a link: on 5 Dec two titles gained a
// model code, an ad was built from the new title, and that address had never existed. The English title's slug is
// only the fallback for a row that carries no slug (an old cart line); the product page redirects such an address
// to the stored one. Falls back to the id when no usable English name exists either.
export const productUrl = (product) => {
  if (!product) return '/listing'
  const stored = [product.storefront_slug, product.slug].find((s) => !noSlug(s))
  if (stored) return productPath(stored)
  const englishName = product.name || product.product_title || ''
  const slug = toSlug(englishName)
  return slug ? `/product/${slug}` : productPath(product.id)
}

// Readable, language-stable offer URL. Offers carry a flat English name
// (`offer_name_en`) rather than a translations[] array, so we slug that; the id
// is the fallback when no usable English name exists.
export const offerUrl = (offer) => {
  if (!offer) return '/offers'
  const englishName = offer.offer_name_en || offer.name_en || offer.name || ''
  const slug = toSlug(englishName)
  return slug ? `/offer/${slug}` : `/offer/${offer.id ?? ''}`
}

export default productUrl

// A product's address from its slug - or the listing when there is no slug (2026-12-03). A template like
// `/product/${x.slug}` prints '/product/null' for a product that came without one, and search engines kept asking
// for that address on both shops. Every link built from a slug goes through here (tests/productPath.test.mjs).
export const noSlug = (slug) => {
  const s = typeof slug === 'string' ? slug.trim() : typeof slug === 'number' ? String(slug) : ''
  return !s || s === 'null' || s === 'undefined'
}
export const productPath = (slug) => (noSlug(slug) ? '/listing' : `/product/${String(slug).trim()}`)
