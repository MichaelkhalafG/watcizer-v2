import { toSlug } from './slugs'

// Build a readable, language-stable product URL from the ENGLISH title.
//
// The transform exposes `product.name` = English product_title (ASCII) and
// `product.product_title` = localized title (may be Arabic). We slug the English
// title so URLs are stable across languages and never collapse to empty on
// Arabic input. Falls back to the id when no usable English name exists.
export const productUrl = (product) => {
  if (!product) return '/listing'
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
