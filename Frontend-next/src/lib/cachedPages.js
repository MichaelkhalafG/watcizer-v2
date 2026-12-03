// THE PAGES THE SHOP KEEPS (2026-12-03), for the links that point at them. A TWIN.
//
// cache-handler.js keeps a rendered copy of a few pages (its PAGES: the home, a product, the Grand Prix page) for up to
// five minutes. For a page like that, Next's <Link> prefetches the WHOLE page as soon as the link scrolls into view, and
// the shop renders it on its server to answer - core reads (new MySQL connections) and a copy held in memory. A listing
// scroll made dozens of product renders that nobody opened: 2-3x the MySQL connections per page view and the shops'
// memory growth after the 28 Nov release (measured 3 Dec, checkpoints/2026-12-03_extend/mem/FINDINGS-20261203-db-connections.md).
// So a link to one of these pages prefetches on INTENT only (hover, touch, keyboard focus): LocaleLink.jsx.
//
// The same pages as cache-handler.js's PAGES, in the shopper's address (bare English, or /ar/...): tests/cachedPages.test.mjs
// holds the two lists equal, and every route that exports `revalidate` inside one of them.
export const CACHED_PAGES = [
  /^\/$/,
  /^\/product\/[^/]+$/,
  /^\/experience\/hugo-boss-grand-prix-1513477$/,
]

/** whether a link target (a string or a next/link { pathname } object) is one of the pages the shop keeps */
export function isCachedPage(href) {
  const raw = href && typeof href === 'object' ? href.pathname : href
  if (typeof raw !== 'string' || !raw.startsWith('/') || raw.startsWith('//')) return false
  let path = raw.split(/[?#]/)[0]
  if (path === '/ar') path = '/'
  else if (path.startsWith('/ar/')) path = path.slice(3)
  if (path.length > 1 && path.endsWith('/')) path = path.slice(0, -1)
  return CACHED_PAGES.some((re) => re.test(path))
}
