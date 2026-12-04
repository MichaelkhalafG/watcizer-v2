import { createRequire } from 'node:module'
import { afterEach, beforeAll, expect, it, vi } from 'vitest'
import { NextRequest } from 'next/server'
import { FIXED_REDIRECTS, withQuery } from '../src/lib/fixedRedirects.js'
import { getRelativeURL } from 'next/dist/shared/lib/router/utils/relativize-url.js'

// BRAND FASHION'S FIXED REDIRECTS MOVED INTO THE MIDDLEWARE (2026-11-28, Michael's M4): every 301 and 308 carries a
// Content-Type, and every one answers exactly as next.config.js's redirects() did. The expectations below are the
// answers the 28 Nov build gave BEFORE the move (checkpoints/2026-11-28_day/m4-before.json, a production build against
// a scratch core); the whole list of 402 addresses was compared before and after on the two builds (m4-after.json).
// Brand Fashion only: not a twin.

const require = createRequire(import.meta.url)
let middleware

beforeAll(async () => {
  process.env.LARAVEL_ORIGIN = 'http://core.test'
  process.env.SITE_CANONICAL_HOST = 'www.brandfashionegy.com'
  ;({ middleware } = await import('../middleware.js'))
})

afterEach(() => vi.unstubAllGlobals())

const ask = (path, host = 'www.brandfashionegy.com', headers = {}) =>
  middleware(new NextRequest('https://' + host + path, { headers: { host, ...headers } }))

// the Location a browser gets: Next's router writes a middleware's Location on the request's own host as the path and
// query (server/lib/router-utils/resolve-routes.js, getRelativeURL) - the step a unit test does not run
const sent = (r, path, host = 'www.brandfashionegy.com') => {
  const l = r.headers.get('location')
  return l === null ? null : getRelativeURL(l, 'https://' + host + path)
}

// [asked, status, Location] as the build answered before the move
const BEFORE = [
  ['/listingsearch', 308, '/listing'],
  ['/listingsearch?a=1&b=two', 308, '/listing?a=1&b=two'],
  ['/listingsearch/', 308, '/listing'],
  ['/LISTINGSEARCH', 308, '/listing'],
  ['/AR/LISTINGSEARCH', 308, '/ar/listing'],
  ['/edit-profile', 308, '/account?tab=profile'],
  ['/edit-profile?a=1&b=two', 308, '/account?a=1&b=two&tab=profile'],
  ['/edit-profile?tab=x', 308, '/account?tab=profile'],
  ['/edit-profile?tab=orders&x=1', 308, '/account?tab=profile&x=1'],
  ['/edit-profile?tab=a&tab=b', 308, '/account?tab=profile'],
  ['/ar/order-list?a=1&b=two', 308, '/ar/account?a=1&b=two&tab=orders'],
  ['/wish-list?tab=x', 308, '/account?tab=x'],
  ['/search', 308, '/listing'],
  ['/Search?q=rolex', 308, '/listing?q=rolex'],
  ['/grade/New%20Products.', 308, '/grade/new-arrival'],
  ['/GRADE/NEW%20PRODUCTS.', 308, '/grade/new-arrival'],
  ['/ar/grade/New%20Products./', 308, '/ar/grade/new-arrival'],
  ['/product/rolex-datejust-36-two-tone-white-dial-watch-for-women', 308, '/product/rolex-datejust-36mm-white-dial-two-tone-watch-for-women'],
  ['/ar/product/rolex-sky-dweller-42-black-dial-watch-for-men?tab=x', 308, '/ar/brand/rolex?tab=x'],
  ['/subtypes/audio', 301, '/subtypes/earphones-headphones'],
  ['/SUBTYPES/AUDIO', 301, '/subtypes/earphones-headphones'],
  ['/ar/subtypes/watches?a=1&b=two', 301, '/ar/category/watches?a=1&b=two'],
  ['/subtypes/electronics/', 301, '/category/electronics'],
  ['/listingsearch?q=a+b', 308, '/listing?q=a%20b'],
  ['/listingsearch?q=a%20b', 308, '/listing?q=a%20b'],
  // the one spelling that changed: Next's own URL parsing of a middleware's Location writes an apostrophe in the query
  // as %27 (the same value; the config redirect wrote it raw)
  ["/listingsearch?q=it's", 308, '/listing?q=it%27s'],
  ['/listingsearch?q=%2F%3F%26', 308, '/listing?q=%2F%3F%26'],
  ['/listingsearch?x', 308, '/listing?x='],
  ['/listingsearch?a=1&a=2', 308, '/listing?a=1&a=2'],
  ['/listingsearch?q=(x)*!~', 308, '/listing?q=(x)*!~'],
  ['/api', 308, 'http://core.test/api'],
  ['/api/', 308, 'http://core.test/api'],
  ['/api/catalog/meta/', 308, 'http://core.test/api/catalog/meta'],
  ['/api/catalog/meta?x=1', 308, 'http://core.test/api/catalog/meta?x=1'],
  ['/api/a%20b/c', 308, 'http://core.test/api/a%20b/c'],
  ['/api/A/B?q=%C3%A9', 308, 'http://core.test/api/A/B?q=%C3%A9'],
  ['/API/x', 308, 'http://core.test/api/x'],
  ['/Uploads_Images', 308, 'http://core.test/Uploads_Images'],
  ['/Uploads_Images/Product/x.webp?v=2', 308, 'http://core.test/Uploads_Images/Product/x.webp?v=2'],
  ['/uploads_images/a.webp', 308, 'http://core.test/Uploads_Images/a.webp'],
]

it('answers every fixed redirect as Next did, now with text/html', async () => {
  vi.stubGlobal('fetch', async () => new Response('{}', { status: 404 }))
  for (const [path, status, location] of BEFORE) {
    const r = await ask(path)
    expect([path, r.status, sent(r, path)]).toEqual([path, status, location])
    expect([path, r.headers.get('content-type')]).toEqual([path, 'text/html; charset=utf-8'])
  }
})

it('answers them before the canonical host, as Next did (a relative target stays on the host asked)', async () => {
  vi.stubGlobal('fetch', async () => new Response('{}', { status: 404 }))
  const r = await ask('/listingsearch', 'brandfashionegy.com')
  expect([r.status, sent(r, '/listingsearch', 'brandfashionegy.com')]).toEqual([308, '/listing'])
  // and an RSC request keeps its query in the target, as Next kept it
  const rsc = await ask('/edit-profile?_rsc=abc', 'www.brandfashionegy.com', { RSC: '1' })
  expect([rsc.status, sent(rsc, '/edit-profile?_rsc=abc')]).toEqual([308, '/account?_rsc=abc&tab=profile'])
})

it('leaves everything that was no rule alone', async () => {
  vi.stubGlobal('fetch', async () => new Response('{}', { status: 404 }))
  for (const path of ['/listingsearchx', '/grade/New%20Products', '/subtypes/audio/x', '/ar/api/x', '/subtypes/diver', '/listing']) {
    const r = await ask(path)
    expect([path, r.status === 301 || r.status === 308]).toEqual([path, false])
  }
})

it('holds every rule of the old config and its /ar twin, and the config none', () => {
  expect(require('../next.config.js').redirects).toBeUndefined()
  expect(FIXED_REDIRECTS).toHaveLength(34) // 13 of the old config + 4 added on 2026-12-04, each with its /ar twin
  for (let i = 0; i < FIXED_REDIRECTS.length; i += 2) {
    const [en, ar] = [FIXED_REDIRECTS[i], FIXED_REDIRECTS[i + 1]]
    expect([ar.source, ar.destination, ar.status]).toEqual([`/ar${en.source}`, `/ar${en.destination}`, en.status])
  }
  expect(withQuery('/account?tab=profile', '?tab=orders&x=1')).toBe('/account?tab=profile&x=1')
})
