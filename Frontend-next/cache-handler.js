// THE SHOP'S PAGE CACHE (2026-11-28, Michael's M3). A TWIN. next.config.js names it as Next's cacheHandler, with Next's
// own in-memory layer off (cacheMaxMemorySize: 0), so this is the ONLY place a rendered page is kept.
//
// WHAT IS KEPT - and nothing else:
//   - the anonymous catalogue pages (PAGES below): the home, a product, the Grand Prix page - in
//     each language apart, because the language is part of the address (app/[lang]/: /en/... and /ar/... are two keys);
//   - the route handlers at the app's root that Next has always kept (the product feed, llms.txt, the IndexNow key, the
//     icons), each for its own revalidate, as before.
//   Never the cart, the checkout, the account, sign-in or the wheel (they are rendered for every request and are not in
//   PAGES either), never an answer that is not a 200 (a 404 is rendered every time, so the 404 monitor counts every
//   hit), never one that carries a Set-Cookie, and never a fetch (no server fetch here asks for one).
// HOW LONG: a page at most MAX_AGE_MS (five minutes) after it was rendered - never served older: the bound on a stale
//   price. From its revalidate (four minutes) Next serves it while it renders a fresh one in the background.
// HOW MUCH (2026-12-03): at most MAX_ENTRIES pages AND MAX_BYTES (150 MB) a process; every store first drops what is
//   past its age, then the oldest until both hold. Links to these pages prefetch on intent only (src/lib/cachedPages.js).
// PURGED when core's stamp changes (GET /api/v2/{shop}/cache-stamp: a flush after any dashboard write, an order, a stock
//   change, a product forgotten, a priced campaign starting or ending). Asked at most every STAMP_EVERY_MS by each server
//   process (the cluster's two instances each ask for themselves), on a page lookup, ONE request at a time; a new answer
//   drops every page. Core slow or down: the last answer stands and the five-minute bound still holds.
// Nothing here is written to disk, and nothing leaves the process but the stamp request.
// WHILE CORE FAILS (2026-12-06, Michael's 1(b)): a page past its five minutes, or one a new stamp superseded, is not thrown
//   away: it is kept as a RESERVE for STALE_IF_ERROR_MS (30 minutes), inside the same byte and count caps. With core
//   healthy the reserve is never served - the rules above hold exactly. While core FAILS (the stamp request or any core
//   read failed in the last FAILING_WINDOW_MS) the reserve is handed to Next as a stale page: the visitor gets it at
//   once and Next renders a fresh one behind; if that fails too, the stale copy keeps serving, up to 30 minutes old.
//   Core back: the next lookup drops the reserve as before.
// THE SEASON (2026-11-29): core's stamp answer also names the season that is on for the shop, and the season is part
//   of the stamp. Each answer's season is recorded in this process (recordSeason) for the server render to read
//   (src/lib/serverSeason.js), so a page rendered after a new stamp dropped the old one carries that stamp's season.

const PAGES = [
  /^\/(en|ar)$/,
  /^\/(en|ar)\/product\/[^/]+$/,
  /^\/(en|ar)\/experience\/hugo-boss-grand-prix-1513477$/,
]
const ROOT_ROUTES = /^\/(feeds\/products\.json|llms\.txt|indexnow-key\.txt|icon\.png|apple-icon\.png|favicon\.ico)$/

// WZ_CACHE_MAX_AGE_S can only SHORTEN the bound (the local proof of it runs with 20 s); unset in production
const MAX_AGE_MS = Math.min(300, Number(process.env.WZ_CACHE_MAX_AGE_S) > 0 ? Number(process.env.WZ_CACHE_MAX_AGE_S) : 300) * 1000
// WZ_CACHE_DEBUG=1: one log line per lookup and store (the local proofs read them); off in production
const debug = (...a) => {
  if (process.env.WZ_CACHE_DEBUG === '1') console.log('[wz-cache]', ...a)
}
const STAMP_EVERY_MS = 10 * 1000
// stale-if-error (Michael, 6 Dec): how old a reserve page may be served while core fails; WZ_CACHE_STALE_S only SHORTENS it
const STALE_IF_ERROR_MS = Math.min(1800, Number(process.env.WZ_CACHE_STALE_S) > 0 ? Number(process.env.WZ_CACHE_STALE_S) : 1800) * 1000
// "core is failing": the stamp request or a core read (src/lib/coreRead.js writes CORE_FAILED_GLOBAL) failed this recently
const FAILING_WINDOW_MS = 60 * 1000
const CORE_FAILED_GLOBAL = '__wzCoreFailedAt'
const STAMP_TIMEOUT_MS = 1500
const MAX_ENTRIES = 2000
// AND a byte cap (2026-12-03): a page is about 0.6 MB (its HTML and its RSC data), so 2000 of them came to ~1.2 GB a process,
// the size of production's shop processes before the account's memory limit killed them. 150 MB a process holds ~250
// pages. WZ_CACHE_MAX_MB can only LOWER it (the local proofs); unset in production.
const MAX_BYTES = Math.min(150, Number(process.env.WZ_CACHE_MAX_MB) > 0 ? Number(process.env.WZ_CACHE_MAX_MB) : 150) * 1024 * 1024

/**
 * The address a key names. Next 15.5 keys a page as /route-cache/<kind>/<build>/$<address> (e.g.
 * /route-cache/APP_PAGE/188a.../$/ar/product/x - measured on the 28 Nov build); an older or plain key is the address
 * itself ('/en/index' for a home in some paths).
 */
function pathOf(key) {
  let k = String(key || '').split('?')[0]
  const at = k.indexOf('/$/')
  if (at >= 0) k = k.slice(at + 2)
  return k.endsWith('/index') ? k.slice(0, -'/index'.length) || '/' : k
}

function isPage(key) {
  const p = pathOf(key)
  return PAGES.some((re) => re.test(p))
}

function carriesCookie(headers) {
  if (!headers || typeof headers !== 'object') return false
  return Object.keys(headers).some((h) => h.toLowerCase() === 'set-cookie')
}

/** whether an entry may be kept at all (see the top) */
function keepable(key, data) {
  if (!data || typeof data !== 'object') return false
  const kind = data.kind
  if (kind === 'APP_PAGE') return isPage(key) && (data.status === undefined || data.status === 200) && !carriesCookie(data.headers)
  if (kind === 'APP_ROUTE') return ROOT_ROUTES.test(pathOf(key)) && (data.status === undefined || data.status === 200) && !carriesCookie(data.headers)
  return false
}

// the season of the last stamp answer, for the render (src/lib/season.js names the same record; tests/season.test.mjs)
const SEASON_GLOBAL = '__wzSeason'
// A PAGE RENDERED WITHOUT KNOWING THE SEASON (2026-12-05): src/lib/serverSeason.js writes the time of a render that
// core's season never reached (a start, with core slow to give its first answer). A page stored within UNKNOWN_WINDOW_MS
// of it may be a Christmas page drawn without Christmas: it is kept for UNKNOWN_MAX_AGE_MS, not five minutes, so the
// next visitor after that gets it rendered again, with the season core has given by then.
const SEASON_UNKNOWN_GLOBAL = '__wzSeasonUnknownAt'
const UNKNOWN_WINDOW_MS = 60 * 1000
const UNKNOWN_MAX_AGE_MS = 15 * 1000
function seasonUnknownLately() {
  const at = globalThis[SEASON_UNKNOWN_GLOBAL]
  return typeof at === 'number' && state.now() - at >= 0 && state.now() - at < UNKNOWN_WINDOW_MS
}
// `stamp` rides the same record: what the season's layer was read under (src/lib/serverSeasonLayer.js holds its answer
// for exactly as long as the stamp stands)
function recordSeason(season, stamp) {
  if (typeof season === 'string') globalThis[SEASON_GLOBAL] = { season, at: state.now(), stamp: typeof stamp === 'string' ? stamp : undefined }
}

// core's stamp, asked from this process; tests replace `fetchStamp` and `now`
const state = {
  now: () => Date.now(),
  fetchStamp: defaultFetchStamp,
  stamp: null, // the last answer core gave
  askedAt: -Infinity, // when it was last asked (answered or not)
  inflight: null,
  stampFailedAt: -Infinity, // when the stamp request last failed; an answer clears it
}

/** whether core is failing now: the stamp request, or any core read of this process, failed within FAILING_WINDOW_MS */
function coreFailing() {
  const now = state.now()
  const read = globalThis[CORE_FAILED_GLOBAL]
  return now - state.stampFailedAt < FAILING_WINDOW_MS || (typeof read === 'number' && now - read >= 0 && now - read < FAILING_WINDOW_MS)
}

async function defaultFetchStamp() {
  const origin = (process.env.LARAVEL_ORIGIN || '').replace(/\/$/, '')
  const code = process.env.NEXT_PUBLIC_STOREFRONT_CODE || ''
  if (!origin || !code) return null
  const headers = { Accept: 'application/json' }
  if (process.env.NEXT_PUBLIC_PUBLIC_API_KEY) headers['Api-Code'] = process.env.NEXT_PUBLIC_PUBLIC_API_KEY
  if (process.env.STOREFRONT_SERVER_KEY) headers['X-Storefront-Server-Key'] = process.env.STOREFRONT_SERVER_KEY
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), STAMP_TIMEOUT_MS)
  try {
    const r = await fetch(`${origin}/api/v2/${code}/cache-stamp`, { headers, signal: controller.signal, cache: 'no-store' })
    if (r.status !== 200) return null
    const body = await r.json()
    const stamp = body?.data?.stamp
    if (typeof stamp === 'string' && stamp !== '') recordSeason(body?.data?.season, stamp)
    return typeof stamp === 'string' && stamp !== '' ? stamp : null
  } catch {
    return null
  } finally {
    clearTimeout(timer)
  }
}

/** core's stamp now: asked again once STAMP_EVERY_MS has passed, one request at a time; the last answer if none */
async function currentStamp() {
  if (state.now() - state.askedAt < STAMP_EVERY_MS) return state.stamp
  if (!state.inflight) {
    state.askedAt = state.now()
    state.inflight = Promise.resolve()
      .then(() => state.fetchStamp())
      .then((s) => {
        if (s !== null) {
          state.stamp = s
          state.stampFailedAt = -Infinity
        } else state.stampFailedAt = state.now()
      })
      .catch(() => {
        state.stampFailedAt = state.now()
      })
      .finally(() => {
        state.inflight = null
      })
  }
  await state.inflight
  return state.stamp
}

const entries = new Map() // key -> { value, lastModified, maxAgeMs, stamp, tags, bytes, superseded }

/** what an entry holds, in bytes: its HTML (UTF-8), its RSC data and segments, a route's body; plus 1 KB for the rest */
function sizeOf(data) {
  let n = 1024
  const add = (v) => {
    if (typeof v === 'string') n += Buffer.byteLength(v)
    else if (v && typeof v.byteLength === 'number') n += v.byteLength
  }
  add(data.html)
  add(data.rscData)
  add(data.body)
  add(data.postponed)
  if (data.segmentData instanceof Map) for (const v of data.segmentData.values()) add(v)
  return n
}

/**
 * After a store (2026-12-03): every entry past its age goes now - pages used to leave only when asked for again, so a
 * page nobody re-opened stayed until the count pushed it out - then the oldest go until both caps hold.
 */
function evict() {
  const now = state.now()
  let bytes = 0
  for (const [k, e] of entries) {
    // a page stays as a reserve until STALE_IF_ERROR_MS; a route leaves at its own age, as before
    if (now - e.lastModified >= (e.stamp !== undefined ? Math.max(e.maxAgeMs, STALE_IF_ERROR_MS) : e.maxAgeMs)) entries.delete(k)
    else bytes += e.bytes
  }
  for (const [k, e] of entries) {
    if (entries.size <= MAX_ENTRIES && bytes <= MAX_BYTES) break
    entries.delete(k)
    bytes -= e.bytes
  }
}

class CacheHandler {
  constructor(options) {
    this.options = options
  }

  async get(key) {
    const hit = entries.get(key)
    if (!hit) {
      debug('miss', key)
      return null
    }
    const page = hit.stamp !== undefined
    if (page) {
      const stamp = await currentStamp()
      if (stamp !== null && stamp !== hit.stamp && !hit.superseded) {
        // core changed something - or the page was stored before this process ever had core's answer, so it cannot be
        // told apart from a stale one (measured: a first stamp request that timed out behind a busy core): every page
        // this process holds is superseded, at once - never served again while core is healthy, kept as the reserve
        for (const e of entries.values()) if (e.stamp !== undefined) e.superseded = true
        debug('purged', key, hit.stamp, '->', stamp)
      }
      const age = state.now() - hit.lastModified
      if (hit.superseded || age >= hit.maxAgeMs) {
        if (age < STALE_IF_ERROR_MS && coreFailing()) {
          // stale-if-error: Next serves it at once and renders a fresh one behind (lastModified is old: it is stale)
          debug('stale-if-error', key, Math.round(age / 1000))
          return { value: hit.value, lastModified: Math.min(hit.lastModified, state.now() - MAX_AGE_MS) }
        }
        if (age >= STALE_IF_ERROR_MS) entries.delete(key)
        debug(hit.superseded ? 'superseded' : 'expired', key)
        return null
      }
    }
    if (state.now() - hit.lastModified >= hit.maxAgeMs) {
      entries.delete(key)
      debug('expired', key)
      return null
    }
    debug('hit', key)
    return { value: hit.value, lastModified: hit.lastModified }
  }

  async set(key, data, ctx) {
    if (!keepable(key, data)) {
      entries.delete(key)
      debug('refused', key, data?.kind, data?.status)
      return
    }
    const page = data.kind === 'APP_PAGE'
    const revalidate = ctx?.cacheControl?.revalidate ?? ctx?.revalidate
    const unsure = page && seasonUnknownLately()
    const maxAgeMs = page ? (unsure ? Math.min(MAX_AGE_MS, UNKNOWN_MAX_AGE_MS) : MAX_AGE_MS) : typeof revalidate === 'number' && revalidate > 0 ? revalidate * 1000 : 365 * 86400 * 1000
    const stamp = page ? await currentStamp() : undefined
    entries.delete(key)
    entries.set(key, { value: data, lastModified: state.now(), maxAgeMs, stamp, tags: Array.isArray(ctx?.tags) ? ctx.tags : [], bytes: sizeOf(data) })
    evict()
    debug('stored', key, data.kind, stamp, unsure ? 'season unknown: short' : '')
  }

  async revalidateTag(tags) {
    const list = [tags].flat().filter(Boolean)
    for (const [k, e] of entries) if (e.tags.some((t) => list.includes(t))) entries.delete(k)
  }

  resetRequestCache() {}
}

module.exports = CacheHandler
// for the tests (tests/cacheHandler.test.mjs)
module.exports.__test = { state, entries, keepable, isPage, pathOf, MAX_AGE_MS, STAMP_EVERY_MS, PAGES, recordSeason, MAX_ENTRIES, MAX_BYTES, sizeOf, SEASON_UNKNOWN_GLOBAL, UNKNOWN_WINDOW_MS, UNKNOWN_MAX_AGE_MS, STALE_IF_ERROR_MS, FAILING_WINDOW_MS, CORE_FAILED_GLOBAL, coreFailing }
