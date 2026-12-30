// What a pay-at-the-store pickup carries so the team can tell a real one from a fake (2026-12-29). A TWIN.
//
// Three things, on a pickup only: the time this checkout opened, signed by core (asked once, when the page opens, never
// from a cache); this browser's own random id, a first-party cookie written when a pickup is placed and never before; and
// the hidden field a person cannot see. Core decides what each means - this file only sends them.
import http from '../Context/api'
import { STOREFRONT_CODE } from './env'

export const TRAP_ID = 'co-website'
const COOKIE = 'pickup_device'

let stamp = null

/** The page opened: ask core for its signed time. A failed read leaves none, and core then only marks the pickup. */
export const openPickupForm = async () => {
  stamp = null
  try {
    // `t` keeps every cache out of it: the time must be this page's, not another's of a minute ago
    const { data } = await http.get(`/v2/${STOREFRONT_CODE}/pickup`, { params: { t: Date.now() } })
    stamp = typeof data?.data?.stamp === 'string' ? data.data.stamp : null
  } catch {
    // the order still goes through
  }
}

const newId = () => (window.crypto?.randomUUID ? window.crypto.randomUUID() : Array.from({ length: 4 }, () => Math.random().toString(16).slice(2, 10)).join('-'))

const deviceId = () => {
  try {
    const kept = document.cookie.match(/(?:^|; )pickup_device=([A-Za-z0-9-]{16,64})/)
    const id = kept ? kept[1] : newId()
    const secure = window.location.protocol === 'https:' ? '; Secure' : ''
    document.cookie = `${COOKIE}=${id}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`
    return id
  } catch {
    return null
  }
}

export const pickupFormFields = () => {
  const device = deviceId()
  const trap = document.getElementById(TRAP_ID)?.value || ''
  return { ...(stamp ? { pickup_stamp: stamp } : {}), ...(device ? { device } : {}), ...(trap ? { website: trap } : {}) }
}
