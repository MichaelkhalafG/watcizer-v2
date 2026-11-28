import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

// The analytics events (2026-10-22): what each helper hands GA4 (gtag) and the Meta pixel (fbq), that a purchase is
// reported ONCE per order even across a reload, that the card hand-off round-trips, and that a storefront with no id
// configured sends NOTHING. The vendor globals are spies on a stub `window`; localStorage is a Map. The module is
// re-imported per test because it reads the ids at import.
//
// TikTok (2026-11-14): the pixel is removed from both shops. A `ttq` spy stays on the stub window and a TikTok key
// stays in the stubbed environment — the one an hPanel may still carry — so every test below also proves that
// nothing is ever handed to TikTok, whatever the environment says.

const store = new Map()
const localStorageStub = {
  getItem: (k) => (store.has(k) ? store.get(k) : null),
  setItem: (k, v) => store.set(k, String(v)),
  removeItem: (k) => store.delete(k),
}
Object.defineProperty(globalThis, 'localStorage', { value: localStorageStub, configurable: true, writable: true })

// the last key is a LEFTOVER: no code reads it any more (2026-11-14)
const ids = { NEXT_PUBLIC_GA4_MEASUREMENT_ID: 'G-TEST12345', NEXT_PUBLIC_META_PIXEL_ID: '1614877760150035', NEXT_PUBLIC_TIKTOK_PIXEL_ID: 'CTEST000ABC' }

async function load(env = ids) {
  vi.resetModules()
  for (const k of Object.keys(ids)) vi.stubEnv(k, env[k] ?? '')
  const gtag = vi.fn()
  const fbq = vi.fn()
  const track = vi.fn()
  globalThis.window = { gtag, fbq, ttq: { track } }
  const px = await import('../src/scripts/pixels')
  return { px, gtag, fbq, track }
}

beforeEach(() => store.clear())
afterEach(() => {
  vi.unstubAllEnvs()
  vi.useRealTimers()
  delete globalThis.window
})

describe('each helper hands every platform its native event, in EGP', () => {
  it('view_item · ViewContent', async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackViewContent({ id: 440, name: 'Tommy Hilfiger 1791631', value: 3090 })
    expect(gtag).toHaveBeenCalledWith('event', 'view_item', {
      currency: 'EGP',
      value: 3090,
      items: [{ item_id: '440', item_name: 'Tommy Hilfiger 1791631', price: 3090, quantity: 1 }],
    })
    expect(fbq).toHaveBeenCalledWith('track', 'ViewContent', expect.objectContaining({ content_ids: ['440'], value: 3090, currency: 'EGP' }))
    expect(track).not.toHaveBeenCalled()
  })

  it('add_to_cart · AddToCart carries the value of THIS action and the unit price', async () => {
    const { px, gtag, fbq } = await load()
    px.trackAddToCart({ id: 440, name: 'Tommy', value: 6180, quantity: 2 })
    expect(gtag).toHaveBeenCalledWith('event', 'add_to_cart', { currency: 'EGP', value: 6180, items: [{ item_id: '440', item_name: 'Tommy', price: 3090, quantity: 2 }] })
    expect(fbq).toHaveBeenCalledWith('track', 'AddToCart', expect.objectContaining({ contents: [{ id: '440', quantity: 2 }], value: 6180 }))
  })

  it('remove_from_cart is GA4 only', async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackRemoveFromCart({ id: 440, value: 3090, quantity: 1 })
    expect(gtag).toHaveBeenCalledWith('event', 'remove_from_cart', { currency: 'EGP', value: 3090, items: [{ item_id: '440', price: 3090, quantity: 1 }] })
    expect(fbq).not.toHaveBeenCalled()
    expect(track).not.toHaveBeenCalled()
  })

  it('view_cart is GA4 only', async () => {
    const { px, gtag, fbq } = await load()
    px.trackViewCart({ value: 4000, contents: [{ id: 1, name: 'A', quantity: 1, price: 1000 }, { id: 2, name: 'B', quantity: 3, price: 1000 }] })
    expect(gtag).toHaveBeenCalledWith('event', 'view_cart', expect.objectContaining({ value: 4000, items: [expect.objectContaining({ item_id: '1' }), expect.objectContaining({ item_id: '2', quantity: 3 })] }))
    expect(fbq).not.toHaveBeenCalled()
  })

  it('begin_checkout · InitiateCheckout', async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackInitiateCheckout({ value: 4000, contents: [{ id: 1, name: 'A', quantity: 1, price: 1000 }, { id: 2, name: 'B', quantity: 3, price: 1000 }] })
    expect(gtag).toHaveBeenCalledWith('event', 'begin_checkout', expect.objectContaining({ currency: 'EGP', value: 4000 }))
    expect(fbq).toHaveBeenCalledWith('track', 'InitiateCheckout', expect.objectContaining({ num_items: 4, value: 4000 }))
    expect(track).not.toHaveBeenCalled()
  })

  it('view_item_list: the first 50, in order, with their index', async () => {
    const { px, gtag } = await load()
    const contents = Array.from({ length: 60 }, (_, i) => ({ id: i + 1, name: `P${i + 1}`, price: 100 + i }))
    px.trackViewItemList({ listId: '/listing?brand=rolex', listName: 'Rolex', contents })
    const [, name, params] = gtag.mock.calls[0]
    expect(name).toBe('view_item_list')
    expect(params.item_list_id).toBe('/listing?brand=rolex')
    expect(params.item_list_name).toBe('Rolex')
    expect(params.items).toHaveLength(50)
    expect(params.items[0]).toEqual({ item_id: '1', item_name: 'P1', price: 100, quantity: 1, index: 0 })
    expect(params.items[49].index).toBe(49)
  })
})

describe('purchase: once per order, the same id as the server event', () => {
  const order = { orderNumber: 'WZ-2026-000123', value: 3090, shipping: 60, contents: [{ id: 440, name: 'Tommy', quantity: 1, price: 3090 }] }

  it('GA4 gets transaction_id, value, shipping and the items; Meta gets the event id; TikTok gets nothing', async () => {
    const { px, gtag, fbq, track } = await load()
    expect(px.trackPurchase(order)).toBe(true)
    expect(gtag).toHaveBeenCalledWith('event', 'purchase', {
      transaction_id: 'WZ-2026-000123',
      currency: 'EGP',
      value: 3090,
      shipping: 60,
      items: [{ item_id: '440', item_name: 'Tommy', price: 3090, quantity: 1 }],
    })
    expect(fbq).toHaveBeenCalledWith('track', 'Purchase', expect.objectContaining({ value: 3090, currency: 'EGP', num_items: 1 }), { eventID: 'purchase-WZ-2026-000123' })
    expect(track).not.toHaveBeenCalled()
    expect(px.purchaseEventId('WZ-2026-000123')).toBe('purchase-WZ-2026-000123')
  })

  it('a second call for the same order sends nothing', async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackPurchase(order)
    expect(px.trackPurchase(order)).toBe(false)
    expect(gtag).toHaveBeenCalledTimes(1)
    expect(fbq).toHaveBeenCalledTimes(1)
    expect(track).not.toHaveBeenCalled()
  })

  it('a reload (a fresh module, the same storage) still sends nothing', async () => {
    const first = await load()
    first.px.trackPurchase(order)
    expect(JSON.parse(store.get('wz_fb_purchased'))).toContain('WZ-2026-000123')
    const again = await load() // the in-memory Set is gone; localStorage is not
    expect(again.px.trackPurchase(order)).toBe(false)
    expect(again.gtag).not.toHaveBeenCalled()
    expect(again.fbq).not.toHaveBeenCalled()
  })
})

describe('purchase: a pick-up-in-store order says so (click & collect, 2026-11-14)', () => {
  const pickupOrder = { orderNumber: 'WZ-2026-000125', value: 1290, shipping: 0, contents: [{ id: 25694, name: 'Wallet', quantity: 1, price: 1290 }], pickup: true }

  it("Meta's delivery_category is in_store and GA4's shipping_tier is pickup — the same event id as the server's", async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackPurchase(pickupOrder)
    expect(fbq).toHaveBeenCalledWith('track', 'Purchase', expect.objectContaining({ delivery_category: 'in_store', value: 1290 }), { eventID: 'purchase-WZ-2026-000125' })
    expect(gtag).toHaveBeenCalledWith('event', 'purchase', expect.objectContaining({ transaction_id: 'WZ-2026-000125', shipping: 0, shipping_tier: 'pickup' }))
    expect(track).not.toHaveBeenCalled()
  })

  it('a delivery order carries neither field', async () => {
    const { px, gtag, fbq } = await load()
    px.trackPurchase({ ...pickupOrder, orderNumber: 'WZ-2026-000126', pickup: false })
    expect(fbq.mock.calls[0][2]).not.toHaveProperty('delivery_category')
    expect(gtag.mock.calls[0][2]).not.toHaveProperty('shipping_tier')
  })

  it('the card hand-off keeps the pickup mark for the landing', async () => {
    const { px } = await load()
    px.savePendingPurchase({ ...pickupOrder, orderNumber: 'WZ-2026-000127' })
    expect(px.takePendingPurchase()).toMatchObject({ orderNumber: 'WZ-2026-000127', pickup: true })
  })
})

describe('the card hand-off', () => {
  it('what Checkout saves, the landing takes — once', async () => {
    const { px } = await load()
    px.savePendingPurchase({ orderNumber: 'WZ-2026-000124', value: 3090.004, shipping: 60, contents: [{ id: 440, name: 'Tommy', quantity: 1, price: 3090 }] })
    const taken = px.takePendingPurchase()
    expect(taken).toMatchObject({ orderNumber: 'WZ-2026-000124', value: 3090, shipping: 60 })
    expect(taken.contents).toHaveLength(1)
    expect(px.takePendingPurchase()).toBeNull()
  })

  it('nothing saved, nothing taken; a broken record is nothing', async () => {
    const { px } = await load()
    expect(px.takePendingPurchase()).toBeNull()
    store.set('wz_pending_purchase', '{not json')
    expect(px.takePendingPurchase()).toBeNull()
    expect(store.has('wz_pending_purchase')).toBe(false)
  })
})

describe('a vendor global that is not there yet', () => {
  it('is waited for, then called; a platform with no id is never waited for', async () => {
    vi.useFakeTimers()
    const { px, fbq, track } = await load()
    const gtag = vi.fn()
    delete globalThis.window.gtag
    px.trackViewContent({ id: 1, name: 'A', value: 10 })
    expect(fbq).toHaveBeenCalledTimes(1)
    expect(track).not.toHaveBeenCalled()
    expect(gtag).not.toHaveBeenCalled()
    vi.advanceTimersByTime(600)
    globalThis.window.gtag = gtag
    vi.advanceTimersByTime(300)
    expect(gtag).toHaveBeenCalledWith('event', 'view_item', expect.objectContaining({ value: 10 }))
  })
})

describe('a storefront with NO id configured (Brand Fashion today)', () => {
  it('sends nothing to anyone, and never queues a retry', async () => {
    vi.useFakeTimers()
    const { px, gtag, fbq, track } = await load({})
    px.trackViewContent({ id: 1, name: 'A', value: 10 })
    px.trackAddToCart({ id: 1, name: 'A', value: 10 })
    px.trackViewCart({ value: 10, contents: [{ id: 1, quantity: 1, price: 10 }] })
    px.trackInitiateCheckout({ value: 10, contents: [{ id: 1, quantity: 1, price: 10 }] })
    px.trackViewItemList({ listId: 'x', contents: [{ id: 1, name: 'A', price: 10 }] })
    px.trackPurchase({ orderNumber: 'BF-1', value: 10, contents: [{ id: 1, quantity: 1, price: 10 }] })
    vi.advanceTimersByTime(20000)
    expect(gtag).not.toHaveBeenCalled()
    expect(fbq).not.toHaveBeenCalled()
    expect(track).not.toHaveBeenCalled()
    expect(vi.getTimerCount()).toBe(0)
  })
})

describe('no TikTok anywhere (2026-11-14)', () => {
  it('the wheel events and every e-commerce helper reach Meta and GA4 only', async () => {
    const { px, gtag, fbq, track } = await load()
    px.trackViewContent({ id: 1, name: 'A', value: 10 })
    px.trackAddToCart({ id: 1, name: 'A', value: 10 })
    px.trackInitiateCheckout({ value: 10, contents: [{ id: 1, quantity: 1, price: 10 }] })
    px.trackPurchase({ orderNumber: 'WZ-9', value: 10, contents: [{ id: 1, quantity: 1, price: 10 }] })
    px.trackSpin({ campaign: 'round-1' })
    px.trackCouponWon({ code: 'SPIN-AAAA-BBBB', prize: 'Free shipping', campaign: 'round-1' })
    expect(fbq).toHaveBeenCalledWith('trackCustom', 'Spin', { campaign: 'round-1' })
    expect(gtag).toHaveBeenCalledWith('event', 'coupon_won', expect.objectContaining({ coupon: 'SPIN-AAAA-BBBB' }))
    expect(track).not.toHaveBeenCalled()
  })

  it('the pixel bootstrap, the helpers and the env reader name no TikTok', async () => {
    const { readFileSync } = await import('node:fs')
    const hits = []
    for (const f of ['../app/analytics.jsx', '../src/scripts/pixels.js', '../src/lib/env.js']) {
      const src = readFileSync(new URL(f, import.meta.url), 'utf8')
      // the comments that record the removal say "TikTok"; code would say ttq, the env key or the vendor's host
      for (const needle of ['ttq', 'TIKTOK_PIXEL_ID =', 'process.env.NEXT_PUBLIC_TIKTOK', 'analytics.tiktok.com', 'TiktokAnalyticsObject']) {
        if (src.includes(needle)) hits.push(`${f}: ${needle}`)
      }
    }
    expect(hits).toEqual([])
  })
})

describe("TikTok's two browser moments go to core as one beacon each, Watchizer only (2026-11-28, M2)", () => {
  // the shop's code and the API base are read at import: load() with them stubbed, a sendBeacon spy on navigator
  async function loadShop(code, { beacon = true } = {}) {
    vi.stubEnv('NEXT_PUBLIC_STOREFRONT_CODE', code)
    vi.stubEnv('NEXT_PUBLIC_API_BASE', 'https://api.example.test/api')
    const sendBeacon = vi.fn(() => beacon)
    const fetchSpy = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })))
    vi.stubGlobal('navigator', { sendBeacon })
    vi.stubGlobal('fetch', fetchSpy)
    const loaded = await load()
    globalThis.window.location = { pathname: '/ar/product/some-watch' }
    globalThis.window.localStorage = localStorageStub // ttclid.js reads window.localStorage
    return { ...loaded, sendBeacon, fetchSpy }
  }
  afterEach(() => vi.unstubAllGlobals())
  const sent = (spy, i = 0) => ({ url: spy.mock.calls[i][0], body: JSON.parse(spy.mock.calls[i][1]) })

  it('ViewContent: the product id and the path, never the value; nothing for an offer', async () => {
    const { px, sendBeacon, fetchSpy, track } = await loadShop('watchizer')
    px.trackViewContent({ id: 77, name: 'A', value: 10, productId: 77 })
    px.trackViewContent({ id: 5, name: 'An offer', value: 10 })
    expect(sendBeacon).toHaveBeenCalledTimes(1)
    expect(sent(sendBeacon)).toEqual({ url: 'https://api.example.test/api/v2/watchizer/events', body: { event: 'ViewContent', product_id: 77, path: '/ar/product/some-watch' } })
    expect(typeof sendBeacon.mock.calls[0][1]).toBe('string') // a string: text/plain, no preflight
    expect(fetchSpy).not.toHaveBeenCalled()
    expect(track).not.toHaveBeenCalled()
  })

  it('InitiateCheckout: the catalogue lines, within core limits, with the click id the landing kept', async () => {
    const { px, sendBeacon } = await loadShop('watchizer')
    store.set('wz_ttclid', JSON.stringify({ id: 'E.C.P.abc123-XYZ_9', at: Date.now() }))
    const lines = [{ product_id: 7, quantity: 2 }, { product_id: null, quantity: 1 }, { product_id: 8, quantity: 40 }]
    px.trackInitiateCheckout({ value: 10, contents: [{ id: 7, quantity: 2, price: 5 }], lines })
    expect(sent(sendBeacon).body).toEqual({ event: 'InitiateCheckout', lines: [{ product_id: 7, quantity: 2 }, { product_id: 8, quantity: 10 }], ttclid: 'E.C.P.abc123-XYZ_9', path: '/ar/product/some-watch' })
    px.trackInitiateCheckout({ value: 10, contents: [] })
    expect(sendBeacon).toHaveBeenCalledTimes(1) // no lines: no beacon
  })

  it('falls back to a keepalive fetch, never awaited, and never throws', async () => {
    const { px, sendBeacon, fetchSpy } = await loadShop('watchizer', { beacon: false })
    expect(px.trackViewContent({ id: 3, name: 'A', value: 1, productId: 3 })).toBeUndefined()
    expect(sendBeacon).toHaveBeenCalledTimes(1)
    expect(fetchSpy).toHaveBeenCalledWith('https://api.example.test/api/v2/watchizer/events', expect.objectContaining({ method: 'POST', keepalive: true, credentials: 'omit' }))
    fetchSpy.mockImplementation(() => { throw new Error('offline') })
    expect(() => px.trackViewContent({ id: 4, name: 'A', value: 1, productId: 4 })).not.toThrow()
  })

  it('sends nothing on Brand Fashion', async () => {
    const { px, sendBeacon, fetchSpy } = await loadShop('brandfashion')
    px.trackViewContent({ id: 77, name: 'A', value: 10, productId: 77 })
    px.trackInitiateCheckout({ value: 10, contents: [], lines: [{ product_id: 7, quantity: 1 }] })
    expect(sendBeacon).not.toHaveBeenCalled()
    expect(fetchSpy).not.toHaveBeenCalled()
  })
})
