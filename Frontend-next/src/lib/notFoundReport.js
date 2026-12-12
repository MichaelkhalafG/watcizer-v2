import { headers } from 'next/headers'
import { notFound, permanentRedirect } from 'next/navigation'
import serverHttp, { HAS_SERVER_KEY } from './serverFetch'
import { STOREFRONT_CODE } from './env'
import { askedKey, lastAsked } from './askedStash'
import { getServerV2Redirect } from './serverV2'
import { markGone } from './goneMark'
import { localePath } from '../utils/localePath'

// THE 404 MONITOR (SEO Phase 1, 2026-11-14). A TWIN. Every place that DECIDES a 404 calls reportedNotFound() instead of
// notFound(): the product, article, offer and facet pages, and the catch-all routes for addresses no page answers.
// NOT app/[lang]/not-found.jsx: Next runs that component on every page (measured on a production build: /faq, / and
// /listing all reported), so it cannot tell a missing page from a found one. The
// address the visitor asked for (middleware.js's x-wz-path, with its /ar), the page that linked there and the user
// agent go to core (POST /api/v2/{shop}/not-found), which lists them on the dashboard's "Pages not found" screen.
//
// Only the shop's SERVER can report: core refuses a report without the storefront server key, so nothing is sent
// when this server has none (local dev) — the page renders the same either way. Never awaited by the page and never
// throws: a slow or failed report must not hold up or break a 404.

/** The report for a request, or null when there is nothing to report (no path, or not a path). */
export function notFoundReport(headerList) {
  const path = headerList?.get?.('x-wz-path') || ''
  if (!path.startsWith('/') || path.length > 2000) return null
  const referer = headerList.get('referer') || ''
  return {
    path,
    referer: referer.length > 0 && referer.length <= 2000 ? referer : null,
    user_agent: (headerList.get('user-agent') || '').slice(0, 512),
  }
}

// One request can render the 404 page twice (measured in dev: one ask, two reports), so the same address and user
// agent are reported once per few seconds per server process. Bounded: the memory is dropped past 500 entries.
const SEEN = new Map()
const SEEN_MS = 5000

export function firstReport(body, now = Date.now()) {
  const id = `${body.path} ${body.user_agent}`
  const at = SEEN.get(id)
  if (at !== undefined && now - at < SEEN_MS) return false
  if (SEEN.size > 500) SEEN.clear()
  SEEN.set(id, now)
  return true
}

export function reportNotFound(headerList) {
  const body = notFoundReport(headerList)
  if (!body || !HAS_SERVER_KEY || !firstReport(body)) return
  serverHttp.post(`/v2/${STOREFRONT_CODE}/not-found`, body, { timeout: 2000 }).catch(() => {})
}

/**
 * notFound(), reported first (a report never stands in the way of the 404).
 *
 * `cached` ({ lang, path }: the page's language and its path without /ar) on a CACHED route (2026-11-28, M3: the
 * product page): its render may not read the request at all - a header read there is a 500 - so the report is built
 * from what middleware.js handed over for that address (askedStash.js) instead of from the headers. Every other route
 * is rendered for the request and reads them as before.
 */
export async function reportedNotFound(cached = null) {
  let report = null
  let address = ''
  try {
    if (cached) {
      address = cached.lang === 'ar' ? localePath(cached.path, 'ar') : cached.path
      const asked = lastAsked(askedKey(cached.lang, cached.path))
      if (asked) report = new Headers({ 'x-wz-path': asked.path, referer: asked.referer || '', 'user-agent': asked.user_agent || '' })
    } else {
      report = await headers()
      address = report.get('x-wz-path') || ''
    }
  } catch {
    // outside a request (a build): nothing to report, nothing to ask
  }
  // THE REDIRECT MAP BEFORE ANY 404 (item 14 (a), Michael 11 Dec 2026): an address the map knows - an old WordPress page
  // asked without its trailing slash, an old article at the root, a changed slug - gets its one permanent redirect
  // instead of the 404, in the language it was asked in; an address core says nothing will ever answer is marked GONE
  // (410, goneMark.js). Asked only here, on the way to a 404: an ordinary page view never pays for it. A failed ask
  // keeps the 404, as before (the product page asked first and turns a failure into a 500 itself).
  const moved = await askTheMap(address)
  if (moved?.to) permanentRedirect(localePath(moved.to, isArabic(address) ? 'ar' : 'en'))
  if (moved?.gone) markGone(address)
  if (report) {
    try {
      reportNotFound(report)
    } catch {
      // a report never stands in the way of the 404
    }
  }
  notFound()
}

const isArabic = (address) => address === '/ar' || address.startsWith('/ar/') || address.startsWith('/ar?')

/** the map's answer for the address as asked (with or without /ar), or null - never throws */
export async function askTheMap(address, ask = getServerV2Redirect) {
  if (typeof address !== 'string' || !address.startsWith('/') || address.startsWith('//')) return null
  let path = address.split(/[?#]/)[0]
  path = path === '/ar' ? '/' : path.startsWith('/ar/') ? path.slice(3) : path
  try {
    path = decodeURIComponent(path)
  } catch {
    // a malformed %-escape: the raw path
  }
  try {
    return await ask(path)
  } catch {
    return null
  }
}
