import { describe, expect, it, vi } from 'vitest'

// THE GIFT SHEET FOLLOWS THE SHOP'S OWN CART STORE (29 Dec 2026): it opens after an add, and never from a cart that is only
// read or put right at the checkout. Each shop has its own cart store, so this runs against the real one. A TWIN.
const box = new Map()
const storage = { getItem: (k) => box.get(k) ?? null, setItem: (k, v) => box.set(k, String(v)), removeItem: (k) => box.delete(k) }
vi.stubGlobal('window', globalThis)
vi.stubGlobal('localStorage', storage)
vi.stubGlobal('sessionStorage', storage)

const cart = {
  data: {
    id: 1, items: [{ id: 5, quantity: 1, unit_price: 5000, line_total: 5000, bucket: 'Express', product: { id: 3 }, variant: null }], totals: {}, blocked: 0,
    gift: { options: [{ id: 7, title: { en: 'Rose', ar: 'Rose' } }], chosen: null, blocked: null, gone: false, title: { en: 'Choose', ar: 'Choose' }, policy: { en: 'P', ar: 'P' } },
  },
}
const reply = async () => ({ status: 200, data: cart })
vi.mock('../src/Context/api', () => ({ default: { request: () => reply(), get: () => reply(), post: () => reply(), patch: () => reply(), put: () => reply(), delete: () => reply() } }))
vi.mock('../src/scripts/pixels', () => ({ trackAddToCart: () => {}, trackRemoveFromCart: () => {} }))
const { cartStore } = await import('../src/Store/cartStore.js')
const { giftOffer } = await import('../src/lib/giftOffer.js')

describe('the gift sheet and the cart store', () => {
  it('a cart that is read shows the offer and opens nothing', async () => {
    await cartStore.fetchCart()
    expect(giftOffer.getSnapshot()).toMatchObject({ open: false, gift: { units: [{ chosen: null }] } })
  })
  it('the checkout putting the cart right opens nothing', async () => {
    await cartStore.reconcile()
    expect(giftOffer.getSnapshot().open).toBe(false)
  })
  it('an add opens it', async () => {
    await cartStore.addItem({ product_id: 3, quantity: 1, piece_price: 5000, type_stock: 'Express' })
    expect(giftOffer.getSnapshot().open).toBe(true)
  })
})
