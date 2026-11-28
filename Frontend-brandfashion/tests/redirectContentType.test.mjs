import { createRequire } from 'node:module'
import { afterEach, beforeAll, expect, it, vi } from 'vitest'
import { NextRequest } from 'next/server'

// BRAND FASHION'S 301s SAY WHAT THEY ARE (2026-11-28). Next's redirect answers carried no Content-Type, so Search
// Console filed a third of the shop's crawl (32.93 % were 301s) under "other file type". The middleware's 301s now carry
// text/html and a one-link body; every next.config redirect rule gets the same header through headers(). Status and
// Location are what they were. Brand Fashion only: not a twin.

const require = createRequire(import.meta.url)
let middleware

beforeAll(async () => {
  process.env.LARAVEL_ORIGIN = 'http://core.test'
  process.env.SITE_CANONICAL_HOST = 'www.brandfashionegy.com'
  ;({ middleware } = await import('../middleware.js'))
})

afterEach(() => vi.unstubAllGlobals())

const ask = (path, host = 'www.brandfashionegy.com') =>
  middleware(new NextRequest('https://' + host + path, { headers: { host } }))

it('answers the middleware 301s with text/html, the same Location and a body that links it', async () => {
  vi.stubGlobal('fetch', async (url) =>
    String(url).includes('redirect?path=%2Fproduct-category%2Fwatches%2F')
      ? new Response(JSON.stringify({ data: { to: '/category/watches' } }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      : new Response('{}', { status: 404 }),
  )
  const cases = [
    ['/product-category/watches/', 'https://www.brandfashionegy.com/category/watches'],
    ['/category/watches/', 'https://www.brandfashionegy.com/category/watches'],
    ['/brand/fossil?add-to-wishlist=5', 'https://www.brandfashionegy.com/brand/fossil'],
  ]
  for (const [path, location] of cases) {
    const r = await ask(path)
    expect([path, r.status, r.headers.get('location')]).toEqual([path, 301, location])
    expect(r.headers.get('content-type')).toBe('text/html; charset=utf-8')
    const body = await r.text()
    expect(body).toContain(`<a href="${location}">`)
  }
  // the bare host to www: the same
  const r = await ask('/brand/fossil', 'brandfashionegy.com')
  expect([r.status, r.headers.get('location'), r.headers.get('content-type')]).toEqual([301, 'https://www.brandfashionegy.com/brand/fossil', 'text/html; charset=utf-8'])
})

it('escapes the target in the body', async () => {
  vi.stubGlobal('fetch', async () => new Response('{}', { status: 404 }))
  const r = await ask('/brand/a%22b/')
  expect(r.status).toBe(301)
  expect(await r.text()).not.toMatch(/href="[^"]*"b/)
})

it('gives every next.config redirect rule the text/html header, under the rule\'s own conditions', async () => {
  const config = require('../next.config.js')
  const rules = await config.redirects()
  const headers = await config.headers()
  expect(rules.length).toBeGreaterThan(10)
  expect(headers.map((h) => [h.source, h.has ?? null, h.missing ?? null])).toEqual(rules.map((r) => [r.source, r.has ?? null, r.missing ?? null]))
  for (const h of headers) expect(h.headers).toEqual([{ key: 'Content-Type', value: 'text/html; charset=utf-8' }])
})
