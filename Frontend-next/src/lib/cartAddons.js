import http from '../Context/api'
import { STOREFRONT_CODE } from './env'
import { couponParams } from './coupon'
import { giftOffer } from './giftOffer'

// CART ADD-ONS (the Christmas release, 2026-11-29). A TWIN.
//
// What the shop offers in the cart for a fixed price, once per order: gift wrapping first, and whatever the team adds
// on the dashboard's Cart add-ons page. All year, whatever the season; only the row's look follows the season.
//
// CORE OWNS ALL OF IT. Every cart answer lists the shop's active add-ons with whether this cart ticked each
// (`addons`), and what the ticked ones add to the order (`totals.addons`: one line each, and their sum). The tick is
// kept on the server's cart, so it follows the shopper across pages and sessions and goes when the cart empties.
// The price shown here is DISPLAY: the checkout sends a total, core computes its own from the cart's rows and
// refuses one that differs. An add-on is never part of the goods: it does not count toward free shipping and no
// discount code reduces it (payableWithAddons below is the same sum core makes).
//
// This file keeps the last answer for the cart page, the checkout and the product page to read (useCartAddons).

const EMPTY = { offered: [], lines: [], total: 0, loaded: false }

/**
 * The add-ons of a v2 cart answer (`data`, or the whole body).
 * @returns {{ offered: Array<{id: number, name: {en: string, ar: string}, line: {en: string|null, ar: string|null}, image: string|null, price: number, chosen: boolean}>, lines: Array<{id: number, name: {en: string, ar: string}, price: number}>, total: number }}
 */
export function addonsOf(payload) {
  const data = payload?.data ?? payload ?? {}
  const offered = (Array.isArray(data.addons) ? data.addons : [])
    .filter((a) => a && Number.isFinite(Number(a.id)))
    .map((a) => ({
      id: Number(a.id),
      name: { en: String(a.name?.en ?? ''), ar: String(a.name?.ar ?? '') },
      line: { en: a.line?.en || null, ar: a.line?.ar || null },
      image: a.image?.src || null,
      price: Number(a.price) || 0,
      chosen: a.chosen === true,
    }))
  const raw = data.totals?.addons
  const lines = (Array.isArray(raw?.lines) ? raw.lines : []).map((l) => ({
    id: Number(l.id),
    name: { en: String(l.name?.en ?? ''), ar: String(l.name?.ar ?? '') },
    price: Number(l.price) || 0,
  }))
  return { offered, lines, total: Math.round((Number(raw?.total) || 0) * 100) / 100 }
}

/** What the shopper pays: max(0, goods − discount + delivery) + the add-ons. A discount never reaches an add-on. */
export function payableWithAddons(subtotal, discount, shipping, addonsTotal) {
  const goods = (Number(subtotal) || 0) - (Number(discount) || 0) + (Number(shipping) || 0)
  return Math.round((Math.max(0, goods) + (Number(addonsTotal) || 0)) * 100) / 100
}

/** an add-on's (or anything bilingual's) text in the page's language, falling back to the other */
export function addonText(pair, isRTL) {
  return (isRTL ? pair?.ar || pair?.en : pair?.en || pair?.ar) || ''
}

let state = EMPTY
let inflight = null
const listeners = new Set()

function take(payload) {
  giftOffer.take(payload) // the same answer carries the gift offer (29 Dec 2026)
  state = { ...addonsOf(payload), loaded: true }
  listeners.forEach((l) => l())
  return state
}

export const cartAddons = {
  getSnapshot: () => state,
  getServerSnapshot: () => EMPTY,
  subscribe(listener) {
    listeners.add(listener)
    return () => listeners.delete(listener)
  },
  /** Ask core for the cart again (one request at a time). Core could not answer: what is held stays. */
  async refresh() {
    if (!inflight) {
      inflight = http
        .get(`v2/${STOREFRONT_CODE}/cart`, { params: couponParams() })
        .then((res) => take(res.data))
        .catch(() => state)
        .finally(() => {
          inflight = null
        })
    }
    return inflight
  },
  /**
   * Tick or untick one add-on. The row changes at once; core's answer replaces it (a refusal: the cart is read again,
   * so the row goes back to what core holds). Resolves to whether core took it.
   */
  async toggle(id, on) {
    state = { ...state, offered: state.offered.map((a) => (a.id === id ? { ...a, chosen: on } : a)) }
    listeners.forEach((l) => l())
    try {
      const { data } = await http.put(`v2/${STOREFRONT_CODE}/cart/addons/${id}`, { on }, { params: couponParams() })
      take(data)
      return true
    } catch {
      await cartAddons.refresh()
      return false
    }
  },
  /** tests only */
  __reset() {
    state = EMPTY
    inflight = null
  },
}
