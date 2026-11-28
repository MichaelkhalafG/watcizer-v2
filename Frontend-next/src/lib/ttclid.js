// TikTok's click id, kept for the server-side events (2026-11-28). A TWIN, active on WATCHIZER ONLY.
//
// No TikTok script runs in the browser (its pixel raised the phone's blocking time from 440 to 830 ms). TikTok's ad
// click lands with ?ttclid=... in the URL: this reads it from the URL only - no script, no cookie - keeps it for 7 days
// in localStorage, and the cart and the order send it to core, which reports AddToCart and CompletePayment to TikTok
// (core, TikTokEvents). On any other storefront (Brand Fashion) both helpers do nothing: that shop sends TikTok nothing.
import { STOREFRONT_CODE } from './env'

const KEY = 'wz_ttclid'
const DAYS = 7
const VALID = /^[A-Za-z0-9._-]{8,500}$/

const active = () => STOREFRONT_CODE === 'watchizer' && typeof window !== 'undefined'

// on every page view: a ttclid in the address is kept (a newer click replaces an older one)
export const rememberTtclid = () => {
  if (!active()) return
  try {
    const id = new URLSearchParams(window.location.search).get('ttclid')
    if (id && VALID.test(id)) window.localStorage.setItem(KEY, JSON.stringify({ id, at: Date.now() }))
  } catch {
    // storage blocked (a private window): nothing is kept, nothing breaks
  }
}

// what a request to core carries: { ttclid } while one younger than 7 days is kept, else nothing
export const ttclidField = () => {
  if (!active()) return {}
  try {
    const kept = JSON.parse(window.localStorage.getItem(KEY) || 'null')
    if (kept && VALID.test(String(kept.id)) && Date.now() - Number(kept.at) < DAYS * 86400000) return { ttclid: String(kept.id) }
  } catch {
    // unreadable: send nothing
  }
  return {}
}
