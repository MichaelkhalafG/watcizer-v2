import { beforeEach, describe, expect, it, vi } from 'vitest'

const put = vi.fn()
const get = vi.fn()
vi.mock('../src/Context/api', () => ({ default: { put: (...a) => put(...a), get: (...a) => get(...a) } }))
const { giftLines, giftOf, giftOffer } = await import('../src/lib/giftOffer.js')
const { giftBadgeOf, giftOfferOf } = await import('../src/lib/campaign.js')

// THE GIFT OFFER on the shop's side (29 Dec 2026; one per watch since 30 Dec). A TWIN. Core decides; the page only shows, asks, and stays quiet on
// load. `answer` is a cart of ONE eligible watch; `units` makes more.
const unit = (n, chosen = null, over = {}) => ({ item_id: 5, unit: n, of: 1, title: { en: 'Watch', ar: 'W' }, chosen, gone: false, ...over })
const answer = (over = {}) => ({ data: { gift: { options: [{ id: 7, title: { en: 'Rose', ar: 'ورد' }, image: 'x.webp', left: 3 }, { id: 9, title: { en: 'Oud', ar: 'عود' }, left: 3 }], units: [unit(1)], with_code: false, dropped: 0, blocked: null, title: { en: 'Choose', ar: 'اختر' }, policy: { en: 'P', ar: 'س' }, ...over } } })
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
    giftOffer.take(answer({ units: [unit(1, 7)] }), true)
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.take(answer({ options: [], units: [], blocked: 'other_gift' }), true)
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
    giftOffer.take(answer({ units: [unit(1, 7)] }))
    giftOffer.__reset()
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, note: null, gift: { units: [{ chosen: 7 }] } })
    giftOffer.take({ data: { gift: null } })
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, note: null, gift: null })
    giftOffer.__reset()
    expect(giftOffer.getSnapshot().gift).toBeNull()
  })
  it('leaves with the cart', () => {
    giftOffer.take(answer({ units: [unit(1, 7)] }))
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
    giftOffer.take(answer({ units: [unit(1, 7)] }))
    giftOffer.take({ data: { gift: null } })
    expect(giftOffer.getSnapshot().note).toBe('removed')
    giftOffer.dismissNote()
    expect(giftOffer.getSnapshot().note).toBeNull()
  })
  it('says nothing after the order emptied the cart', () => {
    giftOffer.take(answer({ units: [unit(1, 7)] }))
    giftOffer.take({ data: { items: [], gift: null } })
    expect(giftOffer.getSnapshot()).toMatchObject({ gift: null, note: null, open: false })
  })
  it('tells a sold-out choice once and lets core forget it', () => {
    put.mockResolvedValue({ data: answer() })
    giftOffer.take(answer({ units: [unit(1, null, { gone: true })] }))
    expect(giftOffer.getSnapshot()).toMatchObject({ note: 'gone', open: false })
    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][1]).toEqual({ choices: [] })
    giftOffer.take(answer())
    expect(giftOffer.getSnapshot().note).toBe('gone')
  })
})

describe('choosing', () => {
  it('sends which perfume and nothing about money, and closes', async () => {
    giftOffer.take(answer(), true)
    put.mockResolvedValue({ data: answer({ units: [unit(1, 9)] }) })
    expect(await giftOffer.choose([{ item_id: 5, unit: 1, product_id: 9 }])).toBe(true)
    expect(put.mock.calls[0][1]).toEqual({ choices: [{ item_id: 5, unit: 1, product_id: 9 }] })
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, busy: false, gift: { units: [{ chosen: 9 }] } })
  })
  it('a refusal reads the cart again and stays open', async () => {
    giftOffer.take(answer(), true)
    put.mockRejectedValue(new Error('422'))
    get.mockResolvedValue({ data: answer({ options: [{ id: 9, title: { en: 'Oud' } }] }) })
    expect(await giftOffer.choose([{ item_id: 5, unit: 1, product_id: 7 }])).toBe(false)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, busy: false })
    expect(giftOffer.getSnapshot().gift.options.map((o) => o.id)).toEqual([9])
  })
  it('ignores an answer that says nothing about gifts (an older core)', () => {
    giftOffer.take(answer({ units: [unit(1, 7)] }))
    giftOffer.take({ data: { items: [1] } })
    expect(giftOffer.getSnapshot().gift.units[0].chosen).toBe(7)
    expect(giftOf({ data: {} })).toBeNull()
  })
})

describe('one gift for each watch', () => {
  const three = (a = null, b = null, c = null) => answer({ units: [unit(1, a), unit(2, b), unit(1, c, { item_id: 6 })] })
  it('opens after an add while a watch has no gift, at that watch, and not when each has one', () => {
    giftOffer.take(three(7), true)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, at: 1 })
    giftOffer.close()
    giftOffer.take(three(7, 7, 9), true)
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.open(2)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, at: 2 })
  })
  it('counts the same perfume once in the summary', () => {
    expect(giftLines(giftOf(three(7, 9, 7))).map((g) => [g.id, g.count])).toEqual([[7, 2], [9, 1]])
    expect(giftLines(null)).toEqual([])
  })
  it('removes one and sends the others', async () => {
    giftOffer.take(three(7, 9, 7))
    put.mockResolvedValue({ data: three(7, null, 7) })
    await giftOffer.remove({ item_id: 5, unit: 2 })
    expect(put.mock.calls[0][1]).toEqual({ choices: [{ item_id: 5, unit: 1, product_id: 7 }, { item_id: 6, unit: 1, product_id: 7 }] })
    expect(giftOffer.getSnapshot().note).toBeNull()
  })
  it('says a gift left when a watch left, and keeps the note until something is done', () => {
    giftOffer.take(three(7, 9, 7))
    giftOffer.take(answer({ units: [unit(1, 7), unit(1, 7, { item_id: 6 })] }))
    expect(giftOffer.getSnapshot().note).toBe('removed')
    giftOffer.take(answer({ units: [unit(1, 7), unit(1, 7, { item_id: 6 })] }))
    expect(giftOffer.getSnapshot().note).toBe('removed')
  })
  it('tells about the one that ran out and keeps the others in core', () => {
    put.mockResolvedValue({ data: three(7) })
    giftOffer.take(answer({ units: [unit(1, 7), unit(2, null, { gone: true }), unit(1, 9, { item_id: 6 })] }))
    expect(giftOffer.getSnapshot()).toMatchObject({ note: 'goneOne', open: false })
    expect(put.mock.calls[0][1]).toEqual({ choices: [{ item_id: 5, unit: 1, product_id: 7 }, { item_id: 6, unit: 1, product_id: 9 }] })
    giftOffer.take(three(7, null, 9))
    expect(giftOffer.getSnapshot().note).toBe('goneOne')
  })
})

describe('with a discount code', () => {
  const coded = (dropped = 0) => answer({ options: [], units: [], with_code: true, dropped })
  it('says the gifts left, explains instead of offering, and offers again without the code', () => {
    giftOffer.take(answer({ units: [unit(1, 7)] }))
    giftOffer.take(coded(1))
    expect(giftOffer.getSnapshot()).toMatchObject({ note: 'code', open: false, gift: { with_code: true, options: [] } })
    giftOffer.take(coded())
    expect(giftOffer.getSnapshot().note).toBe('code')
    giftOffer.open()
    expect(giftOffer.getSnapshot().open).toBe(true)
    giftOffer.close()
    giftOffer.take(answer())
    expect(giftOffer.getSnapshot()).toMatchObject({ note: null, open: false, gift: { with_code: false, units: [{ chosen: null }] } })
  })
  it('explains after an add, once, and that does not silence the offer itself', () => {
    giftOffer.take(coded(), true)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, note: null })
    giftOffer.close()
    giftOffer.take(coded(), true)
    expect(giftOffer.getSnapshot().open).toBe(false)
    giftOffer.take(answer(), true)
    expect(giftOffer.getSnapshot().open).toBe(true)
  })
  it('a choice core answers with the code leaves the note', async () => {
    giftOffer.take(answer())
    put.mockResolvedValue({ data: coded(1) })
    await giftOffer.choose([{ item_id: 5, unit: 1, product_id: 7 }])
    expect(giftOffer.getSnapshot()).toMatchObject({ note: 'code', open: false })
  })
})

describe('a core of the release before', () => {
  const old = (over = {}) => ({ data: { gift: { options: [{ id: 7, title: { en: 'Rose' } }], chosen: null, blocked: null, gone: false, title: {}, policy: {}, ...over } } })
  it('is one watch, and is asked its own way, from a kept copy too', async () => {
    giftOffer.take(old(), true)
    expect(giftOffer.getSnapshot()).toMatchObject({ open: true, gift: { each: false, units: [{ of: 1, chosen: null }] } })
    giftOffer.__reset()
    expect(giftOffer.getSnapshot().gift.each).toBe(false)
    put.mockResolvedValue({ data: old({ chosen: 7 }) })
    await giftOffer.choose([{ item_id: 0, unit: 1, product_id: 7 }])
    expect(put.mock.calls[0][1]).toEqual({ product_id: 7 })
    expect(giftOffer.getSnapshot().gift.units[0].chosen).toBe(7)
    put.mockResolvedValue({ data: old() })
    await giftOffer.remove({ item_id: 0, unit: 1 })
    expect(put.mock.calls[1][1]).toEqual({ product_id: null })
  })
})
