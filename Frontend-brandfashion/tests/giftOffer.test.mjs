import { beforeEach, describe, expect, it, vi } from 'vitest'

const put = vi.fn()
const get = vi.fn()
vi.mock('../src/Context/api', () => ({ default: { put: (...a) => put(...a), get: (...a) => get(...a) } }))
const { giftOf, giftOffer } = await import('../src/lib/giftOffer.js')
const { giftBadgeOf, giftOfferOf } = await import('../src/lib/campaign.js')

// THE GIFT OFFER on the shop's side (29 Dec 2026). A TWIN. Core decides; the page only shows, asks, and stays quiet on load.
const answer = (over = {}) => ({ data: { gift: { options: [{ id: 7, title: { en: 'Rose', ar: 'ورد' }, image: 'x.webp' }, { id: 9, title: { en: 'Oud', ar: 'عود' } }], chosen: null, blocked: null, gone: false, title: { en: 'Choose', ar: 'اختر' }, policy: { en: 'P', ar: 'س' }, ...over } } })
const store = {}
beforeEach(() => {
  giftOffer.__reset()
  put.mockReset()
  get.mockReset()
  for (const k of Object.keys(store)) delete store[k]
  vi.stubGlobal('window', {})
  vi.stubGlobal('sessionStorage', { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v }, removeItem: (k) => { delete store[k] } })
})

describe('the badge', () => {
  const offer = giftOfferOf({ gift_offer: { threshold: 3000, badge: { en: 'Free perfume', ar: 'عطر هدية' } } })
  it('is on a watch above the price only', () => {
    expect(giftBadgeOf(offer, { family: 'watch' }, 3000.01, 'en')).toBe('Free perfume')
    expect(giftBadgeOf(offer, { family: 'watch' }, 3500, 'ar')).toBe('عطر هدية')
    expect(giftBadgeOf(offer, { family: 'watch' }, 3000, 'en')).toBeNull()
    expect(giftBadgeOf(offer, { family: 'bag' }, 9000, 'en')).toBeNull()
    expect(giftBadgeOf(null, { family: 'watch' }, 9000, 'en')).toBeNull()
  })
  it('is not on a watch that cannot be bought', () => {
    const on = (p) => giftBadgeOf(offer, { family: 'watch', ...p }, 5000, 'en')
    expect(on({ stock: { in_stock: false } })).toBeNull()
    expect(on({ stock: 0, market_stock: 0 })).toBeNull()
    expect(on({ stock: { in_stock: true } })).toBe('Free perfume')
    expect(on({ stock: 0, market_stock: 2 })).toBe('Free perfume')
    expect(on({ stock: 1 })).toBe('Free perfume')
  })
  it('reads an older core as no offer', () => expect(giftOfferOf({ now: 'x' })).toBeNull())
})

describe('the sheet', () => {
  it('never opens from a page load, opens after an add, and not again once closed', () => {
    giftOffer.take(answer())
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.take(answer(), true)
    expect(giftOffer.getSnapshot().open).toBe(true)
    giftOffer.close()
    giftOffer.take(answer(), true)
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.open()
    expect(giftOffer.getSnapshot().open).toBe(true)
  })
  it('does not open when a perfume is chosen, or when the order has another gift', () => {
    giftOffer.take(answer({ chosen: 7 }), true)
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.take(answer({ options: [], blocked: 'other_gift' }), true)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, gift: { blocked: 'other_gift' } })
  })
  it('closes when the cart is no longer owed one', () => {
    giftOffer.take(answer(), true)
    giftOffer.take({ data: { gift: null } })
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, gift: null, note: null })
  })
})

describe('the kept gift', () => {
  it('is on the page before core answers, and core has the last word', () => {
    giftOffer.take(answer({ chosen: 7 }))
    giftOffer.__reset()
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, note: null, gift: { chosen: 7 } })
    giftOffer.take({ data: { gift: null } })
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, note: null, gift: null })
    giftOffer.__reset()
    expect(giftOffer.getSnapshot().gift).toBeNull()
  })
  it('leaves with the cart', () => {
    giftOffer.take(answer({ chosen: 7 }))
    giftOffer.take({ data: { items: [], gift: null } })
    giftOffer.__reset()
    expect(giftOffer.getSnapshot().gift).toBeNull()
  })
  it('a broken copy is no gift', () => {
    store.wz_gift_kept = '{'
    expect(giftOffer.getSnapshot().gift).toBeNull()
  })
})

describe('the notes', () => {
  it('says a chosen gift left with its watch', () => {
    giftOffer.take(answer({ chosen: 7 }))
    giftOffer.take({ data: { gift: null } })
    expect(giftOffer.getSnapshot().note).toBe('removed')
    giftOffer.dismissNote()
    expect(giftOffer.getSnapshot().note).toBeNull()
  })
  it('says nothing after the order emptied the cart', () => {
    giftOffer.take(answer({ chosen: 7 }))
    giftOffer.take({ data: { items: [], gift: null } })
    expect(giftOffer.getSnapshot()).toMatchObject({ gift: null, note: null, open: false })
  })
  it('tells a sold-out choice once and lets core forget it', () => {
    put.mockResolvedValue({ data: answer() })
    giftOffer.take(answer({ gone: true }))
    expect(giftOffer.getSnapshot()).toMatchObject({ note: 'gone', open: false })
    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][1]).toEqual({ product_id: null })
    giftOffer.take(answer())
    expect(giftOffer.getSnapshot().note).toBe('gone')
  })
})

describe('choosing', () => {
  it('sends which perfume and nothing about money, and closes', async () => {
    giftOffer.take(answer(), true)
    put.mockResolvedValue({ data: answer({ chosen: 9 }) })
    expect(await giftOffer.choose(9)).toBe(true)
    expect(put.mock.calls[0][1]).toEqual({ product_id: 9 })
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, busy: false, gift: { chosen: 9 } })
  })
  it('a refusal reads the cart again and stays open', async () => {
    giftOffer.take(answer(), true)
    put.mockRejectedValue(new Error('422'))
    get.mockResolvedValue({ data: answer({ options: [{ id: 9, title: { en: 'Oud' } }] }) })
    expect(await giftOffer.choose(7)).toBe(false)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, busy: false })
    expect(giftOffer.getSnapshot().gift.options.map((o) => o.id)).toEqual([9])
  })
  it('ignores an answer that says nothing about gifts (an older core)', () => {
    giftOffer.take(answer({ chosen: 7 }))
    giftOffer.take({ data: { items: [1] } })
    expect(giftOffer.getSnapshot().gift.chosen).toBe(7)
    expect(giftOf({ data: {} })).toBeNull()
  })
})
