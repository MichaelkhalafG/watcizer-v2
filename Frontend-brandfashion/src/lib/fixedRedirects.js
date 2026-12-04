// THE FIXED REDIRECTS (Brand Fashion only, not a twin). Until 2026-11-28 these were next.config.js's redirects(): Next
// answered them BEFORE the middleware ran and gave the answer no Content-Type, so Search Console filed the shop's 301s
// and 308s under "other file type". Michael (28 Nov, M4): every redirect carries a Content-Type, and every one answers
// exactly as before. middleware.js runs these FIRST (before the canonical host, as Next did) and answers through its
// moved(). What "as before" means was measured on the 28 Nov build, before and after (checkpoints/2026-11-28_day,
// m4-before.json / m4-after.json, 402 addresses each):
//   - matched against the ENCODED path, without regard to case, with one optional trailing slash;
//   - the same status: 308 where the rule was `permanent: true`, 301 where Michael asked for 301;
//   - the same Location: the target relative to this host (core's targets absolute), and the request's query merged in
//     the way Next merged it - the request's keys first, in their order, a key the target names taking the target's
//     value, new keys of the target after them; "+" read as a space, every value re-encoded like encodeURIComponent.
// Every rule whose target is a path here has its /ar twin (S-AR stage 1 puts Arabic under /ar, and the middleware
// rewrites /ar/... AFTER this step).

const PERMANENT = 308

// [source, destination, status] - written as Next held them: a source with a space is written encoded (%20); the
// trailing "." of /grade/New%20Products. is part of the URL Google holds.
const RULES = [
  // `/offers` is a PAGE on Brand Fashion (round 5, 2026-10-18), so the copied app's /offers redirect is not here
  ['/listingsearch', '/listing', PERMANENT],
  ['/edit-profile', '/account?tab=profile', PERMANENT],
  ['/order-list', '/account?tab=orders', PERMANENT],
  ['/wish-list', '/account', PERMANENT], // the wishlist is gone (batch 1)
  ['/Search', '/listing', PERMANENT],
  // addresses that were asked for and had no page (2026-12-04, Search Console and Bing): the blog's index is /blogs
  // (/blog/<article> and /blog/feed are untouched: the rule is the bare path), and two pages typed by their short names
  ['/blog', '/blogs', PERMANENT],
  ['/about', '/about-us', PERMANENT],
  ['/contact', '/contact-us', PERMANENT],
  // the WordPress shop's address of a product this shop sells under another one (52 asks in November)
  ['/product/tommy-hilfiger-watch-for-men-1791479', '/product/tommy-hilfigermens-analog-wrist-watch-45-mm-black-1791479', PERMANENT],
  // the 404 map (2026-10-09, Search Console export): old URLs whose page exists under another name, or whose product is gone
  ['/grade/New%20Products.', '/grade/new-arrival', PERMANENT],
  ['/product/rolex-datejust-36-two-tone-white-dial-watch-for-women', '/product/rolex-datejust-36mm-white-dial-two-tone-watch-for-women', PERMANENT], // product 594, renamed
  // three Rolex products that were real but are gone, under CLEAN slugs: to the brand (developer 2026-10-09)
  ['/product/rolex-yacht-master-ii-44-white-dial-watch-for-men', '/brand/rolex', PERMANENT],
  ['/product/rolex-cosmograph-daytona-40-gold-white-dial-watch-for-men', '/brand/rolex', PERMANENT],
  ['/product/rolex-sky-dweller-42-black-dial-watch-for-men', '/brand/rolex', PERMANENT],
  // Bing's Site Scan (2026-11-27/28): three subtype addresses our own page texts linked, which answered 404 here.
  // Exactly these three and their /ar twins; every live subtype page (/subtypes/diver above all) is untouched
  // (tests/subtypesUntouched.test.mjs). 301: Michael asked for 301.
  ['/subtypes/audio', '/subtypes/earphones-headphones', 301],
  ['/subtypes/watches', '/category/watches', 301],
  ['/subtypes/electronics', '/category/electronics', 301],
]

/** every rule, with its /ar twin right after it: [{ source, destination, status }] */
export const FIXED_REDIRECTS = RULES.flatMap(([source, destination, status]) => [
  { source, destination, status },
  { source: `/ar${source}`, destination: `/ar${destination}`, status },
])

// /api/* and /Uploads_Images/* on the storefront's own host go to core, permanently (2026-10-01: the proxy that served
// them answered with EMPTY 200s). The path after the family is kept as it was asked for, encoded; no /ar twin.
export const CORE_FAMILIES = ['api', 'Uploads_Images']

const lower = (s) => s.toLowerCase()
const BY_SOURCE = new Map(FIXED_REDIRECTS.map((r) => [lower(r.source), r]))

// the query as Next read it (node's querystring: "+" is a space, a key without "=" has the value "")
function readQuery(search) {
  const out = new Map()
  for (const part of String(search || '').replace(/^\?/, '').split('&')) {
    if (part === '') continue
    const at = part.indexOf('=')
    const k = decode(at < 0 ? part : part.slice(0, at))
    const v = at < 0 ? '' : decode(part.slice(at + 1))
    if (!out.has(k)) out.set(k, [])
    out.get(k).push(v)
  }
  return out
}

function decode(s) {
  const plus = s.replace(/\+/g, ' ')
  try {
    return decodeURIComponent(plus)
  } catch {
    return plus
  }
}

function writeQuery(map) {
  const parts = []
  for (const [k, values] of map) for (const v of values) parts.push(`${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
  return parts.length ? `?${parts.join('&')}` : ''
}

/** the target with the request's query merged in, as Next merged it */
export function withQuery(destination, search) {
  const q = destination.indexOf('?')
  const path = q < 0 ? destination : destination.slice(0, q)
  const merged = readQuery(search)
  if (q >= 0) for (const [k, values] of readQuery(destination.slice(q))) merged.set(k, values)
  return `${path}${writeQuery(merged)}`
}

/**
 * The fixed redirect this request asks for, or null: { status, location }. `pathname` is the ENCODED path, `search`
 * the raw query ("?a=1" or ""), `origin` core's origin (LARAVEL_ORIGIN; empty = no core rule).
 */
export function fixedRedirect(pathname, search, origin) {
  const path = pathname.length > 1 ? pathname.replace(/\/$/, '') : pathname
  const rule = BY_SOURCE.get(lower(path))
  if (rule) return { status: rule.status, location: withQuery(rule.destination, search) }
  if (origin) {
    for (const family of CORE_FAMILIES) {
      const m = new RegExp(`^/${family}(?:/(.+?))?/?$`, 'i').exec(pathname)
      if (m) return { status: PERMANENT, location: withQuery(`${origin}/${family}${m[1] ? `/${m[1]}` : ''}`, search) }
    }
  }
  return null
}
