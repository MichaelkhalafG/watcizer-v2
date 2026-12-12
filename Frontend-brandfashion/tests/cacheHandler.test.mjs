import { createRequire } from 'node:module'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'

// THE PAGE CACHE (2026-11-28, Michael's M3): cache-handler.js, the only place a rendered page is kept. A TWIN. What it
// keeps, for how long, and what drops it - with a clock and core's stamp in the test's hands. The same rules are proven
// on a production build against a scratch core (checkpoints/2026-11-28_day/m3/).

const require = createRequire(import.meta.url)
const Handler = require('../cache-handler.js')
const { state, entries, MAX_AGE_MS, STAMP_EVERY_MS, SEASON_UNKNOWN_GLOBAL, UNKNOWN_WINDOW_MS, UNKNOWN_MAX_AGE_MS, STALE_IF_ERROR_MS, FAILING_WINDOW_MS, CORE_FAILED_GLOBAL } =
  Handler.__test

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
  state.stampFailedAt = -Infinity
  delete globalThis[SEASON_UNKNOWN_GLOBAL]
  delete globalThis[CORE_FAILED_GLOBAL]
})
afterEach(() => {
  entries.clear()
  delete globalThis[SEASON_UNKNOWN_GLOBAL]
  delete globalThis[CORE_FAILED_GLOBAL]
})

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

  it('asks core one request at a time, keeps the last answer when core is down, and serves past five minutes only as stale-if-error', async () => {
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
    // Michael's 1(b), 6 Dec: past five minutes while core is DOWN the page is still served - as STALE, so Next renders a
    // fresh one behind - until it is 30 minutes old (it used to go at five minutes here too)
    clock += MAX_AGE_MS
    const stale = await h.get(key('/en/product/a'))
    expect(stale).not.toBeNull()
    expect(clock - stale.lastModified).toBeGreaterThanOrEqual(MAX_AGE_MS)
    clock += STALE_IF_ERROR_MS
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

  it('keeps a page rendered without knowing the season for seconds, not five minutes (2026-12-05)', async () => {
    const h = new Handler({})
    // a start: the render asked core for the season, got no answer in time, and says so; the store's own stamp request
    // is then answered, so the page would have been kept as good under that stamp
    globalThis[SEASON_UNKNOWN_GLOBAL] = clock
    await h.set(key('/en'), page(), ctx)
    clock += UNKNOWN_MAX_AGE_MS - 1
    expect(await h.get(key('/en'))).not.toBeNull()
    clock += 1
    expect(await h.get(key('/en'))).toBeNull()
    // a page stored once the window has passed is kept as always
    clock += UNKNOWN_WINDOW_MS
    await h.set(key('/en'), page(), ctx)
    clock += MAX_AGE_MS - 1
    expect(await h.get(key('/en'))).not.toBeNull()
    // and a route handler's answer is never shortened
    globalThis[SEASON_UNKNOWN_GLOBAL] = clock
    await h.set('/llms.txt', { kind: 'APP_ROUTE', body: Buffer.from('x'), status: 200, headers: {} }, { revalidate: 3600 })
    clock += UNKNOWN_MAX_AGE_MS + 1
    expect(await h.get('/llms.txt')).not.toBeNull()
  })

  it('drops entries by tag', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), { ...ctx, tags: ['product-a'] })
    await h.revalidateTag('product-a')
    expect(await h.get(key('/en/product/a'))).toBeNull()
  })
})

describe('how much it holds (2026-12-03)', () => {
  it('drops what is past its age on every store, not only when it is asked for again', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/old'), page(), ctx)
    // a page's age on the shelf is the stale-if-error reserve's (30 minutes, 6 Dec), inside the same caps
    clock += STALE_IF_ERROR_MS
    await h.set(key('/en/product/new'), page(), ctx)
    expect([...entries.keys()]).toEqual([key('/en/product/new')])
  })

  it('holds at most MAX_BYTES (150 MB): the oldest pages go first', async () => {
    const { MAX_BYTES, sizeOf } = Handler.__test
    expect(MAX_BYTES).toBe(150 * 1024 * 1024)
    const h = new Handler({})
    const html = 'x'.repeat(20 * 1024 * 1024) // one string, counted for every page that names it
    for (let i = 1; i <= 8; i++) await h.set(key(`/en/product/p${i}`), page({ html }), ctx)
    expect(sizeOf(page({ html }))).toBeGreaterThan(20 * 1024 * 1024)
    // 8 x 20 MB is over 150 MB: the first one stored went, the last seven stay
    expect([...entries.keys()]).toEqual([2, 3, 4, 5, 6, 7, 8].map((i) => key(`/en/product/p${i}`)))
    expect(await h.get(key('/en/product/p1'))).toBeNull()
    expect((await h.get(key('/en/product/p8')))?.value?.html.length).toBe(html.length)
  })

  it('counts the HTML in UTF-8 and the RSC data and segments in bytes', () => {
    const { sizeOf } = Handler.__test
    const base = sizeOf({ kind: 'APP_PAGE' })
    expect(sizeOf({ kind: 'APP_PAGE', html: 'ساعة' }) - base).toBe(8)
    expect(sizeOf({ kind: 'APP_PAGE', rscData: Buffer.alloc(100), segmentData: new Map([['/a', Buffer.alloc(50)]]) }) - base).toBe(150)
    expect(sizeOf({ kind: 'APP_ROUTE', body: Buffer.alloc(10) }) - base).toBe(10)
  })

  it('still holds at most MAX_ENTRIES pages', async () => {
    const { MAX_ENTRIES } = Handler.__test
    const h = new Handler({})
    for (let i = 0; i < MAX_ENTRIES + 5; i++) await h.set(key(`/en/product/c${i}`), page(), ctx)
    expect(entries.size).toBe(MAX_ENTRIES)
    expect(entries.has(key('/en/product/c0'))).toBe(false)
  })
})

describe('while core fails: stale-if-error (Michael, 6 Dec: up to 30 minutes)', () => {
  it('never serves the reserve while core is healthy: past five minutes and after a stamp change, a miss as before', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), ctx)
    clock += MAX_AGE_MS
    expect(await h.get(key('/en/product/a'))).toBeNull()
    await h.set(key('/en/product/b'), page(), ctx)
    stamp = 'stamp-2'
    clock += STAMP_EVERY_MS
    expect(await h.get(key('/en/product/b'))).toBeNull()
    expect(STALE_IF_ERROR_MS).toBe(30 * 60 * 1000)
  })

  it('serves a superseded page as STALE while core reads fail, and drops it to a miss once core is healthy again', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page({ html: 'OLD' }), ctx)
    stamp = 'stamp-2' // a dashboard write moved the stamp ...
    clock += STAMP_EVERY_MS
    globalThis[CORE_FAILED_GLOBAL] = clock // ... and core's reads are failing now
    const got = await h.get(key('/en/product/a'))
    expect(got?.value?.html).toBe('OLD')
    expect(clock - got.lastModified).toBeGreaterThanOrEqual(MAX_AGE_MS) // stale: Next renders a fresh one behind
    clock += FAILING_WINDOW_MS // no failure for a minute: healthy
    expect(await h.get(key('/en/product/a'))).toBeNull()
  })

  it('serves an expired page while the stamp request fails, up to 30 minutes old and not one second more', async () => {
    const h = new Handler({})
    await h.set(key('/ar'), page(), ctx)
    const at = clock
    state.fetchStamp = async () => null // core does not answer
    clock = at + STALE_IF_ERROR_MS - 1
    expect(await h.get(key('/ar'))).not.toBeNull()
    clock = at + STALE_IF_ERROR_MS
    expect(await h.get(key('/ar'))).toBeNull()
    expect(entries.has(key('/ar'))).toBe(false)
  })

  it('keeps the reserve inside the caps until 30 minutes, then lets it go', async () => {
    const h = new Handler({})
    await h.set(key('/en/product/a'), page(), ctx)
    clock += 10 * 60 * 1000
    await h.set(key('/en/product/b'), page(), ctx)
    expect(entries.has(key('/en/product/a'))).toBe(true) // ten minutes old: the reserve
    clock += 20 * 60 * 1000
    await h.set(key('/en/product/c'), page(), ctx)
    expect(entries.has(key('/en/product/a'))).toBe(false) // thirty: gone
    expect(entries.has(key('/en/product/b'))).toBe(true)
  })
})
