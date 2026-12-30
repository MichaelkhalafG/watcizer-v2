import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('../src/Context/api', () => ({ default: { get: (...a) => get(...a), request: (...a) => get(...a), post: vi.fn(), delete: vi.fn(), put: vi.fn() } }))
vi.mock('../src/scripts/pixels', () => ({ trackAddToCart: vi.fn(), trackRemoveFromCart: vi.fn() }))
const { checkoutView } = await import('../src/lib/cartRead.js')

// WHAT THE CHECKOUT MAY SAY ABOUT A CART WITHOUT LINES (29 Dec 2026). A TWIN; each shop's own cart store is under it.
const line = { id: 5, quantity: 1, unit_price: 100, line_total: 100, bucket: 'Express', product: { id: 9, title: { en: 'A', ar: 'أ' } }, variant: null, available: 3, problem: null }
const answer = (items) => ({ status: 200, data: { data: { id: 1, items, totals: { subtotal: 100 } } } })
const refused = (status) => Promise.reject({ response: { status, data: {} } })
let store
const view = () => checkoutView(store.getSnapshot().cart_item.length, store.getExtraSnapshot().read)

beforeEach(async () => {
  get.mockReset()
  const bag = () => { const m = {}; return { getItem: (k) => m[k] ?? null, setItem: (k, v) => { m[k] = String(v) }, removeItem: (k) => { delete m[k] } } }
  vi.stubGlobal('window', { addEventListener() {}, location: { href: 'http://localhost/' } })
  vi.stubGlobal('sessionStorage', bag())
  vi.stubGlobal('localStorage', bag())
  vi.resetModules()
  store = (await import('../src/Store/cartStore.js')).cartStore
})

describe('the checkout without cart lines', () => {
  it('is loading until core has answered, on the server too', () => {
    expect(view()).toBe('loading')
    expect(checkoutView(0, store.getExtraServerSnapshot().read)).toBe('loading')
  })
  it('is empty only after core said so', async () => {
    get.mockResolvedValue(answer([]))
    await store.fetchCart()
    expect(view()).toBe('empty')
  })
  it('shows the form when the lines are here', async () => {
    get.mockResolvedValue(answer([line]))
    await store.fetchCart()
    expect(view()).toBe('form')
  })
  it.each([429, 500, 503, undefined])('says it could not load on %s, loads again on the button, then shows the form', async (status) => {
    get.mockImplementationOnce(() => (status ? refused(status) : Promise.reject(new Error('Network Error'))))
    await store.fetchCart()
    expect(view()).toBe('failed')
    get.mockResolvedValue(answer([line]))
    const again = store.fetchCart()
    expect(view()).toBe('loading')
    await again
    expect(view()).toBe('form')
  })
  it('a later read that fails takes nothing back', async () => {
    get.mockResolvedValueOnce(answer([line]))
    await store.fetchCart()
    get.mockImplementationOnce(() => refused(500))
    await store.fetchCart()
    expect(view()).toBe('form')
  })
  it('after an order the cart is empty, never "could not load"', async () => {
    get.mockImplementationOnce(() => refused(500))
    await store.fetchCart()
    store.clearCart()
    expect(view()).toBe('empty')
  })
})

describe('the checkout while the confirmation page of a placed order opens', () => {
  it('never says the cart is empty, and never hides a form that has lines', () => {
    expect(checkoutView(0, 'read', true)).toBe('placed')
    expect(checkoutView(0, 'failed', true)).toBe('placed')
    expect(checkoutView(2, 'read', true)).toBe('form')
    expect(checkoutView(0, 'read', false)).toBe('empty')
    expect(checkoutView(0, 'read')).toBe('empty')
  })
})
