import { NextResponse } from 'next/server'
import { PUBLIC_API_KEY, STOREFRONT_CODE } from './src/lib/env'
import { askedKey, rememberAsked } from './src/lib/askedStash'
import { oldTabAnswer, unreadableRouterState } from './src/lib/oldTabGuard'
import { fixedRedirect } from './src/lib/fixedRedirects'
import { knownOldPicture } from './src/lib/oldPictures'

// Arabic URLs (S-AR stage 1, 2026-10-01). English keeps the bare URLs; Arabic lives under /ar/.
//
//   /ar, /ar/…   → rewritten onto the same route without the prefix, with the request marked
//                  Arabic (x-wz-lang: ar). The page renders Arabic ON THE SERVER, and its canonical
//                  and hreflang name the /ar URL (x-wz-url-lang: ar). Visiting one also makes Arabic
//                  the shopper's preference (the wz-lang cookie), so the bare links inside the page
//                  keep showing Arabic.
//   bare URLs    → unchanged: the wz-lang cookie decides what a person sees (today's behaviour),
//                  while the metadata is always the English page's — Google has no cookie, so it
//                  sees English there and Arabic under /ar.
//
// Both headers are ALWAYS overwritten here, so a client cannot send its own.
//
// DIVERGED from Frontend-next 2026-11-11 (TWINS.txt): Brand Fashion's canonical host is www (D-3, the old
// shop's), the opposite of Watchizer's, and only Brand Fashion inherits the old WordPress shop's URLs (D-17).

// ── The canonical host (D-3, 2026-11-11) ─────────────────────────────────────────────────────────────────────
// SITE_CANONICAL_HOST (server env, set for the switch build: www.brandfashionegy.com) — the bare domain and any
// other spelling of it redirect there, path and query kept. Unset (the temporary domain, which has no www):
// the inherited rule — www → the apex.
const CANONICAL_HOST = (process.env.SITE_CANONICAL_HOST || '').toLowerCase()

// ── The old WordPress shop's URLs (D-17, 2026-11-11) ─────────────────────────────────────────────────────────
// Brand Fashion answers on the host the WordPress shop used, so every link and every Google result that pointed at
// it arrives here. Core holds the map (`storefront_redirects`, built by `bf:legacy-redirects`); this branch asks it
// ONLY for paths that look old, so an ordinary page view never pays for the lookup:
//   • a trailing slash — every WordPress URL has one and this app never links with one (next.config.js hands
//     those to us with skipTrailingSlashRedirect instead of Next's own 308);
//   • the old bases (/product-category/, /brand-category/, /gender-category/, /collection/, /product-tag/),
//     the old post categories /category/blog and /category/uncategorized (they collide with /category/[slug]),
//     /wp-content/uploads/… (old image URLs) and the old Arabic switch ?lang=ar.
// A hit is ONE 301 to the new URL (its /ar twin for ?lang=ar). No row: a trailing slash is dropped (301 — what Next
// would have done), anything else is served as it is. WordPress internals answer 410 Gone here, without asking core;
// an old picture under /wp-content/uploads/ that the map does not know answers 410 too (2026-12-04).
const LEGACY_BASES = /^\/(product-category|brand-category|gender-category|collection|product-tag)(\/|$)/
const LEGACY_POST_CATEGORY = /^\/category\/(blog|uncategorized)\/?$/
// A bare old base — WordPress's index of every category, brand, collection or tag (2026-11-14: an imported article links
// /product-category, which the map has no row for, and answered 404): the whole catalogue.
const LEGACY_BASE_INDEX = /^\/(product-category|brand-category|gender-category|collection|product-tag)\/?$/
const WP_GONE = /^\/(wp-admin|wp-includes|wp-json|wp-login\.php|xmlrpc\.php|wp-cron\.php|wp-signup\.php|wp-trackback\.php|feed|comments\/feed)(\/|$)|^\/wp-content\/(?!uploads\/)/
// THE OLD SHOP'S QUERY PARAMETERS AND PRODUCT FEEDS (2026-11-17, Michael). WooCommerce and its wishlist plugin put
// their actions in the query (?add-to-wishlist=123, ?add-to-cart=123, ?orderby=price, ?paged=2, …), and every such
// address of a product, a category or a brand was crawled. None of these names is a parameter of this app. They are
// dropped and the address goes on as if it had been asked for without them: the old-path map first (a product's old
// page → its new one), else the same path, clean — ONE 301. WordPress's comment feed of a product, /product/<slug>/feed,
// is the product: the map is asked for /product/<slug>.
const WOO_PARAM = /^(add-to-wishlist|remove_from_wishlist|wishlist_id|wishlist-action|add-to-cart|added-to-cart|remove_item|removed_item|undo_item|_wpnonce|wc-ajax|wc-api|variation_id|product_id|orderby|paged|min_price|max_price|rating_filter|post_type|yith_wcwl_[a-z_]*|attribute_[a-z0-9_-]*|filter_[a-z0-9_-]*|query_type_[a-z0-9_-]*)$/i
const PRODUCT_FEED = /^(\/product\/[^/]+)\/feed\/?$/
// AN OLD CATEGORY OR BRAND PAGE'S FEED OR NEXT PAGE (item 14 (c), Michael 11 Dec 2026; 159 such 404s on the 4 Dec copy):
// /product-category/women/feed, /brand-category/hugo-boss/page/2. WordPress's RSS of the page and its page N: the page
// itself - the map is asked for the base, ONE 301 to its new page; a base the map has no row for goes to the whole
// catalogue as the bare base does, but only on core's own "no row" (a slow core is not knowing: the 404 as before).
const LEGACY_SUFFIX = /\/(?:feed|page\/\d{1,4})\/?$/
// STRAY QUOTES (2026-11-24, Search Console: /product/tommy-hilfiger-mens-dark-green-dial-rubber-belt-1792121/"" was asked
// 33 times). No page of this shop and no text in core writes such a link (searched: our code and every text column of the
// catalogue); it is an outside page or an old crawl of the WordPress shop's markup. Whatever follows the last real path
// segment - a slash and quotes, straight or curly, raw or percent-encoded - is dropped and the address goes on as the
// clean one: the old-path map first, else the clean path - ONE 301.
const STRAY_QUOTES = /(?:\/|%2F)?(?:"|'|%22|%27|%E2%80%9C|%E2%80%9D|%E2%80%98|%E2%80%99|“|”|‘|’)+\/?$/i
const ORIGIN = (process.env.LARAVEL_ORIGIN || '').replace(/\/$/, '')
const SERVER_KEY = process.env.STOREFRONT_SERVER_KEY || ''

function gone() {
  return new NextResponse('Gone', { status: 410, headers: { 'Content-Type': 'text/plain; charset=utf-8', 'X-Robots-Tag': 'noindex' } })
}

// core's answer for one old path, or null (no row, core slow or down — the page is then served as it is)
// `seen.status` (when given) is core's own answer: 404 is a definite "no row", anything else is not knowing
async function lookup(path, seen = {}) {
  if (!ORIGIN) return null
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), 1500)
  try {
    const headers = { Accept: 'application/json', 'Api-Code': PUBLIC_API_KEY }
    if (SERVER_KEY) headers['X-Storefront-Server-Key'] = SERVER_KEY
    const r = await fetch(`${ORIGIN}/api/v2/${STOREFRONT_CODE}/redirect?path=${encodeURIComponent(path)}`, {
      headers,
      signal: controller.signal,
      cache: 'no-store',
    })
    seen.status = r.status
    if (r.status !== 200) return null
    const body = await r.json()
    return typeof body?.data?.to === 'string' && body.data.to !== '' ? body.data.to : null
  } catch {
    return null
  } finally {
    clearTimeout(timer)
  }
}

// A 301 that says what it is (2026-11-28): Next's redirect answers carry no Content-Type and the bare target as the
// body, so Search Console filed a third of Brand Fashion's crawl under "other file type". The same status and Location,
// plus text/html and a one-link body. `status` 308 for the fixed rules that were `permanent: true` (src/lib/fixedRedirects.js).
const escapeHtml = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
function moved(url, status = 301) {
  const href = String(url)
  return new NextResponse(`<!doctype html><meta charset="utf-8"><title>Moved</title><a href="${escapeHtml(href)}">${escapeHtml(href)}</a>`, {
    status,
    headers: { Location: href, 'Content-Type': 'text/html; charset=utf-8' },
  })
}

// A redirect target: an absolute URL (an image on the API host) as it is; a path on this host, in Arabic when the
// old URL asked for Arabic.
function target(request, to, arabic) {
  if (/^https?:\/\//i.test(to)) return to
  const parsed = new URL(to, 'http://local')
  return onThisHost(request, arabic ? (parsed.pathname === '/' ? '/ar' : `/ar${parsed.pathname}`) : parsed.pathname, parsed.search)
}

// A plain URL on the request's own host — not nextUrl.clone(), which remembers the request's trailing slash and
// puts it back when the URL is written out (measured: /category/watches came back as /category/watches/).
function onThisHost(request, pathname, search) {
  const url = new URL(request.nextUrl.origin)
  url.pathname = pathname
  url.search = search
  return url
}

// THE LANGUAGE IS IN THE ROUTE (2026-11-28, Michael's M3: page caching). Every page lives under app/[lang]/: an /ar/...
// address IS its route, and a bare address is rewritten onto /en/... (the shopper's address does not change). A page
// used to learn its language from the x-wz-lang header below, which made every page dynamic; the headers stay for the
// few readers left (the blog feed). The wz-lang cookie is no longer set here: a cached page's response must never carry
// one, so the Arabic page writes it itself (app/providers.jsx).
//
// Every page answer keeps the Cache-Control it always had (Next's for a dynamic page): a cached page is held by the
// shop's own server (cache-handler.js) for at most five minutes, and never by a browser or the CDN in front of it.
const PAGE_CACHE_CONTROL = 'private, no-cache, no-store, max-age=0, must-revalidate'

// The 404 monitor of the CACHED product page (src/lib/askedStash.js): who asked for it, for its render to report.
function handOver(request, lang, bare, pathname) {
  if (!bare.startsWith('/product/')) return
  rememberAsked(askedKey(lang, bare), {
    path: pathname,
    referer: request.headers.get('referer') || '',
    user_agent: (request.headers.get('user-agent') || '').slice(0, 512),
  })
}

function page(request, headers, lang, pathname) {
  const bare = lang === 'ar' ? pathname.slice(3) || '/' : pathname
  handOver(request, lang, bare, pathname)
  let response
  if (lang === 'ar') {
    response = NextResponse.next({ request: { headers } })
  } else {
    const url = request.nextUrl.clone()
    url.pathname = pathname === '/' ? '/en' : `/en${pathname}`
    response = NextResponse.rewrite(url, { request: { headers } })
  }
  response.headers.set('Cache-Control', PAGE_CACHE_CONTROL)
  return response
}

// NO PRODUCT IS CALLED "null" (29 Dec 2026, Michael's B1). Links printed it until 3 Dec (src/utils/productUrl.js holds the
// rule now) and search engines still ask: a plain 404 here, no page, no question to core, no line in the 404 monitor.
const NULL_PRODUCT = /^(?:\/ar)?\/product\/(?:null|undefined)\/?$/i
const notFoundPlain = () => new NextResponse('Not Found', { status: 404, headers: { 'Content-Type': 'text/plain; charset=utf-8', 'X-Robots-Tag': 'noindex' } })

// The old shop's wishlist pages (/wishlist/WOOSW, ...), and an old address under /ar, which the old shop never had (B3).
const OLD_GONE = /^(?:\/ar)?\/wishlist\/.+|^\/ar\/wp-content(?:\/|$)/i

export async function middleware(request) {
  const { pathname, searchParams } = request.nextUrl
  if (NULL_PRODUCT.test(pathname)) return notFoundPlain()
  if (OLD_GONE.test(pathname)) return gone()
  if (pathname.startsWith('/wp-content/uploads/') && !knownOldPicture(pathname)) return gone()
  const host = (request.headers.get('host') || '').toLowerCase()

  // THE FIXED REDIRECTS FIRST (next.config.js's until 2026-11-28, M4): Next answered them before this middleware ran,
  // so they still come before the canonical host and everything else - now with a Content-Type.
  // (Next takes only an absolute Location from a middleware, and writes one on the request's own host back as the path
  // and query, as its config redirect did; core's targets stay absolute.)
  const fixed = fixedRedirect(request.nextUrl.pathname, request.nextUrl.search, ORIGIN)
  if (fixed) return moved(new URL(fixed.location, request.nextUrl.origin), fixed.status)

  if (CANONICAL_HOST) {
    const bare = CANONICAL_HOST.replace(/^www\./, '')
    if (host !== CANONICAL_HOST && (host === bare || host === `www.${bare}`)) {
      const url = request.nextUrl.clone()
      url.host = CANONICAL_HOST
      url.protocol = 'https:'
      url.port = ''
      return moved(url)
    }
  } else if (host.startsWith('www.')) {
    // www → the apex, permanently (the temporary domain; inherited from Watchizer's rule of 2026-10-22).
    const url = request.nextUrl.clone()
    url.host = host.slice(4)
    url.protocol = 'https:'
    url.port = ''
    return moved(url)
  }

  if (WP_GONE.test(pathname) || (pathname === '/' && searchParams.has('p'))) return gone()

  const lang = searchParams.get('lang')
  const woo = [...searchParams.keys()].some((k) => WOO_PARAM.test(k))
  const feed = PRODUCT_FEED.exec(pathname)
  if (woo || feed) {
    const params = new URLSearchParams(searchParams)
    for (const k of [...params.keys()]) if (WOO_PARAM.test(k) || k === 'lang') params.delete(k)
    const query = params.toString()
    const old = feed ? feed[1] : pathname
    const to = await lookup(old)
    if (to) return moved(target(request, to, lang === 'ar'))
    if (LEGACY_BASE_INDEX.test(old)) return moved(onThisHost(request, lang === 'ar' ? '/ar/listing' : '/listing', ''))
    const bare = old.replace(/\/+$/, '') || '/'
    const path = lang === 'ar' && !bare.startsWith('/ar') ? (bare === '/' ? '/ar' : `/ar${bare}`) : bare
    return moved(onThisHost(request, path, query ? `?${query}` : ''))
  }
  const quoted = pathname.length > 1 && STRAY_QUOTES.test(pathname)
  if (quoted) {
    const clean = pathname.replace(STRAY_QUOTES, '').replace(/\/+$/, '') || '/'
    const to = (await lookup(clean)) || (await lookup(`${clean}/`))
    if (to) return moved(target(request, to, lang === 'ar'))
    return moved(onThisHost(request, clean, request.nextUrl.search))
  }
  const paged = LEGACY_BASES.test(pathname) ? LEGACY_SUFFIX.exec(pathname) : null
  if (paged) {
    const base = pathname.slice(0, paged.index)
    const seen = {}
    const to = LEGACY_BASE_INDEX.test(base) ? null : await lookup(base, seen)
    if (to) return moved(target(request, to, lang === 'ar'))
    if (LEGACY_BASE_INDEX.test(base) || seen.status === 404) return moved(onThisHost(request, lang === 'ar' ? '/ar/listing' : '/listing', ''))
  }
  const slash = pathname.length > 1 && pathname.endsWith('/')
  if (slash || lang || LEGACY_BASES.test(pathname) || LEGACY_POST_CATEGORY.test(pathname) || pathname.startsWith('/wp-content/uploads/')) {
    const seen = {}
    const to = await lookup(pathname, seen)
    if (to) return moved(target(request, to, lang === 'ar'))
    if (LEGACY_BASE_INDEX.test(pathname)) return moved(onThisHost(request, lang === 'ar' ? '/ar/listing' : '/listing', ''))
    // an old WordPress picture the map has no new address for is GONE (2026-12-04): 410, not this app's 404 page.
    // Only on core's own "no row" (404): a slow or failing core is not knowing, and a 410 is for good.
    if (pathname.startsWith('/wp-content/uploads/') && seen.status === 404) return gone()
    if (slash || lang) {
      const params = new URLSearchParams(searchParams)
      params.delete('lang')
      const query = params.toString()
      const bare = pathname.replace(/\/+$/, '') || '/'
      const path = lang === 'ar' && !pathname.startsWith('/ar') ? (bare === '/' ? '/ar' : `/ar${bare}`) : bare
      return moved(onThisHost(request, path, query ? `?${query}` : ''))
    }
  }

  // THE OLD-TAB GUARD (Michael's 5, 2026-12-06): an RSC request whose router state this build cannot read (a tab opened
  // before a Next upgrade) gets a plain 200 its client turns into a full page load - never a 500 (src/lib/oldTabGuard.js)
  if (unreadableRouterState(request.headers)) return oldTabAnswer()

  const headers = new Headers(request.headers)
  // THE 404 MONITOR (SEO Phase 1, 2026-11-14): the address as it was asked for (with its /ar), for app/[lang]/not-found.jsx to
  // report to core. Always overwritten here, like the language headers, so a client cannot send its own.
  headers.set('x-wz-path', pathname)
  const arabic = pathname === '/ar' || pathname.startsWith('/ar/')

  if (arabic) {
    headers.set('x-wz-lang', 'ar')
    headers.set('x-wz-url-lang', 'ar')
    return page(request, headers, 'ar', pathname)
  }

  // THE ADDRESS DECIDES THE LANGUAGE (Michael, 2026-11-14): a bare URL is English — body, title, canonical, hreflang and
  // structured data alike — whatever cookie the visitor holds. It used to show the Arabic body under the English title to
  // anyone holding wz-lang=ar. The cookie (the language the visitor chose last) now does ONE thing: a visitor who chose
  // Arabic and opens the bare HOME page is sent to /ar — a 302, never cached, and never for a crawler (it carries no cookie).
  if (pathname === '/' && request.cookies.get('wz-lang')?.value === 'ar') {
    const url = onThisHost(request, '/ar', request.nextUrl.search)
    const response = NextResponse.redirect(url, 302)
    response.headers.set('Cache-Control', 'private, no-store')
    response.headers.set('Vary', 'Cookie')
    return response
  }
  headers.set('x-wz-lang', 'en')
  headers.set('x-wz-url-lang', 'en')
  return page(request, headers, 'en', pathname)
}

export const config = {
  // In the server's own Node process (Next 15.5's Node middleware), so the hand-over above reaches the page's render.
  runtime: 'nodejs',
  // Pages only: not Next's own assets or files with an extension (robots.txt, sitemap.xml, images, the manifest) —
  // EXCEPT the old shop's files, which must reach the branch above (its upload URLs and the WordPress scripts that
  // answer 410), and /api and /Uploads_Images in any case, which the fixed redirects send to core (since 2026-11-28).
  matcher: [
    '/((?!_next/|api/|Uploads_Images/|.*\\.[a-zA-Z0-9]+$).*)',
    '/:family([Aa][Pp][Ii]|[Uu][Pp][Ll][Oo][Aa][Dd][Ss]_[Ii][Mm][Aa][Gg][Ee][Ss])',
    '/:family([Aa][Pp][Ii]|[Uu][Pp][Ll][Oo][Aa][Dd][Ss]_[Ii][Mm][Aa][Gg][Ee][Ss])/:path*',
    '/wp-content/:path*',
    '/ar/wp-content/:path*',
    '/wishlist/:path*',
    '/ar/wishlist/:path*',
    '/wp-login.php',
    '/xmlrpc.php',
    '/wp-cron.php',
    '/wp-signup.php',
    '/wp-trackback.php',
  ],
}
