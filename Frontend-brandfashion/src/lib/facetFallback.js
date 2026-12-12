// A FACET ADDRESS THAT WOULD 404, AND THE ONE PAGE IT MEANS (item 14 (c) and (d), Michael 11 Dec 2026). A TWIN.
// Pure functions over the shop's tables (the lists core gives the shop: only nodes that are active, in the menu and hold
// a visible product, so a node found here IS a page the shop serves). Used by facetListing.jsx and the landing routes
// ONLY on the way to a 404, before the redirect map is asked (notFoundReport.js): an ordinary page never runs them.
//
//   (d) THE SWAP: /subtypes/<a top-level category> -> /category/<it>, /category/<a sub-category> -> /subtypes/<it>.
//       Only on an EXACT slug match in the other list (never the tolerant partial match: no guess between pages).
//   (c) A LANDING ADDRESS THE SHOP DOES NOT HAVE: /brand/<b>/<gender, family or filter>[/<...>] -> /brand/<b>, when <b>
//       is one brand of the shop's (exact slug or its clean form). The caller checks the brand page holds products.
import { brandSlug, categorySlug, subTypeSlug, toSlug } from '../utils/slugs'

const decode = (s) => {
  try {
    return decodeURIComponent(s)
  } catch {
    return s
  }
}

const exact = (segment, items, slugFn) => {
  const want = toSlug(decode(String(segment || '')))
  if (!want) return null
  const hits = (items || []).filter((i) => slugFn(i) === want)
  return hits.length === 1 ? hits[0] : null
}

/** the other facet route for /subtypes/<s> or /category/<s>, when the other list has exactly one node by that slug */
export function swapPath(pathname, tables = {}) {
  const parts = String(pathname || '').split('/')
  if (parts.length !== 3 || parts[0] !== '') return null
  if (parts[1] === 'subtypes') {
    const c = exact(parts[2], tables.categoryTypes, categorySlug)
    return c ? `/category/${categorySlug(c)}` : null
  }
  if (parts[1] === 'category') {
    const s = exact(parts[2], tables.subTypes, subTypeSlug)
    return s ? `/subtypes/${subTypeSlug(s)}` : null
  }
  return null
}

/** /brand/<b> for a landing-shaped address /brand/<b>/<x>[/<y>...] whose brand is one of the shop's, else null */
export function landingParentPath(pathname, tables = {}) {
  const parts = String(pathname || '').split('/')
  if (parts.length < 4 || parts[0] !== '' || parts[1] !== 'brand') return null
  const b = exact(parts[2], tables.brands, brandSlug)
  return b ? `/brand/${brandSlug(b)}` : null
}
