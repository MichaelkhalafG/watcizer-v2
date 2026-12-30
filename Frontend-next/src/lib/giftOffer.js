import http from '../Context/api'
import { STOREFRONT_CODE } from './env'
import { couponParams } from './coupon'

// THE GIFT OFFER (29 Dec 2026): a watch above a price, choose one free perfume. A TWIN.
//
// Core decides everything: which cart is owed one, which perfumes are left, and again when the order is placed. Here is
// what the page keeps: the `gift` of the last cart answer (every cart answer passes through v2Cart.js or cartAddons.js,
// which hand it over), whether the sheet is open, and one short note after a gift left the cart by itself.
//
// THE SHEET OPENS AFTER SOMETHING THE SHOPPER DID TO THE CART, never on a page load: only an add or a quantity change
// passes `wrote`. Closed without a choice, it does not come back by itself; the link in the cart opens it.

const NONE = { gift: null, open: false, note: null, busy: false }

/** The gift part of a v2 cart answer, or null. */
export function giftOf(payload) {
  const g = (payload?.data ?? payload)?.gift
  if (!g || typeof g !== 'object') return null
  const pair = (p) => ({ en: String(p?.en ?? ''), ar: String(p?.ar ?? '') })
  const options = (Array.isArray(g.options) ? g.options : [])
    .filter((o) => Number(o?.id) > 0)
    .map((o) => ({ id: Number(o.id), title: pair(o.title), image: o.image || null }))
  const blocked = typeof g.blocked === 'string' ? g.blocked : null
  if (!options.length && !blocked) return null
  const chosen = options.some((o) => o.id === Number(g.chosen)) ? Number(g.chosen) : null
  return { options, chosen, blocked, gone: g.gone === true, title: pair(g.title), policy: pair(g.policy) }
}

/** What the store becomes after a cart answer. Pure, for the tests. */
export function nextState(state, gift, { wrote = false, declined = false } = {}) {
  const had = state.kept ? null : (state.gift?.chosen ?? null)
  let note = state.note
  if (gift?.chosen) note = null
  else if (gift?.gone) note = 'gone'
  else if (had && !gift) note = 'removed'
  else if (had && gift?.blocked) note = null
  const offer = !!gift && gift.options.length > 0 && !gift.chosen
  const open = offer && !gift.gone ? state.open || (wrote && !declined) : state.open && !!gift && gift.options.length > 0
  return { ...state, gift, note, open, kept: false }
}

const DECLINED = 'wz_gift_declined'
const declined = () => {
  try {
    return sessionStorage.getItem(DECLINED) === '1'
  } catch {
    return false
  }
}
const decline = () => {
  try {
    sessionStorage.setItem(DECLINED, '1')
  } catch {
    // private mode: the sheet may be offered again on the next add
  }
}

// THE GIFT IS KEPT WITH THE CART'S LINES. The lines are on the page before core answers (this tab keeps them), and a
// gift box arriving after them pushed the order summary down (layout shift 0.24 on a phone). What is kept is only what the
// box shows; core's first answer replaces it, and a kept gift never opens the sheet and never leaves a note.
const KEPT = 'wz_gift_kept'
const keep = (gift) => {
  try {
    if (gift) sessionStorage.setItem(KEPT, JSON.stringify(gift))
    else sessionStorage.removeItem(KEPT)
  } catch {
    // private mode: the box waits for core's answer
  }
}
const kept = () => {
  try {
    const gift = giftOf({ gift: JSON.parse(sessionStorage.getItem(KEPT) || 'null') })
    return gift ? { ...NONE, gift: { ...gift, gone: false }, kept: true } : NONE
  } catch {
    return NONE
  }
}

let state = null
const now = () => (state ??= typeof window === 'undefined' ? NONE : kept())
const listeners = new Set()
const set = (next) => {
  if (next === state) return
  if (next.gift !== state?.gift) keep(next.gift)
  state = next
  listeners.forEach((l) => l())
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)

export const giftOffer = {
  getSnapshot: () => now(),
  getServerSnapshot: () => NONE,
  subscribe(listener) {
    listeners.add(listener)
    return () => listeners.delete(listener)
  },
  /** A cart answer arrived. `wrote`: it answers an add or a quantity change. */
  take(payload, wrote = false) {
    const data = payload?.data ?? payload
    if (!data || typeof data !== 'object' || !('gift' in data)) return
    const state = now()
    const gift = giftOf(data)
    // an emptied cart (an order just placed, the last line removed) has nothing to say about a gift
    const empty = Array.isArray(data.items) && data.items.length === 0
    const next = empty ? { ...state, gift: null, note: null, open: false, kept: false } : nextState(state, gift, { wrote, declined: wrote && declined() })
    if (next.open === state.open && next.note === state.note && same(next.gift, state.gift) && !state.kept) return
    set(next)
    // told once: core forgets the perfume that ran out, the note stays until the shopper chooses or closes it
    if (gift?.gone) giftOffer.choose(null, true)
  },
  open() {
    if (now().gift?.options.length) set({ ...now(), open: true })
  },
  close() {
    if (!now().open) return
    decline()
    set({ ...state, open: false })
  },
  dismissNote() {
    set({ ...now(), note: null })
  },
  /** Choose a perfume (or none). Resolves to whether core took it; its answer is the cart's truth. */
  async choose(id, quiet = false) {
    if (!quiet) set({ ...now(), busy: true })
    try {
      const { data } = await http.put(`v2/${STOREFRONT_CODE}/cart/gift`, { product_id: id }, { params: couponParams() })
      if (!quiet) set({ ...nextState(state, giftOf(data)), open: false, busy: false, note: null })
      return true
    } catch {
      if (!quiet) {
        set({ ...state, busy: false })
        try {
          const { data } = await http.get(`v2/${STOREFRONT_CODE}/cart`, { params: couponParams() })
          giftOffer.take(data)
        } catch {
          // core cannot be reached: what is held stays
        }
      }
      return false
    }
  },
  /** tests only */
  __reset() {
    state = null
  },
}

/** a perfume's name in the page's language */
export const giftText = (pair, isRTL) => (isRTL ? pair?.ar || pair?.en : pair?.en || pair?.ar) || ''
