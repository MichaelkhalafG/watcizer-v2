import { existsSync } from 'node:fs'
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { NextRequest } from 'next/server'
import { askedKey, lastAsked, rememberAsked } from '../src/lib/askedStash.js'

// THE LANGUAGE IS IN THE ROUTE (2026-11-28, Michael's M3: page caching). A TWIN (the host is each shop's own). Every
// page lives under app/[lang]/: a bare address is rewritten onto /en/..., an /ar/... address is its own route; no page
// answer sets the wz-lang cookie any more (a cached page must never carry one - the Arabic page writes it itself), every
// page answer keeps the no-store Cache-Control it had, and the product pages hand their asker to the 404 monitor.

const bf = existsSync(new URL('../src/Components/Home/BfHome.jsx', import.meta.url))
const HOST = bf ? 'www.brandfashionegy.com' : 'watchizereg.com'
let middleware
let config

beforeAll(async () => {
  process.env.LARAVEL_ORIGIN = 'http://core.test'
  if (bf) process.env.SITE_CANONICAL_HOST = HOST
  ;({ middleware, config } = await import('../middleware.js'))
})
afterEach(() => vi.unstubAllGlobals())

const run = async (path, headers = {}) => {
  vi.stubGlobal('fetch', async () => new Response('{}', { status: 404 }))
  return middleware(new NextRequest(`https://${HOST}${path}`, { headers: { host: HOST, ...headers } }))
}
const rewrittenTo = (r) => {
  const to = r.headers.get('x-middleware-rewrite')
  return to ? new URL(to).pathname : null
}

describe('the language in the route', () => {
  it('rewrites a bare address onto /en, the query kept, and lets an /ar address through as its own route', async () => {
    const en = await run('/product/rolex-x?ref=1')
    expect(rewrittenTo(en)).toBe('/en/product/rolex-x')
    expect(new URL(en.headers.get('x-middleware-rewrite')).search).toBe('?ref=1')
    expect(rewrittenTo(await run('/'))).toBe('/en')
    expect(rewrittenTo(await run('/en/x'))).toBe('/en/en/x') // a typed /en/... is still the page it was (a 404)
    const ar = await run('/ar/product/rolex-x')
    expect(rewrittenTo(ar)).toBeNull()
    expect(ar.headers.get('x-middleware-next')).toBe('1')
    expect(ar.headers.get('x-middleware-request-x-wz-url-lang')).toBe('ar')
  })

  it('sets no cookie on any page answer, Arabic included, and keeps the no-store Cache-Control', async () => {
    for (const path of ['/ar', '/ar/product/rolex-x', '/product/rolex-x', '/']) {
      const r = await run(path)
      expect([path, r.headers.get('set-cookie')]).toEqual([path, null])
      expect([path, r.headers.get('x-middleware-set-cookie')]).toEqual([path, null])
      expect([path, r.headers.get('cache-control')]).toEqual([path, 'private, no-cache, no-store, max-age=0, must-revalidate'])
    }
  })

  it("hands a product page's asker to the 404 monitor, in the server's own Node process", async () => {
    expect(config.runtime).toBe('nodejs')
    await run('/ar/product/no-such', { 'user-agent': 'Mozilla/5.0 (Linux; Android 14) TestPhone', referer: 'https://example.test/a' })
    expect(lastAsked(askedKey('ar', '/product/no-such'))).toEqual({ path: '/ar/product/no-such', referer: 'https://example.test/a', user_agent: 'Mozilla/5.0 (Linux; Android 14) TestPhone' })
    await run('/listing', { 'user-agent': 'x' })
    expect(lastAsked(askedKey('en', '/listing'))).toBeNull() // product pages only
  })
})

describe('the hand-over map', () => {
  it('keys by language and the decoded path, forgets after thirty seconds, and holds at most 500', () => {
    rememberAsked(askedKey('en', '/product/caf%C3%A9'), { path: '/product/caf%C3%A9', referer: '', user_agent: 'a' }, 1000)
    expect(lastAsked(askedKey('en', '/product/café'), 1000)).toEqual({ path: '/product/caf%C3%A9', referer: '', user_agent: 'a' })
    expect(lastAsked(askedKey('ar', '/product/café'), 1000)).toBeNull()
    expect(lastAsked(askedKey('en', '/product/café'), 31001)).toBeNull()
    for (let i = 0; i < 600; i++) rememberAsked(`k${i}`, { path: `/p${i}`, referer: '', user_agent: '' }, 5000)
    expect(lastAsked('k0', 5000)).toBeNull()
    expect(lastAsked('k599', 5000)).not.toBeNull()
  })
})
