// Meta's two browser ids, sent to core with every order - delivery and pickup, both shops (2026-12-29). A TWIN.
//
// `_fbp` (the browser) and `_fbc` (the ad click) are cookies Meta's own pixel sets on the shop's domain. Core is another
// host and never receives them, so the order carries them in its body; core keeps them for its server-side events.
// When the pixel has not written `_fbc` (blocked, or not loaded yet), it is built from the landing address's `fbclid` in
// Meta's own format, fb.1.<time of the click>.<fbclid>, and kept 90 days, as long as Meta keeps the cookie. A shop with
// no pixel of its own sends nothing: core would have nowhere to report it.
import { META_PIXEL_IDS } from './env'

const KEY = 'wz_fbc'
const DAYS = 90
const CLICK = /^[A-Za-z0-9_-]{8,236}$/
const ID = /^fb\.\d\.\d{10,13}\.[A-Za-z0-9_-]{1,236}$/

const active = () => META_PIXEL_IDS.length > 0 && typeof window !== 'undefined'

const cookie = (name) => {
  const hit = document.cookie.split('; ').find((c) => c.startsWith(`${name}=`))
  const value = hit ? decodeURIComponent(hit.slice(name.length + 1)) : ''
  return ID.test(value) ? value : null
}

// on every page view: a click id in the address is kept with the time it arrived (a newer click replaces an older one)
export const rememberMetaClick = () => {
  if (!active()) return
  try {
    const click = new URLSearchParams(window.location.search).get('fbclid')
    if (!click || !CLICK.test(click)) return
    const kept = window.localStorage.getItem(KEY)
    if (!kept || !kept.endsWith(`.${click}`)) window.localStorage.setItem(KEY, `fb.1.${Date.now()}.${click}`)
  } catch {
    // storage blocked (a private window): nothing is kept, nothing breaks
  }
}

const keptClick = () => {
  const kept = window.localStorage.getItem(KEY)
  return kept && ID.test(kept) && Date.now() - Number(kept.split('.')[2]) < DAYS * 86400000 ? kept : null
}

// what an order carries: { fbp, fbc }, each only when it exists
export const metaIdFields = () => {
  if (!active()) return {}
  try {
    const fbp = cookie('_fbp')
    const fbc = cookie('_fbc') || keptClick()
    return { ...(fbp ? { fbp } : {}), ...(fbc ? { fbc } : {}) }
  } catch {
    return {}
  }
}
