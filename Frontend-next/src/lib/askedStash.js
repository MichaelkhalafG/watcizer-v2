// WHO ASKED FOR A CACHED PAGE (2026-11-28, Michael's M3). A TWIN.
//
// A cached page's render (cache-handler.js) may not read the request - reading a header there throws "Page changed
// from static to dynamic at runtime", a 500. But the 404 monitor (notFoundReport.js) reports the address as asked, the
// page that linked there and the user agent (bot or person). So middleware.js, which sees every request, hands those
// three over for the product pages - the one cached route that can answer 404 - through this map, and the product
// page's 404 reads them back. middleware.js runs in the server's own Node process (its `runtime: 'nodejs'`), so
// globalThis is the page render's too. Small and short-lived: at most MAX entries, each good for TTL_MS, the newest
// request for an address winning. Nothing here leaves the process.

const KEY = Symbol.for('wz.asked')
const MAX = 500
const TTL_MS = 30000

function store() {
  if (!globalThis[KEY]) globalThis[KEY] = new Map()
  return globalThis[KEY]
}

function decoded(path) {
  try {
    return decodeURIComponent(path)
  } catch {
    return path
  }
}

/** the map's key for a page: its language and its path without /ar, decoded (the route's params are decoded) */
export const askedKey = (lang, path) => `${lang === 'ar' ? 'ar' : 'en'}:${decoded(path)}`

/** middleware.js: this request asked for `key` ({ path, referer, user_agent } as notFoundReport reads them) */
export function rememberAsked(key, asked, now = Date.now()) {
  const map = store()
  map.delete(key)
  map.set(key, { ...asked, at: now })
  while (map.size > MAX) map.delete(map.keys().next().value)
}

/** the page's render: who last asked for `key`, if it was within TTL_MS; else null */
export function lastAsked(key, now = Date.now()) {
  const hit = store().get(key)
  if (!hit || now - hit.at > TTL_MS) return null
  const { at, ...asked } = hit
  return asked
}
