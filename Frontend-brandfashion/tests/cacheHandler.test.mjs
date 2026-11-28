import { createRequire } from 'node:module'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'

// THE PAGE CACHE (2026-11-28, Michael's M3): cache-handler.js, the only place a rendered page is kept. A TWIN. What it
// keeps, for how long, and what drops it - with a clock and core's stamp in the test's hands. The same rules are proven
// on a production build against a scratch core (checkpoints/2026-11-28_day/m3/).

const require = createRequire(import.meta.url)
const Handler = require('../cache-handler.js')
const { state, entries, MAX_AGE_MS, STAMP_EVERY_MS } = Handler.__test

const BUILD = '/route-cache/APP_PAGE/0123abcd'
const key = (path) => `${BUILD}/$${path}`
const page = (over = {}) => ({ kind: 'APP_PAGE', html: '<html>', rscData: Buffer.from('x'), headers: {}, status: 200, ...over })
const ctx = { cacheControl: { revalidate: 240 } }

let clock
let stamp
let asked
beforeEach(() => {
  entries.clear()
  clock = 1_000_000
  stamp = 'stamp-1'
  asked = 0
  state.now = () => clock
  state.fetchStamp = async () => {
    asked++
    return stamp
  }
  state.stamp = null
  state.askedAt = -Infinity
  state.inflight = null
})
afterEach(() => entries.clear())

describe('what is kept', () => {
  it('keeps the catalogue pages, each language apart, and nothing else of the shop', async () => {
    const h = new Handler({})
    const kept = ['/en', '/ar', '/en/product/rolex-x', '/ar/product/rolex-x', '/ar/experience/hugo-boss-grand-prix-1513477']
    const never = ['/en/cart', '/ar/cart', '/en/checkout', '/en/account', '/en/login', '/ar/register', '/en/spin', '/en/order-confirmation',
      '/en/listing', '/en/original-watches', '/en/category/watches', '/en/brand/rolex', '/en/product/x/y', '/en/review/abc', '/en/flash-sale', '/foo.txt', '/en/about-us']
    for (const p of [...kept, ...never]) await h.set(key(p), page(), ctx)
    for (const p of kept) expect([p, (await h.get(key(p)))?.value?.html]).toEqual([p, '<html>'])
    for (const p of never) expect([p, await h.get(key(p))]).toEqual([p, null])
    // en and ar are two entries: one never answers for the other
    await h.set(key('/en/product/a'), page({ html: 'EN' }), ctx)
    await h.set(key('/ar/product/a'), page({ html: 'AR' }), ctx)
    expect([(await h.get(key('/en/product/a'))).value.html, (await h.get(key('/ar/product/a'))).value.html]).toEqual(['EN', 'AR'])
  })

  it('never keeps an answer that is not a 200, or one that carries a cookie, or a fetch', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/gone'), page({ status: 404 }), ctx)
    await h.set(key('/en/product/moved'), page({ status: 308 }), ctx)
    await h.set(key('/en/product/c'), page({ headers: { 'Set-Cookie': 'wz-lang=ar' } }), ctx)
    await h.set('fetch-key', { kind: 'FETCH', data: {} }, ctx)
    for (const k of [key('/en/product/gone'), key('/en/product/moved'), key('/en/product/c'), 'fetch-key']) expect(await h.get(k)).toBeNull()
  })

  it('keeps the root route handlers Next always kept, for their own revalidate, without the stamp', async () => {
    const h = new Handler({})
    await h.set('/feeds/products.json', { kind: 'APP_ROUTE', body: 'feed', status: 200, headers: {} }, { cacheControl: { revalidate: 600 } })
    await h.set('/sitemaps/en.xml', { kind: 'APP_ROUTE', body: 'x', status: 200, headers: {} }, { cacheControl: { revalidate: 600 } })
    expect((await h.get('/feeds/products.json')).value.body).toBe('feed')
    expect(await h.get('/sitemaps/en.xml')).toBeNull()
    stamp = 'stamp-2'
    clock += 599 * 1000
    expect((await h.get('/feeds/products.json')).value.body).toBe('feed')
    clock += 2000
    expect(await h.get('/feeds/products.json')).toBeNull()
  })
})

describe('how long', () => {
  it('never serves a page older than five minutes - the bound on a stale price', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/p'), page(), ctx)
    const at = clock
    clock = at + MAX_AGE_MS - 1
    expect(await h.get(key('/en/product/p'))).not.toBeNull()
    clock = at + MAX_AGE_MS
    expect(await h.get(key('/en/product/p'))).toBeNull()
    expect(MAX_AGE_MS).toBe(300 * 1000)
  })
})

describe('what drops it', () => {
  it("drops every page at once when core's stamp changes - a dashboard edit - asked at most every ten seconds", async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), ctx)
    await h.set(key('/ar'), page(), ctx)
    expect(asked).toBe(1)
    expect(await h.get(key('/en/product/a'))).not.toBeNull()
    stamp = 'stamp-2' // core flushed: a product was edited
    clock += STAMP_EVERY_MS - 1
    expect(await h.get(key('/en/product/a'))).not.toBeNull() // not asked again yet
    expect(asked).toBe(1)
    clock += 1
    expect(await h.get(key('/en/product/a'))).toBeNull() // asked, changed: dropped
    expect(await h.get(key('/ar'))).toBeNull() // and every other page with it
    expect(asked).toBe(2)
  })

  it('asks core one request at a time, and keeps the last answer (and the five-minute bound) when core is down', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), ctx)
    clock += STAMP_EVERY_MS
    let release
    state.fetchStamp = () => {
      asked++
      return new Promise((r) => (release = r))
    }
    const lookups = [h.get(key('/en/product/a')), h.get(key('/en/product/a')), h.get(key('/en/product/a'))]
    await new Promise((r) => setTimeout(r, 0)) // the one request is under way
    release(null) // core did not answer
    const got = await Promise.all(lookups)
    expect(asked).toBe(2)
    expect(got.every((g) => g !== null)).toBe(true)
    state.fetchStamp = async () => {
      throw new Error('down')
    }
    clock += STAMP_EVERY_MS
    expect(await h.get(key('/en/product/a'))).not.toBeNull()
    clock += MAX_AGE_MS
    expect(await h.get(key('/en/product/a'))).toBeNull()
  })

  it('drops a page stored before core ever answered, as soon as core does', async () => {
    const h = new Handler({})
    state.fetchStamp = async () => null // core busy: the first request timed out
    await h.set(key('/en/product/a'), page(), ctx)
    expect(await h.get(key('/en/product/a'))).not.toBeNull()
    state.fetchStamp = async () => 'stamp-9'
    clock += STAMP_EVERY_MS
    expect(await h.get(key('/en/product/a'))).toBeNull()
  })

  it('drops entries by tag', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), { ...ctx, tags: ['product-a'] })
    await h.revalidateTag('product-a')
    expect(await h.get(key('/en/product/a'))).toBeNull()
  })
})
