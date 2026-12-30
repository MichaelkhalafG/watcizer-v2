import http from '../Context/api'
import { STOREFRONT_CODE } from './env'
import { couponParams } from './coupon'

// THE GIFT OFFER (29 Dec 2026; one gift per watch since 30 Dec): each watch above a price, a free perfume. A TWIN.
//
// Core decides everything: which watches earn one, which perfumes are left, and again when the order is placed. Here is
// what the page keeps: the `gift` of the last cart answer (every cart answer passes through v2Cart.js or cartAddons.js,
// which hand it over), whether the sheet is open and at which watch, and one short note after a gift left the cart by itself.
//
// NEVER WITH A DISCOUNT CODE: core takes the gifts off a cart whose code applies (`with_code`); the cart and the sheet
// say why, and without the code the offer is back.
//
// THE SHEET OPENS AFTER SOMETHING THE SHOPPER DID TO THE CART, never on a page load: only an add or a quantity change
// passes `wrote`. Closed without a choice, it does not come back by itself; the link in the cart opens it.

const NONE = { gift: null, open: false, at: 0, note: null, busy: false }

const pair = (p) => ({ en: String(p?.en ?? ''), ar: String(p?.ar ?? '') })

/**
 * The gift part of a v2 cart answer, or null. `units`: the watches that earn one, each with the perfume chosen for it.
 * `each` is false for a core of the release before, which knows one gift per cart: that is read as one watch.
 */
export function giftOf(payload) {
  const g = (payload?.data ?? payload)?.gift
  if (!g || typeof g !== 'object') return null
  const each = Array.isArray(g.units) && g.each !== false
  const options = (Array.isArray(g.options) ? g.options : [])
    .filter((o) => Number(o?.id) > 0)
    .map((o) => ({ id: Number(o.id), title: pair(o.title), image: o.image || null, left: Number(o.left) > 0 ? Number(o.left) : 1 }))
  const blocked = typeof g.blocked === 'string' ? g.blocked : null
  const with_code = g.with_code === true
  const has = (id) => (options.some((o) => o.id === Number(id)) ? Number(id) : null)
  const units = Array.isArray(g.units)
    ? g.units.map((u) => ({ item_id: Number(u?.item_id) || 0, unit: Number(u?.unit) || 1, of: Number(u?.of) || 1, title: pair(u?.title), chosen: has(u?.chosen), gone: u?.gone === true }))
    : [{ item_id: 0, unit: 1, of: 1, title: pair(null), chosen: has(g.chosen), gone: g.gone === true }]
  if (!blocked && !with_code && (!options.length || !units.length) && !units.some((u) => u.gone)) return null
  return { each, options, units: with_code || blocked ? [] : units, with_code, blocked, dropped: Number(g.dropped) || 0, title: pair(g.title), policy: pair(g.policy) }
}

/** The perfumes chosen, one entry per watch: `{ unit, perfume }`. */
export const giftsChosen = (gift) =>
  (gift?.units ?? []).filter((u) => u.chosen).map((unit) => ({ unit, perfume: gift.options.find((o) => o.id === unit.chosen) }))

/** The chosen perfumes as the summary lists them: one line per perfume, with how many of it. */
export function giftLines(gift) {
  const lines = new Map()
  for (const { perfume } of giftsChosen(gift)) lines.set(perfume.id, { ...perfume, count: (lines.get(perfume.id)?.count ?? 0) + 1 })
  return [...lines.values()]
}

const asChoices = (gift) => giftsChosen(gift).map(({ unit }) => ({ item_id: unit.item_id, unit: unit.unit, product_id: unit.chosen }))
const offers = (gift) => !!gift && gift.options.length > 0 && gift.units.length > 0

/** What the store becomes after a cart answer. Pure, for the tests. */
export function nextState(state, gift, { wrote = false, declined = false } = {}) {
  const had = state.kept ? 0 : giftsChosen(state.gift).length
  const has = giftsChosen(gift).length
  const gone = !!gift?.units.some((u) => u.gone)
  let note = state.note
  if (gift?.with_code) note = had || gift.dropped ? 'code' : note === 'code' ? note : null
  else if (gone) note = gift.units.length > 1 ? 'goneOne' : 'gone'
  else if (gift?.blocked) note = null
  else if (has < had) note = 'removed'
  else if (has > had || note === 'code' || (wrote && note === 'removed')) note = null
  const waits = gift?.with_code ? true : offers(gift) && has < gift.units.length
  const open = waits && !gone ? state.open || (wrote && !declined) : state.open && offers(gift)
  // opened by itself, the sheet starts at the first watch that has no gift yet
  const at = open && !state.open ? Math.max(0, gift.units.findIndex((u) => !u.chosen)) : state.at
  return { ...state, gift, note, open, at, kept: false }
}

// closed once per visit, and the explanation beside a code on its own: closing one does not silence the other
const DECLINED = 'wz_gift_declined'
const DECLINED_CODE = 'wz_gift_declined_code'
const declined = (gift) => {
  try {
    return sessionStorage.getItem(gift?.with_code ? DECLINED_CODE : DECLINED) === '1'
  } catch {
    return false
  }
}
const decline = (gift) => {
  try {
    sessionStorage.setItem(gift?.with_code ? DECLINED_CODE : DECLINED, '1')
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
    return gift ? { ...NONE, gift: { ...gift, dropped: 0, units: gift.units.map((u) => ({ ...u, gone: false })) }, kept: true } : NONE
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
    const next = empty ? { ...state, gift: null, note: null, open: false, kept: false } : nextState(state, gift, { wrote, declined: wrote && declined(gift) })
    if (next.open === state.open && next.note === state.note && same(next.gift, state.gift) && !state.kept) return
    set(next)
    // told once: core forgets the perfume that ran out and keeps the others; the note stays until the shopper chooses or
    // closes it
    if (gift?.units.some((u) => u.gone)) giftOffer.choose(asChoices(gift), true)
  },
  /** `at`: the watch the sheet starts at; left out, the first one without a gift. */
  open(at) {
    const { gift } = now()
    if (offers(gift)) set({ ...now(), open: true, at: at ?? Math.max(0, gift.units.findIndex((u) => !u.chosen)) })
    else if (gift?.with_code) set({ ...now(), open: true, at: 0 })
  },
  close() {
    if (!now().open) return
    decline(state.gift)
    set({ ...state, open: false })
  },
  dismissNote() {
    set({ ...now(), note: null })
  },
  /** Take one watch's gift away; the others stay. */
  remove(unit) {
    return giftOffer.choose(asChoices(now().gift).filter((c) => c.item_id !== unit.item_id || c.unit !== unit.unit))
  },
  /**
   * The perfumes of this cart, `[{ item_id, unit, product_id }]`, replacing what was chosen; empty for none. Resolves to
   * whether core took them; its answer is the cart's truth.
   */
  async choose(choices, quiet = false) {
    if (!quiet) set({ ...now(), busy: true })
    // a core of the release before takes one perfume for the cart
    const body = now().gift?.each === false ? { product_id: choices[0]?.product_id ?? null } : { choices }
    try {
      const { data } = await http.put(`v2/${STOREFRONT_CODE}/cart/gift`, body, { params: couponParams() })
      if (!quiet) {
        const next = nextState(state, giftOf(data))
        set({ ...next, open: false, busy: false, note: next.gift?.with_code ? 'code' : null })
      }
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
