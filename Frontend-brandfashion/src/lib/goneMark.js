// A GONE ADDRESS ANSWERS 410 (item 14 (b), Michael 11 Dec 2026). A TWIN.
//
// Core's redirect map says "gone" for an old product address nothing in the catalogue knows any more (core's
// OldProductCodes: no live product carries its model code, no product of any shop has its slug, no product that is not
// deleted carries the code). A page can only answer 404 (Next has no 410 for a page), so the page that decides the 404
// MARKS the address here, and the status line (serviceUnavailable.js's writeHead wrapper, the one door every answer's
// status goes through) turns THAT request's 404 into 410 Gone. Nothing else: a 404 that was not marked stays a 404,
// a mark is used once, and it is forgotten after 30 s. The page is rendered in this server's own process (the
// middleware too: runtime 'nodejs'), so the mark and the status line meet in one Map. A 404 is never cached
// (cache-handler.js keeps only 200s), so every ask is decided again.

const KEY = Symbol.for('storefront.goneMarks')
export const GONE_TTL_MS = 30_000
const MAX = 500

function marks() {
  if (!globalThis[KEY]) globalThis[KEY] = new Map()
  return globalThis[KEY]
}

/** the address as a key: no query or fragment, %-decoded, no /en or /ar, no trailing slash, lower case */
export function goneKey(address) {
  let p = String(address || '').split(/[?#]/)[0]
  try {
    p = decodeURIComponent(p)
  } catch {
    // a malformed %-escape: the raw path
  }
  p = p.replace(/^\/(en|ar)(?=\/|$)/, '') || '/'
  if (p.length > 1) p = p.replace(/\/+$/, '')
  return p.toLowerCase()
}

export function markGone(address, now = Date.now()) {
  const m = marks()
  if (m.size >= MAX) m.clear()
  m.set(goneKey(address), now)
}

/** true when this address was marked gone in the last 30 s - and the mark is used up */
export function takeGone(address, now = Date.now()) {
  const m = marks()
  const key = goneKey(address)
  const at = m.get(key)
  if (at === undefined) return false
  m.delete(key)
  return now - at < GONE_TTL_MS
}
